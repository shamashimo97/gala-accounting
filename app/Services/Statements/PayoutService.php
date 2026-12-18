<?php

namespace App\Services\Statements;

use App\Enums\AttachmentType;
use App\Enums\Role;
use App\Exceptions\PeriodLockedException;
use App\Models\Account;
use App\Models\JournalEntry;
use App\Models\Landlord;
use App\Models\LandlordBankChange;
use App\Models\Payout;
use App\Services\Documents\SerialAllocator;
use App\Services\Ledger\JournalPairService;
use App\Services\Ledger\LedgerReports;
use App\Services\Ledger\MoneyMovements;
use App\Services\MasterData\AttachmentService;
use App\Support\Dubai;
use App\Support\Money;
use App\Support\Sequence;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Records a bank transfer of client money to a landlord (stage S8). The transfer itself is always made
 * by a human in the bank; this records it with its reference and proof.
 */
class PayoutService
{
    public function __construct(
        private PayableBalance $payable,
        private MoneyMovements $money,
        private JournalPairService $journals,
        private LedgerReports $reports,
        private AttachmentService $attachments,
        private SerialAllocator $serials,
    ) {}

    /** @param  array<string, mixed>  $input  amount, paid_on, bank_reference, override_reason */
    public function record(Landlord $landlord, array $input, ?UploadedFile $proof): Payout
    {
        $data = Validator::make($input + ['proof' => $proof], [
            'amount' => ['required', 'regex:/^\d{1,11}(\.\d{1,2})?$/'],
            'paid_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.Dubai::today()->toDateString()],
            'bank_reference' => ['required', 'string', 'max:100'],
            'override_reason' => ['nullable', 'string', 'max:255'],
            'proof' => ['required', 'file'],
        ], [
            'proof.required' => 'Attach the proof of transfer (the bank confirmation).',
            'paid_on.before_or_equal' => 'A payout cannot be dated in the future.',
            'amount.regex' => 'The amount is a positive number with at most two decimals.',
        ])->validate();

        $amount = Money::fils($data['amount']);
        $reason = filled($data['override_reason'] ?? null) ? trim($data['override_reason']) : null;

        return DB::transaction(function () use ($landlord, $data, $amount, $reason, $proof, $input) {
            $this->serials->lock(); // one money-moving transaction at a time, so the balance check cannot race

            if ($amount <= 0) {
                throw ValidationException::withMessages(['amount' => 'A payout must be more than zero.']);
            }
            if (! $this->reports->mirror($landlord)['ok']) {
                throw ValidationException::withMessages(['amount' => "Payouts to {$landlord->code} are on hold: its client money does not match the landlord's ledger (mirror check)."]);
            }
            // A payout read off the bank statement has already left the bank: the statement line is the proof, so the
            // checks that guard a payout about to be made (bank details on file, a pending bank change) do not apply.
            $fromBank = filled($input['bank_line_id'] ?? null);
            if (! $fromBank && ! $landlord->hasBankDetails()) {
                throw ValidationException::withMessages(['amount' => "{$landlord->code} has no payout bank details on file."]);
            }
            if (! $fromBank && LandlordBankChange::where('landlord_id', $landlord->id)->where('status', 'pending')->exists()) {
                throw ValidationException::withMessages(['amount' => "A change to {$landlord->code}'s bank details is waiting for approval. Approve or reject it before paying out."]);
            }

            $balance = $this->payable->for($landlord);

            // [RULE] A payout cannot exceed the available balance unless a super admin overrides it with a reason.
            if ($amount > $balance['payable'] && $fromBank) {
                $reason ??= "Already paid: on the bank statement (bank line {$input['bank_line_id']}), more than the ".Money::decimal($balance["payable"])." payable at the time";
            } elseif ($amount > $balance['payable']) {
                if (! auth()->user()?->hasRole(Role::SuperAdmin) || $reason === null) {
                    throw ValidationException::withMessages(['amount' => sprintf(
                        'The payout of %s is more than the %s payable to %s (held %s, less %s kept back for stays not yet invoiced). Only a super admin can override this, with a reason.',
                        Money::decimal($amount), Money::decimal($balance['payable']), $landlord->code, Money::decimal($balance['held']), Money::decimal($balance['hold_back']),
                    )]);
                }
            } else {
                $reason = null; // an override reason is only kept when one was needed
            }

            try {
                $pair = $this->money->landlordPayout($landlord, $amount, $data['paid_on'], $data['bank_reference'], $reason, $input['bank'] ?? Account::BANK_CLIENT);
            } catch (PeriodLockedException $e) {
                throw ValidationException::withMessages(['paid_on' => $e->getMessage()]);
            }

            $payout = Payout::create([
                'ref' => sprintf('PO-%06d', Sequence::next('PO')),
                'landlord_id' => $landlord->id,
                'amount' => Money::decimal($amount),
                'paid_on' => $data['paid_on'],
                'bank_reference' => trim($data['bank_reference']),
                'payable_before' => Money::decimal($balance['payable']),
                'override_reason' => $reason,
                'pair_id' => $pair['gala']->pair_id,
                'status' => Payout::RECORDED,
                'recorded_by' => auth()->id(),
            ]);

            $this->attachments->store($proof, $payout, AttachmentType::PayoutProof);

            return $payout;
        });
    }

    /** A payout recorded in error (or returned by the bank) is reversed, never deleted. */
    public function reverse(Payout $payout, ?string $reason): Payout
    {
        if (blank($reason)) {
            throw ValidationException::withMessages(['reason' => 'Say why this payout is being reversed.']);
        }

        return DB::transaction(function () use ($payout, $reason) {
            $this->serials->lock();
            $payout = Payout::whereKey($payout->id)->lockForUpdate()->firstOrFail();

            if ($payout->status !== Payout::RECORDED) {
                throw ValidationException::withMessages(['reason' => "{$payout->ref} is already reversed."]);
            }

            try {
                $this->journals->reverse(JournalEntry::where('pair_id', $payout->pair_id)->firstOrFail(), Dubai::today()->toDateString(), 'S8',
                    "{$payout->ref} reversed: {$reason}", ['source_type' => 'payout', 'source_id' => $payout->id, 'details' => ['reason' => $reason]]);
            } catch (PeriodLockedException $e) {
                throw ValidationException::withMessages(['reason' => $e->getMessage()]);
            }

            $payout->update(['status' => Payout::REVERSED, 'reversal_reason' => mb_substr($reason, 0, 255)]);

            return $payout;
        });
    }
}
