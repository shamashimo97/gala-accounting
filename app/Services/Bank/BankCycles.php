<?php

namespace App\Services\Bank;

use App\Models\AuditLog;
use App\Models\BankAccount;
use App\Models\BankCycle;
use App\Models\BankLine;
use App\Models\BankLineMatch;
use App\Models\JournalEntry;
use App\Models\Landlord;
use App\Models\StatementImport;
use App\Models\User;
use App\Services\Ledger\LedgerReports;
use App\Services\PeriodLocks;
use App\Services\Settings;
use App\Support\Dubai;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Statement cycles: three a month for every bank account (1st–10th, 11th–20th, 21st–month end by default).
 *
 * [RULE] A cycle locks only when the statement ties to the ledger: the opening balance carries on from
 * the previous cycle, the closing balance is the statement's, every line is matched or explained,
 * nothing sits in suspense, and the mirror check passes for every landlord whose money moved.
 * [RULE] A locked cycle is read-only. Only the Owner (Super Admin) can unlock it, with a reason, logged.
 */
class BankCycles
{
    public function __construct(private Settings $settings, private LedgerReports $reports, private PeriodLocks $locks) {}

    // ---- Cycles exist for every month an account has been open ---------------------------------

    /** Make sure the account has its cycles from its opening month up to the given month (default: this month). */
    public function ensure(BankAccount $account, ?string $throughPeriod = null): void
    {
        $opening = CarbonImmutable::parse($account->opening_date->toDateString());
        $last = CarbonImmutable::parse(($throughPeriod ?? Dubai::today()->format('Y-m')).'-01');
        $have = BankCycle::where('bank_account_id', $account->id)->get(['period', 'number'])->map(fn ($c) => "{$c->period}#{$c->number}")->flip();

        for ($month = $opening->startOfMonth(); $month->lte($last); $month = $month->addMonth()) {
            foreach ($this->bounds($month) as $number => [$from, $to]) {
                if ($to->lt($opening) || $have->has($month->format('Y-m')."#{$number}")) {
                    continue;
                }
                BankCycle::create([
                    'bank_account_id' => $account->id, 'period' => $month->format('Y-m'), 'number' => $number,
                    'from_date' => $from->max($opening)->toDateString(), 'to_date' => $to->toDateString(), 'status' => BankCycle::AWAITING,
                ]);
            }
        }
    }

    public function ensureAll(?string $throughPeriod = null): void
    {
        BankAccount::where('active', true)->get()->each(fn (BankAccount $a) => $this->ensure($a, $throughPeriod));
    }

    /** @return array<int, array{0: CarbonImmutable, 1: CarbonImmutable}> */
    public function bounds(CarbonImmutable $month): array
    {
        $first = max(1, min(26, (int) $this->settings->get('bank_cycle_1_end')));
        $second = max($first + 1, min(27, (int) $this->settings->get('bank_cycle_2_end')));
        $start = $month->startOfMonth();

        return [
            1 => [$start, $start->addDays($first - 1)],
            2 => [$start->addDays($first), $start->addDays($second - 1)],
            3 => [$start->addDays($second), $start->endOfMonth()->startOfDay()],
        ];
    }

    public function cycleFor(BankAccount $account, string $date): ?BankCycle
    {
        if ($date < $account->opening_date->toDateString()) {
            return null;
        }
        $find = fn () => BankCycle::where('bank_account_id', $account->id)->whereDate('from_date', '<=', $date)->whereDate('to_date', '>=', $date)->first();

        return $find() ?? tap(null, fn () => $this->ensure($account, substr($date, 0, 7))) ?? $find();
    }

    // ---- Balances, in the account's own currency (fils) -----------------------------------------

    public function openingBalance(BankCycle $cycle): int
    {
        return Money::fils($cycle->account->opening_balance) + $this->movement($cycle->account, null, $cycle->from_date->subDay()->toDateString());
    }

    public function closingBalance(BankCycle $cycle): int
    {
        return Money::fils($cycle->account->opening_balance) + $this->movement($cycle->account, null, $cycle->to_date->toDateString());
    }

    /** The account's balance at the end of a day, from its opening balance and every committed line. */
    public function balanceAt(BankAccount $account, string $date): int
    {
        return Money::fils($account->opening_balance) + $this->movement($account, null, $date);
    }

    public function movement(BankAccount $account, ?string $from, ?string $to, string $column = 'COALESCE(amount_fcy, amount)'): int
    {
        return Money::fils(BankLine::where('bank_account_id', $account->id)
            ->when($from, fn ($q) => $q->whereDate('booked_on', '>=', $from))
            ->when($to, fn ($q) => $q->whereDate('booked_on', '<=', $to))
            ->selectRaw("COALESCE(SUM({$column}), 0) AS total")->value('total'));
    }

    // ---- Status ---------------------------------------------------------------------------------

    public function refresh(BankCycle $cycle): BankCycle
    {
        if ($cycle->isLocked()) {
            return $cycle;
        }

        if ($cycle->uploaded_at === null && ! $cycle->account->recordedByHand()) {
            $waiting = StatementImport::where('bank_account_id', $cycle->bank_account_id)->where('status', 'preview')
                ->whereDate('from_date', '<=', $cycle->to_date->toDateString())->whereDate('to_date', '>=', $cycle->from_date->toDateString())->exists();
            $status = $waiting ? BankCycle::UPLOADED : BankCycle::AWAITING;
        } else {
            $counts = $cycle->lines()->reorder()->selectRaw('status, COUNT(*) AS n')->groupBy('status')->pluck('n', 'status');
            $status = match (true) {
                ($counts['unmatched'] ?? 0) > 0 => BankCycle::MATCHING,
                ($counts['suggested'] ?? 0) > 0 => BankCycle::REVIEW,
                default => $this->report($cycle)['ok'] ? BankCycle::RECONCILED : BankCycle::REVIEW,
            };
        }

        $cycle->update([
            'status' => $status,
            'reconciled_at' => $status === BankCycle::RECONCILED ? ($cycle->reconciled_at ?? now()) : null,
        ]);

        return $cycle;
    }

    public function refreshAccount(BankAccount $account): void
    {
        $account->cycles()->where('status', '!=', BankCycle::LOCKED)->get()->each(fn (BankCycle $c) => $this->refresh($c));
    }

    // ---- The dry run: what stands between this cycle and its lock --------------------------------

    /**
     * @return array{ok: bool, checks: list<array{key: string, label: string, ok: bool, detail: string}>, figures: array<string, mixed>}
     */
    public function report(BankCycle $cycle): array
    {
        $account = $cycle->account;
        $opening = $this->openingBalance($cycle);
        $closing = $this->closingBalance($cycle);
        $lines = $cycle->lines()->reorder()->get(['id', 'status', 'amount']);
        $counts = $lines->countBy('status');
        $previous = $this->previous($cycle);
        $ccy = $account->currency;
        $checks = [];

        $add = function (string $key, string $label, bool $ok, string $detail) use (&$checks) {
            $checks[] = compact('key', 'label', 'ok', 'detail');
        };

        $byHand = $account->recordedByHand();
        $add('uploaded', 'Statement uploaded', $byHand || $cycle->uploaded_at !== null, match (true) {
            $byHand => 'Cash and crypto have no statement: every movement is recorded by hand.',
            $cycle->uploaded_at !== null => 'Uploaded '.Dubai::format($cycle->uploaded_at),
            default => 'No statement has been uploaded for this cycle.',
        });

        $add('previous', 'Previous cycle locked', $previous === null || $previous->isLocked(),
            $previous === null ? 'This is the account\'s first cycle.' : ($previous->isLocked() ? "{$previous->label()} is locked." : "{$previous->label()} has to be locked first."));

        $statementOpening = $cycle->statement_opening === null ? null : Money::fils($cycle->statement_opening);
        $add('opening', 'Opening balance = previous closing balance', $statementOpening === null || $statementOpening === $opening,
            $statementOpening === null
                ? "The statement gave no opening balance; {$ccy} ".Money::format(Money::decimal($opening)).' is carried forward.'
                : "Statement {$ccy} ".Money::format(Money::decimal($statementOpening)).", carried forward {$ccy} ".Money::format(Money::decimal($opening)).'.');

        $statementClosing = $cycle->statement_closing === null ? null : Money::fils($cycle->statement_closing);
        $add('closing', 'Closing balance = statement closing balance', ($byHand && $statementClosing === null) || $statementClosing === $closing,
            $statementClosing === null
                ? ($byHand ? "The records add up to {$ccy} ".Money::format(Money::decimal($closing)).'. Enter the counted balance on the cycle to check it.' : 'The statement closing balance is not known. Enter it on the cycle.')
                : "Statement {$ccy} ".Money::format(Money::decimal($statementClosing)).", lines add up to {$ccy} ".Money::format(Money::decimal($closing)).'.');

        $open = ($counts['unmatched'] ?? 0) + ($counts['suggested'] ?? 0);
        $add('matched', 'Every line matched or explained', $open === 0,
            $open === 0 ? "{$lines->count()} lines, all confirmed." : ($counts['unmatched'] ?? 0).' unmatched and '.($counts['suggested'] ?? 0).' waiting for confirmation.');

        $suspense = BankLineMatch::whereIn('bank_line_id', $lines->pluck('id'))->whereNull('reversed_at')->where('category', 'suspense')->count();
        $add('suspense', 'Nothing left in suspense', $suspense === 0,
            $suspense === 0 ? 'No line is parked in suspense.' : "{$suspense} line(s) are parked in suspense and have to be cleared.");

        $untied = $this->untiedLines($cycle);
        $add('ledger', 'Bank = ledger, line by line', $untied->isEmpty(),
            $untied->isEmpty() ? 'Every confirmed line moves the ledger bank account by exactly its amount.'
                : $untied->count().' line(s) do not tie to the ledger: '.$untied->take(3)->map(fn ($l) => "#{$l['id']} bank ".Money::format(Money::decimal($l['bank'])).' vs ledger '.Money::format(Money::decimal($l['ledger'])))->implode('; ').'.');

        $broken = $this->landlordsTouched($cycle)->filter(fn (Landlord $l) => ! $this->reports->mirror($l)['ok']);
        $add('mirror', 'Mirror check for every landlord touched', $broken->isEmpty(),
            $broken->isEmpty() ? 'Client Money and Due from Gala Guests agree for every landlord in this cycle.' : 'Mirror check fails for '.$broken->pluck('name')->implode(', ').'.');

        return [
            'ok' => collect($checks)->every(fn ($c) => $c['ok']),
            'checks' => $checks,
            'figures' => [
                'opening' => $opening, 'closing' => $closing, 'movement' => $closing - $opening,
                'statement_opening' => $statementOpening, 'statement_closing' => $statementClosing,
                'lines' => $lines->count(), 'matched' => $counts['matched'] ?? 0, 'suggested' => $counts['suggested'] ?? 0, 'unmatched' => $counts['unmatched'] ?? 0,
                'money_in' => Money::fils($lines->filter(fn ($l) => (float) $l->amount > 0)->sum(fn ($l) => (float) $l->amount)),
                'money_out' => Money::fils($lines->filter(fn ($l) => (float) $l->amount < 0)->sum(fn ($l) => (float) $l->amount)),
            ],
        ];
    }

    /**
     * Confirmed lines whose journals do not move the account's ledger account by exactly the line amount (AED).
     *
     * @return Collection<int, array{id: int, bank: int, ledger: int}>
     */
    public function untiedLines(BankCycle $cycle): Collection
    {
        $gl = $cycle->account->account_id;
        $lines = $cycle->lines()->reorder()->where('status', 'matched')->get(['id', 'amount']);
        if ($lines->isEmpty()) {
            return collect();
        }

        $links = BankLineMatch::whereIn('bank_line_id', $lines->pluck('id'))->whereNull('reversed_at')->whereNotNull('journal_entry_id')
            ->get(['bank_line_id', 'journal_entry_id'])->unique(fn ($m) => "{$m->bank_line_id}#{$m->journal_entry_id}");

        $impact = DB::table('journal_lines')->whereIn('journal_entry_id', $links->pluck('journal_entry_id')->unique())->where('account_id', $gl)
            ->groupBy('journal_entry_id')->selectRaw('journal_entry_id, SUM(debit) AS d, SUM(credit) AS c')->get()
            ->mapWithKeys(fn ($r) => [$r->journal_entry_id => Money::fils($r->d) - Money::fils($r->c)]);

        $byLine = $links->groupBy('bank_line_id')->map(fn ($g) => $g->sum(fn ($m) => $impact[$m->journal_entry_id] ?? 0));

        return $lines->map(fn ($l) => ['id' => $l->id, 'bank' => Money::fils($l->amount), 'ledger' => (int) ($byLine[$l->id] ?? 0)])
            ->filter(fn ($l) => $l['bank'] !== $l['ledger'])->values();
    }

    /** @return Collection<int, Landlord> */
    public function landlordsTouched(BankCycle $cycle): Collection
    {
        $entries = BankLineMatch::whereIn('bank_line_id', $cycle->lines()->reorder()->select('id'))->whereNull('reversed_at')->whereNotNull('journal_entry_id')->pluck('journal_entry_id');
        $ids = DB::table('journal_lines')->whereIn('journal_entry_id', $entries)->whereNotNull('landlord_id')->distinct()->pluck('landlord_id')
            ->merge(JournalEntry::whereIn('id', $entries)->whereNotNull('landlord_id')->pluck('landlord_id'))->unique();

        return Landlord::whereIn('id', $ids)->orderBy('legal_name')->get();
    }

    public function previous(BankCycle $cycle): ?BankCycle
    {
        return BankCycle::where('bank_account_id', $cycle->bank_account_id)->whereDate('to_date', '<', $cycle->from_date->toDateString())->orderByDesc('to_date')->first();
    }

    // ---- Lock and unlock ------------------------------------------------------------------------

    public function lock(BankCycle $cycle, User $by): BankCycle
    {
        if ($cycle->isLocked()) {
            throw ValidationException::withMessages(['cycle' => "{$cycle->label()} is already locked."]);
        }

        $report = $this->report($cycle);
        if (! $report['ok']) {
            $failed = collect($report['checks'])->reject(fn ($c) => $c['ok'])->map(fn ($c) => "{$c['label']}: {$c['detail']}")->implode(' ');
            throw ValidationException::withMessages(['cycle' => "{$cycle->label()} cannot be locked. {$failed}"]);
        }

        $cycle->update(['status' => BankCycle::LOCKED, 'locked_at' => now(), 'locked_by' => $by->id, 'reconciled_at' => $cycle->reconciled_at ?? now()]);
        AuditLog::record('bank_cycle.locked', $cycle, [], ['cycle' => $cycle->label(), 'account' => $cycle->account->name, 'closing' => Money::decimal($report['figures']['closing'])], userId: $by->id);

        return $cycle;
    }

    public function unlock(BankCycle $cycle, User $by, ?string $reason): BankCycle
    {
        if (! $by->can('unlock-bank-cycles')) {
            throw ValidationException::withMessages(['cycle' => 'Only the Owner (Super Admin) can unlock a bank cycle.']);
        }
        if (! $cycle->isLocked()) {
            throw ValidationException::withMessages(['cycle' => "{$cycle->label()} is not locked."]);
        }
        if (trim((string) $reason) === '') {
            throw ValidationException::withMessages(['unlock_reason' => 'A reason is required to unlock a bank cycle.']);
        }
        if ($this->locks->isPeriodLocked($cycle->period)) {
            throw ValidationException::withMessages(['cycle' => "The month {$cycle->period} is locked. Unlock the month first."]);
        }
        $later = BankCycle::where('bank_account_id', $cycle->bank_account_id)->where('status', BankCycle::LOCKED)->whereDate('from_date', '>', $cycle->to_date->toDateString())->orderBy('from_date')->first();
        if ($later) {
            throw ValidationException::withMessages(['cycle' => "{$later->label()} is locked and builds on this cycle. Unlock the later cycle first."]);
        }

        $cycle->update(['status' => BankCycle::REVIEW, 'unlocked_at' => now(), 'unlocked_by' => $by->id, 'unlock_reason' => $reason, 'locked_at' => null, 'locked_by' => null]);
        AuditLog::record('bank_cycle.unlocked', $cycle, [], ['cycle' => $cycle->label(), 'account' => $cycle->account->name, 'reason' => $reason], userId: $by->id);

        return $this->refresh($cycle);
    }

    /** @throws ValidationException when the date falls in a locked cycle of the account */
    public function assertOpen(BankAccount $account, string $date): void
    {
        $cycle = BankCycle::where('bank_account_id', $account->id)->where('status', BankCycle::LOCKED)
            ->whereDate('from_date', '<=', $date)->whereDate('to_date', '>=', $date)->first();

        if ($cycle) {
            throw ValidationException::withMessages(['cycle' => "{$account->name} {$cycle->label()} is locked. It is read-only until the Owner unlocks it."]);
        }
    }

    /** Set the statement's closing balance by hand, for a bank whose file carries no balances. */
    public function setStatementClosing(BankCycle $cycle, string $closing): BankCycle
    {
        if ($cycle->isLocked()) {
            throw ValidationException::withMessages(['cycle' => "{$cycle->label()} is locked."]);
        }
        $cycle->update(['statement_closing' => Money::decimal(Money::fils($closing))]);

        return $this->refresh($cycle);
    }

    /**
     * A cycle in which the account did not move: there is no file to upload, so a person confirms the
     * closing balance shown by the bank. It has to equal the balance carried forward.
     */
    public function confirmNoMovement(BankCycle $cycle, string $closing, User $by): BankCycle
    {
        if ($cycle->isLocked()) {
            throw ValidationException::withMessages(['cycle' => "{$cycle->label()} is locked."]);
        }
        if ($cycle->to_date->toDateString() >= Dubai::today()->toDateString()) {
            throw ValidationException::withMessages(['cycle' => "{$cycle->label()} has not ended yet."]);
        }
        if ($cycle->lines()->exists()) {
            throw ValidationException::withMessages(['cycle' => "{$cycle->label()} has bank lines. Upload the statement instead."]);
        }
        $opening = $this->openingBalance($cycle);
        if (Money::fils($closing) !== $opening) {
            throw ValidationException::withMessages(['closing' => 'With no movements the closing balance has to equal the balance brought forward, '.Money::format(Money::decimal($opening)).'. If the bank shows something else, upload the statement.']);
        }

        $cycle->update(['uploaded_at' => now(), 'statement_opening' => Money::decimal($opening), 'statement_closing' => Money::decimal($opening)]);
        AuditLog::record('bank_cycle.no_movement', $cycle, [], ['cycle' => $cycle->label(), 'account' => $cycle->account->name, 'closing' => Money::decimal($opening)], userId: $by->id);

        return $this->refresh($cycle);
    }

    // ---- What is due ----------------------------------------------------------------------------

    /**
     * Cycles that have ended with no statement uploaded.
     *
     * @return Collection<int, BankCycle> each with ->overdue (bool) and ->days_late (int)
     */
    public function due(): Collection
    {
        $this->ensureAll();
        $today = Dubai::today();
        $grace = (int) $this->settings->get('bank_upload_grace_days');

        return BankCycle::with('account')->whereNull('uploaded_at')->where('status', '!=', BankCycle::LOCKED)
            ->whereDate('to_date', '<=', $today->toDateString())
            ->whereHas('account', fn ($q) => $q->where('active', true)->whereNotIn('type', [BankAccount::CASH, BankAccount::CRYPTO]))
            ->orderBy('to_date')->get()
            ->each(function (BankCycle $cycle) use ($today, $grace) {
                $cycle->days_late = (int) CarbonImmutable::parse($cycle->to_date->toDateString())->diffInDays(CarbonImmutable::parse($today->toDateString()));
                $cycle->overdue = $cycle->days_late > $grace;
            });
    }

    /**
     * [RULE] A month can only be locked when every cycle of every bank account in it is locked.
     *
     * @return list<string> what still blocks the month; empty when it may be locked
     */
    public function monthBlockers(string $period): array
    {
        $this->ensureAll($period);

        return BankCycle::with('account')->where('period', $period)->where('status', '!=', BankCycle::LOCKED)
            ->whereHas('account', fn ($q) => $q->where('active', true))->orderBy('bank_account_id')->orderBy('number')->get()
            ->map(fn (BankCycle $c) => "{$c->account->name} {$c->label()} ({$c->statusLabel()})")->all();
    }
}
