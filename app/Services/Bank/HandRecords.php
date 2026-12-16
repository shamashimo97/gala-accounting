<?php

namespace App\Services\Bank;

use App\Models\AuditLog;
use App\Models\BankAccount;
use App\Models\BankLine;
use App\Models\ExpectedMovement;
use App\Models\StatementImport;
use App\Models\User;
use App\Support\Dubai;
use App\Support\Money;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Cash and crypto: money a guest pays outside the bank. There is no statement, so each movement is recorded by a
 * person, as one line on the cash or crypto account. From there it is matched and explained like any bank line.
 *
 * [RULE] The record is kept like a statement: a file (the receipt, or a written record when there is none) and a
 * line that is never edited. A mistake is unmatched and corrected with a movement the other way.
 */
class HandRecords
{
    public function __construct(private BankCycles $cycles, private BankMatching $matching) {}

    /**
     * Record one movement. Amount is signed: money in is positive, money out (a cash payment) is negative.
     *
     * @param  array{date: string, amount: mixed, description: string, reference?: ?string, receipt?: ?UploadedFile}  $input
     */
    public function record(BankAccount $account, array $input, User $by): BankLine
    {
        if (! $account->recordedByHand()) {
            throw ValidationException::withMessages(['account' => "{$account->name} is a bank account: its movements come from its statement."]);
        }
        $data = Validator::make($input, [
            'date' => ['required', 'date_format:Y-m-d', 'after_or_equal:'.$account->opening_date->toDateString(), 'before_or_equal:'.Dubai::today()->toDateString()],
            'amount' => ['required', 'regex:/^-?\d{1,11}(\.\d{1,2})?$/', 'not_in:0,0.0,0.00,-0,-0.00'],
            'description' => ['required', 'string', 'max:255'],
            'reference' => ['nullable', 'string', 'max:100'],
            'receipt' => ['nullable', 'file', 'max:15360'],
        ], [
            'date.after_or_equal' => "The date cannot be before {$account->name} was opened.",
            'date.before_or_equal' => 'The date cannot be in the future.',
        ])->validate();

        $this->cycles->assertOpen($account, $data['date']);
        $amount = Money::fils($data['amount']);
        $receipt = $data['receipt'] ?? null;

        $path = $receipt instanceof UploadedFile
            ? $receipt->store('statements/hand/'.now()->format('Y/m'), 'local')
            : $this->writtenRecord($account, $data, $by);

        try {
            return DB::transaction(function () use ($account, $data, $amount, $receipt, $path, $by) {
                $import = StatementImport::create([
                    'kind' => StatementImport::BANK, 'bank_account_id' => $account->id, 'status' => 'committed', 'format' => 'manual', 'parser' => 'manual',
                    'original_name' => $receipt instanceof UploadedFile ? mb_substr($receipt->getClientOriginalName(), 0, 255) : 'Recorded by hand',
                    'path' => $path, 'sha256' => hash('sha256', $path.'|'.Storage::disk('local')->get($path)), 'rows' => 1,
                    'from_date' => $data['date'], 'to_date' => $data['date'], 'imported_by' => $by->id, 'confirmed_by' => $by->id, 'confirmed_at' => now(),
                ]);

                $cycle = $this->cycles->cycleFor($account, $data['date']);
                $line = BankLine::create([
                    'statement_import_id' => $import->id, 'bank_account_id' => $account->id, 'bank_cycle_id' => $cycle->id, 'line_no' => 1,
                    'booked_on' => $data['date'], 'value_date' => $data['date'], 'amount' => Money::decimal($amount), 'currency' => $account->currency, 'fx_rate' => 1,
                    'reference' => $data['reference'] ?? null, 'description' => $data['description'],
                    'fingerprint' => hash('sha256', 'hand|'.$import->id), 'status' => 'unmatched',
                ]);
                AuditLog::record('bank_line.recorded_by_hand', $line, [], ['account' => $account->name, 'date' => $data['date'], 'amount' => Money::decimal($amount), 'description' => $data['description']], userId: $by->id);

                return $line;
            });
        } catch (Throwable $e) {
            Storage::disk('local')->delete($path);

            throw $e;
        }
    }

    /**
     * Money that was expected in the bank (a direct booking, a landlord payout) was paid in cash or crypto instead:
     * record it on that account and match it to the expectation in one step. The amount defaults to what is still open.
     *
     * @param  array{date: string, amount?: mixed, note?: ?string, reference?: ?string, receipt?: ?UploadedFile}  $input
     */
    public function settle(ExpectedMovement $movement, BankAccount $account, array $input, User $by): BankLine
    {
        if (! $movement->isOpen()) {
            throw ValidationException::withMessages(['movement' => "\"{$movement->description}\" is no longer open."]);
        }
        Validator::make($input, ['amount' => ['nullable', 'regex:/^\d{1,11}(\.\d{1,2})?$/']])->validate();

        $open = Money::fils($movement->expected_net) - Money::fils($movement->matched_amount);
        $amount = filled($input['amount'] ?? null) ? Money::fils($input['amount']) : $open;
        $signed = $movement->direction === 'in' ? $amount : -$amount;
        $how = $account->type === BankAccount::CRYPTO ? 'crypto' : 'cash';
        $note = trim((string) ($input['note'] ?? ''));

        return DB::transaction(function () use ($movement, $account, $input, $by, $signed, $how, $note) {
            $line = $this->record($account, [
                'date' => $input['date'] ?? null, 'amount' => Money::decimal($signed),
                'description' => mb_substr(($movement->direction === 'in' ? "Received in {$how}: " : "Paid in {$how}: ").$movement->description.($note !== '' ? " ({$note})" : ''), 0, 255),
                'reference' => $input['reference'] ?? $movement->reference, 'receipt' => $input['receipt'] ?? null,
            ], $by);

            return $this->matching->confirm($line, ['parts' => [['expected_id' => $movement->id, 'amount' => $signed]]], $by);
        });
    }

    /** A plain-text record that stands in for the statement when there is no receipt to keep. */
    private function writtenRecord(BankAccount $account, array $data, User $by): string
    {
        $path = 'statements/hand/'.now()->format('Y/m').'/'.bin2hex(random_bytes(16)).'.txt';
        Storage::disk('local')->put($path, implode("\n", [
            "{$account->name}: movement recorded by hand",
            'Date: '.$data['date'],
            "Amount: {$account->currency} ".Money::decimal(Money::fils($data['amount'])),
            'Description: '.$data['description'],
            'Reference: '.($data['reference'] ?? ''),
            "Recorded by {$by->name} on ".Dubai::format(now()),
        ])."\n");

        return $path;
    }
}
