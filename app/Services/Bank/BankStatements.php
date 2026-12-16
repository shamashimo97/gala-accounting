<?php

namespace App\Services\Bank;

use App\Models\AuditLog;
use App\Models\BankAccount;
use App\Models\BankCycle;
use App\Models\BankLine;
use App\Models\BankParserProfile;
use App\Models\StatementImport;
use App\Models\User;
use App\Support\AuditContext;
use App\Support\Dubai;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Uploading a bank statement is two steps: a preview that changes nothing, then a commit.
 *
 * [RULE] The original file is kept unchanged, with its hash, uploader and time, and every line links to it.
 * [RULE] The same file is never committed twice, and a movement already imported from an overlapping
 *        statement is skipped (hash of account + date + amount + reference + narrative + running balance).
 * [RULE] A statement must add up from its opening to its closing balance, carry on from the balance
 *        already held for the account, and may not add lines to a locked cycle.
 */
class BankStatements
{
    public function __construct(private BankStatementParser $parser, private BankCycles $cycles) {}

    /**
     * Step 1. Store the file and work out what committing it would do. Nothing is posted or matched.
     *
     * @param  array{columns?: array<string, ?string>, date_format?: ?string, invert_sign?: mixed, opening_balance?: mixed, closing_balance?: mixed, fx_rate?: mixed, save_profile?: ?string}  $input
     */
    public function preview(BankAccount $account, UploadedFile $file, array $input = []): StatementImport
    {
        if ($file->getSize() > 15 * 1024 * 1024) {
            throw ValidationException::withMessages(['file' => 'The file is larger than 15 MB.']);
        }

        $hash = hash_file('sha256', $file->getRealPath());
        $import = StatementImport::where('sha256', $hash)->first();

        if ($import && ($import->kind !== StatementImport::BANK || $import->status === 'committed')) {
            throw ValidationException::withMessages(['file' => 'This exact file was already uploaded on '.Dubai::format($import->confirmed_at ?? $import->created_at, 'd M Y')." ({$import->original_name}). A statement is never imported twice."]);
        }

        $extension = strtolower($file->getClientOriginalExtension()) ?: 'txt';
        $attributes = [
            'kind' => StatementImport::BANK, 'bank_account_id' => $account->id, 'status' => 'preview', 'format' => 'file',
            'original_name' => mb_substr($file->getClientOriginalName(), 0, 255),
            'imported_by' => auth()->id(), 'source' => app(AuditContext::class)->source()->value,
        ];

        $import = $import
            ? tap($import)->update($attributes)
            : StatementImport::create($attributes + ['sha256' => $hash, 'path' => $file->storeAs('statements/'.now()->format('Y/m'), "{$hash}.{$extension}", 'local')]);

        return $this->analyse($import, $input);
    }

    /** Step 1 again, with the columns named by hand (the mapping form) or balances typed in. */
    public function remap(StatementImport $import, array $input): StatementImport
    {
        $this->assertPreview($import);

        return $this->analyse($import, $input);
    }

    /** Step 2. Commit the lines, update the cycles, then look for matches. */
    public function confirm(StatementImport $import, User $by): StatementImport
    {
        $this->assertPreview($import);
        $import = $this->analyse($import, $import->preview['options'] ?? []); // against the books as they are now
        $preview = $import->preview;

        if (! ($preview['can_commit'] ?? false)) {
            $why = collect($preview['checks'] ?? [])->filter(fn ($c) => ! $c['ok'] && $c['blocking'])->pluck('detail')->implode(' ');
            throw ValidationException::withMessages(['file' => 'This statement cannot be committed yet. '.($why ?: ($preview['error'] ?? ''))]);
        }

        $account = $import->bankAccount;
        $options = $preview['options'];
        $rate = $account->currency === 'AED' ? null : (float) $options['fx_rate'];

        $touched = DB::transaction(function () use ($import, $preview, $account, $options, $rate, $by) {
            $touched = collect();
            $n = 0;

            foreach ($preview['rows'] as $row) {
                if ($row['duplicate']) {
                    continue;
                }
                $cycle = $this->cycles->cycleFor($account, $row['booked_on']);
                $touched->put($cycle->id, $cycle);

                BankLine::create([
                    'statement_import_id' => $import->id, 'bank_account_id' => $account->id, 'bank_cycle_id' => $cycle->id,
                    'line_no' => $row['line'], 'booked_on' => $row['booked_on'], 'value_date' => $row['value_date'],
                    'amount' => Money::decimal($rate === null ? $row['amount'] : (int) round($row['amount'] * $rate)),
                    'amount_fcy' => $rate === null ? null : Money::decimal($row['amount']),
                    'currency' => $account->currency, 'fx_rate' => $rate ?? 1,
                    'running_balance' => $row['balance'] === null ? null : Money::decimal($row['balance']),
                    'reference' => mb_substr((string) $row['reference'], 0, 140) ?: null,
                    'description' => mb_substr((string) $row['description'], 0, 500) ?: null,
                    'fingerprint' => $row['fingerprint'], 'raw' => $row['raw'] ?? null, 'status' => 'unmatched',
                ]);
                $n++;
            }

            $this->stampCycles($touched->values()->all(), $preview);

            $import->update([
                'status' => 'committed', 'confirmed_at' => now(), 'confirmed_by' => $by->id, 'rows' => $n,
                'format' => mb_substr((string) $preview['parser'], 0, 10), 'parser' => $preview['parser'],
                'from_date' => $preview['from'], 'to_date' => $preview['to'],
                'opening_balance' => $preview['opening'] === null ? null : Money::decimal($preview['opening']),
                'closing_balance' => $preview['closing'] === null ? null : Money::decimal($preview['closing']),
                'fx_rate' => $rate,
                'preview' => ['options' => $options, 'checks' => $preview['checks'], 'skipped' => count($preview['rows']) - $n],
            ]);

            if (filled($options['save_profile'] ?? null)) {
                $profile = BankParserProfile::updateOrCreate(['name' => mb_substr(trim($options['save_profile']), 0, 100)], [
                    'columns' => $options['columns'] ?? [], 'date_format' => $options['date_format'] ?? null,
                    'invert_sign' => (bool) ($options['invert_sign'] ?? false), 'created_by' => $by->id,
                ]);
                $account->update(['bank_parser_profile_id' => $profile->id]);
            }

            AuditLog::record('bank_statement.committed', $import, [], [
                'account' => $account->name, 'file' => $import->original_name, 'sha256' => $import->sha256, 'lines' => $n,
                'from' => $preview['from'], 'to' => $preview['to'],
            ]);

            return $touched;
        });

        $touched->each(fn (BankCycle $c) => $c->update(['status' => BankCycle::PARSED]));
        app(BankMatching::class)->suggestForAccount($account);
        $this->cycles->refreshAccount($account);

        return $import->fresh();
    }

    public function discard(StatementImport $import): void
    {
        $this->assertPreview($import);
        $import->update(['status' => 'discarded', 'preview' => null]);
        $this->cycles->refreshAccount($import->bankAccount);
    }

    public function storedFile(StatementImport $import): UploadedFile
    {
        return new UploadedFile(Storage::disk('local')->path($import->path), $import->original_name, null, null, true);
    }

    // ---------------------------------------------------------------------------------------------

    private function assertPreview(StatementImport $import): void
    {
        if ($import->kind !== StatementImport::BANK || $import->status !== 'preview') {
            throw ValidationException::withMessages(['file' => 'This statement is not waiting for confirmation.']);
        }
    }

    private function analyse(StatementImport $import, array $input): StatementImport
    {
        $account = $import->bankAccount;
        $file = $this->storedFile($import);
        $profile = $account->profile?->options() ?? [];

        $columns = array_filter(array_map(fn ($v) => is_string($v) ? trim($v) : null, $input['columns'] ?? []));
        $options = [
            'columns' => $columns ?: ($profile['columns'] ?? []),
            'date_format' => filled($input['date_format'] ?? null) ? $input['date_format'] : ($profile['date_format'] ?? null),
            'invert_sign' => array_key_exists('invert_sign', $input) ? (bool) $input['invert_sign'] : (bool) ($profile['invert_sign'] ?? false),
            'opening_balance' => filled($input['opening_balance'] ?? null) ? (string) $input['opening_balance'] : null,
            'closing_balance' => filled($input['closing_balance'] ?? null) ? (string) $input['closing_balance'] : null,
            'fx_rate' => filled($input['fx_rate'] ?? null) ? (string) $input['fx_rate'] : null,
            'save_profile' => filled($input['save_profile'] ?? null) ? (string) $input['save_profile'] : null,
        ];

        try {
            $parsed = $this->parser->parse($file, $options);
        } catch (ValidationException $e) {
            $peek = $this->parser->peek($file);
            $import->update(['preview' => [
                'needs_mapping' => $peek !== null, 'error' => collect($e->errors())->flatten()->first(), 'options' => $options,
                'headers' => $peek['headers'] ?? [], 'sample' => $peek['sample'] ?? [], 'rows' => [], 'checks' => [], 'can_commit' => false,
            ]]);
            $this->cycles->refreshAccount($account);

            return $import;
        }

        $rows = $parsed['rows'];
        $opening = $parsed['opening'] ?? ($options['opening_balance'] !== null ? Money::fils($options['opening_balance']) : null);
        $closing = $parsed['closing'] ?? ($options['closing_balance'] !== null ? Money::fils($options['closing_balance']) : null);
        if ($opening !== null && $closing === null && ($parsed['opening'] ?? null) !== null) {
            $closing = $opening + array_sum(array_column($rows, 'amount'));
        }

        // Fingerprints: identical movements on one day are told apart by their order in the file.
        $seen = [];
        foreach ($rows as &$row) {
            $base = implode('|', [$account->id, $row['booked_on'], $row['amount'], $row['reference'], $row['description'], $row['balance'] ?? '']);
            $seen[$base] = ($seen[$base] ?? 0) + 1;
            $row['fingerprint'] = hash('sha256', $base.'|'.$seen[$base]);
        }
        unset($row);

        $known = BankLine::whereIn('fingerprint', array_column($rows, 'fingerprint'))->pluck('fingerprint')->flip();
        $lockedCycles = BankCycle::where('bank_account_id', $account->id)->where('status', BankCycle::LOCKED)->get(['from_date', 'to_date', 'period', 'number']);
        $today = Dubai::today()->toDateString();
        $openingDate = $account->opening_date->toDateString();
        $lockedNew = $early = $future = 0;
        $cycleLabels = [];

        foreach ($rows as &$row) {
            // A bank exports whatever range was asked for: movements before the account's opening date are already
            // inside its opening balance, so they are left out rather than refused.
            $row['duplicate'] = $known->has($row['fingerprint']) || $row['booked_on'] < $openingDate;
            $row['before_opening'] = $row['booked_on'] < $openingDate;
            $locked = $lockedCycles->first(fn ($c) => $row['booked_on'] >= $c->from_date->toDateString() && $row['booked_on'] <= $c->to_date->toDateString());
            $row['locked'] = $locked !== null;
            $row['cycle'] = $this->cycleLabel($row['booked_on']);
            if (! $row['duplicate']) {
                $cycleLabels[$row['cycle']] = true;
                $lockedNew += $locked ? 1 : 0;
                $early += $row['booked_on'] < $openingDate ? 1 : 0;
                $future += $row['booked_on'] > $today ? 1 : 0;
            }
        }
        unset($row);

        $new = array_values(array_filter($rows, fn ($r) => ! $r['duplicate']));
        $beforeOpening = array_values(array_filter($rows, fn ($r) => $r['before_opening']));
        $early = count($beforeOpening);
        $duplicates = count($rows) - count($new) - $early;
        $sum = array_sum(array_column($rows, 'amount'));
        $from = $rows === [] ? null : min(array_column($rows, 'booked_on'));
        $to = $rows === [] ? null : max(array_column($rows, 'booked_on'));
        $ccy = $account->currency;
        $fmt = fn (int $fils) => "{$ccy} ".Money::format(Money::decimal($fils));
        $checks = [];
        $add = function (string $key, string $label, bool $ok, bool $blocking, string $detail) use (&$checks) {
            $checks[] = compact('key', 'label', 'ok', 'blocking', 'detail');
        };

        $add('lines', 'Movements found', $new !== [], true, match (true) {
            $rows === [] => 'No movements were found in this file.',
            $new === [] => 'Every movement in this file was already imported.',
            default => count($new).' new movement(s)'.($duplicates ? ", {$duplicates} already imported and skipped" : '')
                .($early ? ", {$early} dated before the account's opening date ({$openingDate}) left out, as they are inside its opening balance" : '').'.',
        });

        $addsUp = $opening === null || $closing === null || $opening + $sum === $closing;
        $add('adds_up', 'Lines reconcile from opening to closing balance', $addsUp, true, match (true) {
            $opening === null || $closing === null => 'The file carries no opening/closing balance. Type them in to have this checked.',
            $addsUp => $fmt($opening).' + '.$fmt($sum).' = '.$fmt($closing).'.',
            default => $fmt($opening).' + '.$fmt($sum).' = '.$fmt($opening + $sum).', but the statement closes at '.$fmt($closing).'. A line is missing or misread.',
        });

        // With movements left out before the opening date, the part kept has to open at the account's opening balance.
        $keptFrom = $early > 0 ? max($from, $openingDate) : $from;
        $keptOpening = $opening === null ? null : $opening + array_sum(array_column($beforeOpening, 'amount'));
        $carried = $keptFrom === null ? null : $this->cycles->balanceAt($account, CarbonImmutable::parse($keptFrom)->subDay()->toDateString());
        $carriesOn = $keptOpening === null || $carried === null || $keptOpening === $carried;
        $add('opening', 'Opening balance = balance already held', $carriesOn, true, match (true) {
            $opening === null => 'No opening balance to compare. The balance carried forward is '.($carried === null ? 'unknown' : $fmt($carried)).'.',
            $carriesOn => 'Statement opens at '.$fmt($keptOpening).($early ? ' on '.$keptFrom : '').', which is the balance carried forward.',
            default => 'Statement opens at '.$fmt($keptOpening).' but the balance carried forward to '.$keptFrom.' is '.$fmt($carried).'. An earlier statement is missing, or the opening balance of the account is wrong.',
        });

        $rangeOk = $lockedNew === 0 && $future === 0;
        $add('range', 'Dates fit open cycles', $rangeOk, true, match (true) {
            $lockedNew > 0 => "{$lockedNew} new movement(s) fall in a locked cycle. A locked cycle is read-only; the Owner has to unlock it first.",
            $future > 0 => "{$future} movement(s) are dated in the future.",
            $rows === [] => 'Nothing to place.',
            default => "{$from} to {$to}: ".implode(', ', array_keys($cycleLabels)).'.',
        });

        if ($ccy !== 'AED') {
            $add('fx', "Rate to AED for {$ccy}", $options['fx_rate'] !== null && (float) $options['fx_rate'] > 0, true,
                $options['fx_rate'] !== null ? "1 {$ccy} = AED {$options['fx_rate']} at the bank date." : "Give the AED rate for 1 {$ccy} at the bank date.");
        }

        $import->update([
            'from_date' => $from, 'to_date' => $to, 'rows' => count($new), 'parser' => $parsed['parser'],
            'preview' => [
                'needs_mapping' => false, 'error' => null, 'options' => $options, 'parser' => $parsed['parser'],
                'headers' => $parsed['headers'] ?? [], 'text' => mb_substr((string) ($parsed['text'] ?? ''), 0, 60000),
                'rows' => $rows, 'opening' => $opening, 'closing' => $closing, 'from' => $from, 'to' => $to,
                'new' => count($new), 'duplicates' => $duplicates, 'checks' => $checks,
                'can_commit' => collect($checks)->every(fn ($c) => $c['ok'] || ! $c['blocking']),
            ],
        ]);
        $this->cycles->refreshAccount($account);

        return $import;
    }

    private function cycleLabel(string $date): string
    {
        $day = CarbonImmutable::parse($date);
        foreach ($this->cycles->bounds($day) as $number => [$from, $to]) {
            if ($day->betweenIncluded($from, $to)) {
                return $day->format('Y-m')." C{$number}";
            }
        }

        return $day->format('Y-m');
    }

    /**
     * Give each cycle the statement's own balances, so the lock can compare them with the lines.
     *
     * @param  list<BankCycle>  $cycles
     */
    private function stampCycles(array $cycles, array $preview): void
    {
        $rows = collect($preview['rows']);
        $firstDate = $preview['from'];
        $lastCycleEnd = collect($cycles)->max(fn (BankCycle $c) => $c->to_date->toDateString());

        foreach ($cycles as $cycle) {
            $update = ['uploaded_at' => $cycle->uploaded_at ?? now()];
            $from = $cycle->from_date->toDateString();
            $to = $cycle->to_date->toDateString();

            if ($preview['opening'] !== null) {
                if ($cycle->statement_opening === null) {
                    // A statement that starts part-way through the cycle opens after the lines already held.
                    $update['statement_opening'] = Money::decimal($firstDate <= $from
                        ? $preview['opening'] + $rows->filter(fn ($r) => $r['booked_on'] < $from)->sum('amount')
                        : $preview['opening'] - $this->cycles->movement($cycle->account, $from, CarbonImmutable::parse($firstDate)->subDay()->toDateString()));
                }
                $update['statement_closing'] = Money::decimal($to === $lastCycleEnd
                    ? ($preview['closing'] ?? $preview['opening'] + $rows->sum('amount'))
                    : $preview['opening'] + $rows->filter(fn ($r) => $r['booked_on'] <= $to)->sum('amount'));
            }

            $cycle->update($update);
        }
    }
}
