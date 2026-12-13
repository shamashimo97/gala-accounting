<?php

namespace App\Services\Bank;

use App\Models\Account;
use App\Models\BankAccount;
use App\Models\BankCycle;
use App\Models\BankLine;
use App\Models\BankLineMatch;
use App\Models\Channel;
use App\Models\Company;
use App\Models\Document;
use App\Models\ExpectedMovement;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\Landlord;
use App\Models\Reservation;
use App\Services\Documents\DocumentPdf;
use App\Services\Ledger\LedgerReports;
use App\Support\Dubai;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;

/**
 * The Bank module's figures: tiles, queues, the bank reconciliation statement and the reports that go
 * into the audit pack. Read-only: nothing here posts or changes anything.
 *
 * Amounts are decimal strings unless a key says "fils".
 */
class BankReports
{
    /** Report key => title, for the reports that take a date range. */
    public const REPORTS = [
        'expected-vs-received' => 'Expected vs received',
        'ota-ageing' => 'OTA receivables ageing',
        'income-audit' => 'Income audit',
        'missing-money' => 'Missing money',
        'variances' => 'Variances',
    ];

    public function __construct(private BankCycles $cycles, private LedgerReports $ledger, private DocumentPdf $pdf) {}

    // ---- Tiles and queues -----------------------------------------------------------------------

    /** @return array<string, mixed> */
    public function kpis(): array
    {
        $today = Dubai::today();
        $due = $this->cycles->due();
        $open = ExpectedMovement::open()->get();
        $remaining = fn (Collection $rows) => Money::decimal($rows->sum(fn (ExpectedMovement $m) => Money::fils($m->bankAmount()) - Money::fils($m->matched_amount)));
        $within = fn (int $days) => $open->filter(fn ($m) => $m->expected_date->toDateString() <= $today->addDays($days)->toDateString());
        $month = BankLineMatch::whereNull('reversed_at')->where('kind', BankLineMatch::VARIANCE)
            ->whereHas('line', fn ($q) => $q->whereDate('booked_on', '>=', $today->startOfMonth()->toDateString()))->get();

        return [
            'cycles_due' => $due->count(),
            'cycles_overdue' => $due->where('overdue', true)->count(),
            'to_review' => BankLine::whereNotNull('bank_account_id')->where('status', 'suggested')->count(),
            'unmatched' => BankLine::whereNotNull('bank_account_id')->where('status', 'unmatched')->count(),
            'unexpected' => BankLine::whereNotNull('bank_account_id')->where('status', 'unmatched')->whereNull('suggestion')->count(),
            'missing_count' => $open->where('status', ExpectedMovement::OVERDUE)->where('direction', 'in')->count(),
            'missing_amount' => $remaining($open->where('status', ExpectedMovement::OVERDUE)->where('direction', 'in')),
            'in_7' => $remaining($within(7)->where('direction', 'in')),
            'out_7' => $remaining($within(7)->where('direction', 'out')),
            'in_30' => $remaining($within(30)->where('direction', 'in')),
            'out_30' => $remaining($within(30)->where('direction', 'out')),
            'variances_month' => Money::decimal($month->sum(fn ($v) => Money::fils($v->amount))),
            'variances_count' => $month->count(),
            'suspense' => Money::decimal(-$this->ledger->balance(Account::GALA, '1900')),
        ];
    }

    /** Money that should have arrived and has not, oldest first. */
    public function missingMoney(?string $asOf = null): Collection
    {
        $asOf = CarbonImmutable::parse($asOf ?? Dubai::today()->toDateString());

        return ExpectedMovement::open()->where('direction', 'in')->whereDate('overdue_on', '<', $asOf->toDateString())
            ->with(['channel', 'landlord', 'reservation'])->orderBy('expected_date')->get()
            ->map(function (ExpectedMovement $m) use ($asOf) {
                $m->outstanding = Money::decimal(Money::fils($m->bankAmount()) - Money::fils($m->matched_amount));
                $m->days_late = (int) CarbonImmutable::parse($m->expected_date->toDateString())->diffInDays($asOf);
                $m->bucket = $this->bucket($m->days_late);

                return $m;
            });
    }

    private function bucket(int $days): string
    {
        return match (true) {
            $days <= 0 => 'Not yet due', $days <= 7 => '1–7 days', $days <= 14 => '8–14 days', $days <= 30 => '15–30 days', $days <= 60 => '31–60 days', default => 'Over 60 days',
        };
    }

    public const BUCKETS = ['Not yet due', '1–7 days', '8–14 days', '15–30 days', '31–60 days', 'Over 60 days'];

    /** What each channel still owes, by how long it has been owed. */
    public function otaAgeing(?string $asOf = null): array
    {
        $asOf = CarbonImmutable::parse($asOf ?? Dubai::today()->toDateString());
        $rows = [];

        foreach (ExpectedMovement::open()->where('source', 'channel_payout')->with('channel')->get() as $m) {
            $name = $m->channel?->name ?? 'Unknown channel';
            $rows[$name] ??= ['channel' => $name, 'count' => 0, 'total' => 0] + array_fill_keys(self::BUCKETS, 0);
            $amount = Money::fils($m->bankAmount()) - Money::fils($m->matched_amount);
            $days = (int) CarbonImmutable::parse($m->expected_date->toDateString())->diffInDays($asOf, false);
            $rows[$name][$this->bucket($days)] += $amount;
            $rows[$name]['total'] += $amount;
            $rows[$name]['count']++;
        }
        ksort($rows);

        return array_map(fn ($row) => array_map(fn ($v) => is_int($v) && $v !== $row['count'] ? Money::decimal($v) : $v, ['count' => $row['count']] + $row), array_values($rows));
    }

    /** What is expected in and out, week by week, and how long each channel takes to pay. */
    public function forecast(int $weeks = 8): array
    {
        $start = Dubai::today()->startOfWeek();
        $open = ExpectedMovement::open()->get();
        $rows = [];

        $overdue = $open->filter(fn ($m) => $m->expected_date->toDateString() < $start->toDateString());
        $sum = fn (Collection $set, string $direction) => $set->where('direction', $direction)->sum(fn ($m) => Money::fils($m->bankAmount()) - Money::fils($m->matched_amount));
        $rows[] = ['label' => 'Already due', 'in' => Money::decimal($sum($overdue, 'in')), 'out' => Money::decimal($sum($overdue, 'out')), 'net' => Money::decimal($sum($overdue, 'in') - $sum($overdue, 'out'))];

        for ($i = 0; $i < $weeks; $i++) {
            $from = $start->addWeeks($i);
            $to = $from->addDays(6);
            $set = $open->filter(fn ($m) => $m->expected_date->toDateString() >= $from->toDateString() && $m->expected_date->toDateString() <= $to->toDateString());
            $rows[] = ['label' => $from->format('d M').' – '.$to->format('d M'), 'in' => Money::decimal($sum($set, 'in')), 'out' => Money::decimal($sum($set, 'out')), 'net' => Money::decimal($sum($set, 'in') - $sum($set, 'out'))];
        }

        return $rows;
    }

    /** Days from check-in to the money reaching the bank, per channel, over receipts of the last 90 days. */
    public function daysToPay(): array
    {
        $since = Dubai::today()->subDays(90)->toDateString();
        $rows = [];

        $matches = BankLineMatch::whereNull('reversed_at')->where('kind', BankLineMatch::EXPECTED)
            ->whereHas('expected', fn ($q) => $q->where('source', 'channel_payout'))
            ->whereHas('line', fn ($q) => $q->whereDate('booked_on', '>=', $since))->with(['line', 'expected.channel', 'expected.reservation'])->get();

        foreach ($matches->groupBy(fn ($m) => $m->expected->channel?->name ?? 'Unknown channel') as $channel => $set) {
            $days = $set->filter(fn ($m) => $m->expected->reservation)->map(fn ($m) => CarbonImmutable::parse($m->expected->reservation->check_in->toDateString())->diffInDays($m->line->bankDate(), false));
            $late = $set->map(fn ($m) => CarbonImmutable::parse($m->expected->expected_date->toDateString())->diffInDays($m->line->bankDate(), false));
            $rows[] = ['channel' => $channel, 'receipts' => $set->count(), 'days_from_check_in' => $days->isEmpty() ? null : round($days->avg(), 1), 'days_against_expected' => round($late->avg(), 1)];
        }

        return collect($rows)->sortBy('channel')->values()->all();
    }

    /**
     * One landlord: what the channels owe for their reservations against what the bank has shown, by month.
     *
     * @return array{months: array<string, array<string, mixed>>, outstanding: string, overdue: string}
     */
    public function landlordPosition(Landlord $landlord): array
    {
        $movements = ExpectedMovement::where('source', 'channel_payout')->where('landlord_id', $landlord->id)->where('estimate', false)->orderBy('expected_date')->get();
        $variances = BankLineMatch::whereNull('reversed_at')->where('kind', BankLineMatch::VARIANCE)->whereIn('expected_movement_id', $movements->pluck('id'))
            ->selectRaw('expected_movement_id, SUM(amount) AS total')->groupBy('expected_movement_id')->pluck('total', 'expected_movement_id');
        $months = [];
        $outstanding = $overdue = 0;

        foreach ($movements as $m) {
            $key = $m->expected_date->format('Y-m');
            $months[$key] ??= ['count' => 0, 'expected' => 0, 'received' => 0, 'variance' => 0, 'outstanding' => 0];
            $variance = Money::fils($variances[$m->id] ?? 0);
            $open = $m->isOpen() ? Money::fils($m->expected_net) - Money::fils($m->matched_amount) : 0;
            $months[$key]['count']++;
            $months[$key]['expected'] += Money::fils($m->expected_net);
            $months[$key]['received'] += $m->status === ExpectedMovement::WRITTEN_OFF ? 0 : Money::fils($m->matched_amount) + $variance;
            $months[$key]['variance'] += $variance;
            $months[$key]['outstanding'] += $open;
            $outstanding += $open;
            $overdue += $m->status === ExpectedMovement::OVERDUE ? $open : 0;
        }

        return [
            'months' => array_map(fn ($row) => ['count' => $row['count']] + array_map(fn ($v) => Money::decimal($v), array_diff_key($row, ['count' => 0])), $months),
            'outstanding' => Money::decimal($outstanding), 'overdue' => Money::decimal($overdue),
        ];
    }

    // ---- Range reports --------------------------------------------------------------------------

    /** Every movement expected in the range, with what the bank showed for it. */
    public function expectedVsReceived(string $from, string $to): Collection
    {
        return ExpectedMovement::whereDate('expected_date', '>=', $from)->whereDate('expected_date', '<=', $to)
            ->with(['channel', 'landlord', 'matches.line.account', 'matches.line.cycle'])->orderBy('expected_date')->orderBy('id')->get()
            ->map(function (ExpectedMovement $m) {
                $settled = $m->matches->where('kind', BankLineMatch::EXPECTED);
                $variance = BankLineMatch::whereNull('reversed_at')->where('kind', BankLineMatch::VARIANCE)->where('expected_movement_id', $m->id)->get();
                $sign = $m->direction === 'in' ? 1 : -1;
                $m->received = Money::decimal($sign * ($settled->sum(fn ($x) => Money::fils($x->amount)) + $variance->sum(fn ($x) => Money::fils($x->amount))));
                $m->variance = Money::decimal($sign * $variance->sum(fn ($x) => Money::fils($x->amount)));
                $m->variance_notes = $variance->map(fn ($v) => $v->categoryLabel().': '.$v->note)->implode('; ');
                $m->bank_dates = $settled->map(fn ($x) => $x->line->bankDate())->unique()->implode(', ');
                $m->bank_refs = $settled->map(fn ($x) => $x->line->reference)->filter()->unique()->implode(', ');
                $m->cycle_labels = $settled->map(fn ($x) => $x->line->account?->name.' '.$x->line->cycle?->label())->unique()->implode(', ');

                return $m;
            });
    }

    /** Every variance confirmed on a bank line in the range. */
    public function variances(string $from, string $to): Collection
    {
        return BankLineMatch::whereNull('reversed_at')->where('kind', BankLineMatch::VARIANCE)
            ->whereHas('line', fn ($q) => $q->whereDate('booked_on', '>=', $from)->whereDate('booked_on', '<=', $to))
            ->with(['line.account', 'line.cycle', 'expected.channel', 'journalEntry', 'createdBy', 'attachments'])->get()
            ->sortBy(fn ($v) => $v->line->bankDate())->values();
    }

    /**
     * Income audit: every stay with a date of supply in the range, from the guest's money to the bank line.
     * Ties what was invoiced to what the channel paid and where it sits in a bank statement.
     */
    public function incomeAudit(string $from, string $to): Collection
    {
        $supplies = JournalEntry::standing()->posted()->where('book', Account::GALA)->where('stage', 'S2')
            ->whereDate('entry_date', '>=', $from)->whereDate('entry_date', '<=', $to)->whereNotNull('reservation_id')->get()->keyBy('reservation_id');
        $receivable = Account::of(Account::GALA, '1100')->id;
        $owed = JournalLine::whereIn('journal_entry_id', $supplies->pluck('id'))->where('account_id', $receivable)
            ->selectRaw('journal_entry_id, SUM(debit) - SUM(credit) AS net')->groupBy('journal_entry_id')->pluck('net', 'journal_entry_id');
        $movements = ExpectedMovement::where('source', 'channel_payout')->whereIn('reservation_id', $supplies->keys())
            ->with(['matches.line.account', 'matches.line.cycle', 'matches.line.import'])->get()->keyBy('reservation_id');
        $invoices = Document::whereIn('reservation_id', $supplies->keys())->where('type', 'tax_invoice_guest')->orderBy('id')->get()->groupBy('reservation_id');

        return Reservation::whereIn('id', $supplies->keys())->with(['channel'])->orderBy('check_in')->get()->map(function (Reservation $r) use ($supplies, $owed, $movements, $invoices) {
            $m = $movements->get($r->id);
            $settled = $m ? $m->matches->where('kind', BankLineMatch::EXPECTED) : collect();
            $variance = $m ? BankLineMatch::whereNull('reversed_at')->where('kind', BankLineMatch::VARIANCE)->where('expected_movement_id', $m->id)->get() : collect();
            $expected = Money::fils($owed[$supplies[$r->id]->id] ?? 0);
            $received = $settled->sum(fn ($x) => Money::fils($x->amount)) + $variance->sum(fn ($x) => Money::fils($x->amount));

            return [
                'reservation' => $r->hostaway_reservation_id, 'reservation_id' => $r->id, 'confirmation' => $r->channel_confirmation_code, 'channel' => $r->channel?->name,
                'guest' => $r->guest_name, 'check_in' => $r->check_in->format('Y-m-d'), 'check_out' => $r->check_out->format('Y-m-d'),
                'supply_date' => $supplies[$r->id]->entry_date->format('Y-m-d'), 'supply_entry' => $supplies[$r->id]->ref,
                'tax_invoice' => $invoices->get($r->id)?->pluck('serial')->filter()->implode(', ') ?: '',
                'guest_paid' => $r->total_guest_paid, 'expected' => Money::decimal($expected), 'received' => Money::decimal($received),
                'variance' => Money::decimal($variance->sum(fn ($x) => Money::fils($x->amount))),
                'outstanding' => Money::decimal($m && in_array($m->status, [ExpectedMovement::MATCHED, ExpectedMovement::WRITTEN_OFF], true) ? 0 : $expected - $settled->sum(fn ($x) => Money::fils($x->amount))),
                'status' => $m?->statusLabel() ?? 'Not in the register',
                'bank_date' => $settled->map(fn ($x) => $x->line->bankDate())->unique()->implode(', '),
                'bank_reference' => $settled->map(fn ($x) => $x->line->reference)->filter()->unique()->implode(', '),
                'bank_account' => $settled->map(fn ($x) => $x->line->account?->name)->unique()->implode(', '),
                'cycle' => $settled->map(fn ($x) => $x->line->cycle?->label())->unique()->implode(', '),
                'file' => $settled->map(fn ($x) => $x->line->import?->original_name)->unique()->implode(', '),
                'file_sha256' => $settled->map(fn ($x) => $x->line->import?->sha256)->unique()->implode(', '),
            ];
        });
    }

    // ---- Bank reconciliation statement ----------------------------------------------------------

    /**
     * The bank reconciliation statement of one account for a cycle, a month or any range:
     * balance per bank statement, less what the bank shows and the ledger does not, plus what the ledger
     * shows and the bank does not, equals the balance per ledger.
     *
     * @return array<string, mixed>
     */
    public function reconciliation(BankAccount $account, string $from, string $to): array
    {
        $lines = BankLine::where('bank_account_id', $account->id)->whereDate('booked_on', '>=', $from)->whereDate('booked_on', '<=', $to)
            ->with(['matches.expected', 'matches.journalEntry', 'import'])->orderBy('booked_on')->orderBy('id')->get();
        $cycles = BankCycle::where('bank_account_id', $account->id)->whereDate('to_date', '>=', $from)->whereDate('from_date', '<=', $to)->orderBy('from_date')->get();

        $opening = $this->cycles->balanceAt($account, CarbonImmutable::parse($from)->subDay()->toDateString());
        $closing = $this->cycles->balanceAt($account, $to);

        // In AED, which is what the ledger carries.
        $bankAed = Money::fils(BankLine::where('bank_account_id', $account->id)->whereDate('booked_on', '<=', $to)->sum('amount'))
            + ($account->opening_entry_id ? (int) JournalEntry::find($account->opening_entry_id)->lines->where('account_id', $account->account_id)->sum(fn ($l) => Money::fils($l->debit) - Money::fils($l->credit)) : 0);
        $ledger = $this->ledger->balance(Account::GALA, $account->glCode(), null, $to);

        // On the bank, not in the ledger: lines nobody has confirmed yet (to the end date, whatever the range).
        $unposted = BankLine::where('bank_account_id', $account->id)->whereDate('booked_on', '<=', $to)->where('status', '!=', 'matched')->orderBy('booked_on')->get();

        // In the ledger, not on the bank: standing entries on this account's ledger account that no bank line carries.
        $linked = BankLineMatch::whereNull('reversed_at')->whereNotNull('journal_entry_id')->whereHas('line', fn ($q) => $q->where('bank_account_id', $account->id))->pluck('journal_entry_id')->unique();
        $outstanding = JournalLine::where('account_id', $account->account_id)
            ->whereHas('entry', fn ($q) => $q->standing()->posted()->whereDate('entry_date', '<=', $to)->where('stage', '!=', 'OPEN'))
            ->whereNotIn('journal_entry_id', $linked)->with('entry')->get()
            ->groupBy('journal_entry_id')->map(fn ($set) => ['entry' => $set->first()->entry, 'amount' => $set->sum(fn ($l) => Money::fils($l->debit) - Money::fils($l->credit))])
            ->filter(fn ($row) => $row['amount'] !== 0)->sortBy(fn ($row) => $row['entry']->entry_date)->values();

        // Linked entries dated after the range end, or bank lines after it carrying entries dated inside it, cancel out below.
        $timing = $bankAed - $unposted->sum(fn ($l) => Money::fils($l->amount)) + $outstanding->sum('amount') - $ledger;

        return [
            'account' => $account, 'from' => $from, 'to' => $to, 'currency' => $account->currency, 'cycles' => $cycles, 'lines' => $lines,
            'opening_fils' => $opening, 'closing_fils' => $closing,
            'money_in_fils' => $this->cycles->movement($account, $from, $to, 'CASE WHEN amount > 0 THEN COALESCE(amount_fcy, amount) ELSE 0 END'),
            'money_out_fils' => $this->cycles->movement($account, $from, $to, 'CASE WHEN amount < 0 THEN COALESCE(amount_fcy, amount) ELSE 0 END'),
            'bank_aed_fils' => $bankAed, 'ledger_fils' => $ledger,
            'unposted' => $unposted, 'unposted_fils' => $unposted->sum(fn ($l) => Money::fils($l->amount)),
            'outstanding' => $outstanding, 'outstanding_fils' => $outstanding->sum('amount'),
            'difference_fils' => $timing, 'ties' => $timing === 0,
            'reconciled' => $timing === 0 && $unposted->isEmpty() && $outstanding->isEmpty(),
            'locked' => $cycles->isNotEmpty() && $cycles->every(fn (BankCycle $c) => $c->isLocked()),
            'statuses' => $cycles->map(fn (BankCycle $c) => $c->label().': '.$c->statusLabel())->implode(' · '),
            'generated' => Dubai::now()->format('d M Y H:i'),
        ];
    }

    public function reconciliationPdf(BankAccount $account, string $from, string $to): string
    {
        return $this->pdf->renderHtml(view('bank.reports.reconciliation-pdf', ['r' => $this->reconciliation($account, $from, $to), 'company' => Company::current()])->render());
    }

    /** The reconciliation statement as a workbook: summary, every bank line with what it was matched to, and the reconciling items. */
    public function reconciliationXlsx(BankAccount $account, string $from, string $to): string
    {
        $r = $this->reconciliation($account, $from, $to);
        $d = fn (int $fils) => (float) Money::decimal($fils);

        $summary = [
            ['Bank reconciliation statement'], ['Account', $account->name], ['Bank', $account->bank], ['IBAN', $account->maskedIban()], ['Currency', $account->currency],
            ['Ledger account', $account->glCode().' '.$account->ledgerAccount?->name], ['Period', $from.' to '.$to], ['Cycles', $r['statuses']], ['Generated (Dubai)', $r['generated']], [],
            ['Statement ('.$account->currency.')'], ['Opening balance', $d($r['opening_fils'])], ['Money in', $d($r['money_in_fils'])], ['Money out', $d($r['money_out_fils'])], ['Closing balance', $d($r['closing_fils'])], [],
            ['Reconciliation (AED)'], ['Balance per bank statement at '.$to, $d($r['bank_aed_fils'])],
            ['Less: on the bank statement, not yet in the ledger', $d(-$r['unposted_fils'])], ['Add: in the ledger, not yet on the bank statement', $d($r['outstanding_fils'])],
            ['Balance per ledger at '.$to, $d($r['ledger_fils'])], ['Difference', $d($r['difference_fils'])], ['Result', $r['reconciled'] ? 'Reconciled to zero' : ($r['ties'] ? 'Ties, with reconciling items listed' : 'DOES NOT TIE')],
        ];

        $lines = [['Date', 'Value date', 'Reference', 'Description', 'Amount ('.$account->currency.')', 'Amount (AED)', 'Balance', 'Status', 'Matched to', 'Variances', 'Journal entries', 'Method', 'Statement file', 'File SHA-256']];
        foreach ($r['lines'] as $l) {
            $lines[] = [$l->booked_on->format('Y-m-d'), $l->value_date?->format('Y-m-d'), $l->reference, $l->description, (float) ($l->amount_fcy ?? $l->amount), (float) $l->amount,
                $l->running_balance !== null ? (float) $l->running_balance : null, ucfirst($l->status),
                $l->matches->where('kind', '!=', BankLineMatch::VARIANCE)->map(fn ($m) => $m->expected?->description ?? ($m->categoryLabel().($m->note ? ': '.$m->note : '')))->implode('; '),
                $l->matches->where('kind', BankLineMatch::VARIANCE)->map(fn ($m) => $m->categoryLabel().' '.$m->amount.': '.$m->note)->implode('; '),
                $l->matches->map(fn ($m) => $m->journalEntry?->ref)->filter()->unique()->implode(', '), $l->match_method, $l->import?->original_name, $l->import?->sha256];
        }

        $items = [['Reconciling item', 'Date', 'Reference', 'Description', 'Amount (AED)']];
        foreach ($r['unposted'] as $l) {
            $items[] = ['On the bank, not in the ledger', $l->booked_on->format('Y-m-d'), $l->reference, $l->description, (float) $l->amount];
        }
        foreach ($r['outstanding'] as $row) {
            $items[] = ['In the ledger, not on the bank', $row['entry']->entry_date->format('Y-m-d'), $row['entry']->ref, $row['entry']->description, $d($row['amount'])];
        }

        return $this->workbook(['Summary' => $summary, 'Bank lines' => $lines, 'Reconciling items' => $items]);
    }

    // ---- Exports --------------------------------------------------------------------------------

    /**
     * A range report as rows ready for a spreadsheet: a heading row, then the data.
     *
     * @return list<list<mixed>>
     */
    public function rows(string $report, string $from, string $to): array
    {
        $f = fn ($decimal) => $decimal === null || $decimal === '' ? null : (float) $decimal;

        return match ($report) {
            'expected-vs-received' => [
                ['Expected date', 'Kind', 'Channel', 'Landlord', 'Reference', 'Description', 'Direction', 'Expected', 'Received', 'Variance', 'Variance notes', 'Status', 'Bank date', 'Bank reference', 'Cycle'],
                ...$this->expectedVsReceived($from, $to)->map(fn ($m) => [$m->expected_date->format('Y-m-d'), $m->sourceLabel(), $m->channel?->name, $m->landlord?->code, $m->reference, $m->description,
                    $m->direction === 'in' ? 'In' : 'Out', $f($m->expected_net), $f($m->received), $f($m->variance), $m->variance_notes, $m->statusLabel().($m->estimate ? ' (estimate)' : ''), $m->bank_dates, $m->bank_refs, $m->cycle_labels])->all(),
            ],
            'ota-ageing' => [
                ['Channel', 'Open payouts', ...self::BUCKETS, 'Total'],
                ...array_map(fn ($row) => [$row['channel'], $row['count'], ...array_map(fn ($b) => $f($row[$b]), self::BUCKETS), $f($row['total'])], $this->otaAgeing($to)),
            ],
            'income-audit' => [
                ['Reservation', 'Confirmation code', 'Channel', 'Guest', 'Check-in', 'Check-out', 'Date of supply', 'Supply entry', 'Tax invoice', 'Guest paid', 'Expected from channel', 'Received', 'Variance', 'Outstanding', 'Status', 'Bank date', 'Bank reference', 'Bank account', 'Cycle', 'Statement file', 'File SHA-256'],
                ...$this->incomeAudit($from, $to)->map(fn ($r) => [$r['reservation'], $r['confirmation'], $r['channel'], $r['guest'], $r['check_in'], $r['check_out'], $r['supply_date'], $r['supply_entry'], $r['tax_invoice'],
                    $f($r['guest_paid']), $f($r['expected']), $f($r['received']), $f($r['variance']), $f($r['outstanding']), $r['status'], $r['bank_date'], $r['bank_reference'], $r['bank_account'], $r['cycle'], $r['file'], $r['file_sha256']])->all(),
            ],
            'missing-money' => [
                ['Expected date', 'Days late', 'Age', 'Kind', 'Channel', 'Reference', 'Description', 'Expected', 'Received so far', 'Outstanding'],
                ...$this->missingMoney($to)->map(fn ($m) => [$m->expected_date->format('Y-m-d'), $m->days_late, $m->bucket, $m->sourceLabel(), $m->channel?->name, $m->reference, $m->description, $f($m->bankAmount()), $f($m->matched_amount), $f($m->outstanding)])->all(),
            ],
            'variances' => [
                ['Bank date', 'Account', 'Cycle', 'Category', 'Amount', 'Channel', 'Against', 'Note', 'Journal entry', 'Attachments', 'Confirmed by', 'Bank reference'],
                ...$this->variances($from, $to)->map(fn ($v) => [$v->line->bankDate(), $v->line->account?->name, $v->line->cycle?->label(), $v->categoryLabel(), $f($v->amount), $v->expected?->channel?->name,
                    $v->expected?->description, $v->note, $v->journalEntry?->ref, $v->attachments->count(), $v->createdBy?->name, $v->line->reference])->all(),
            ],
        };
    }

    public function xlsx(string $report, string $from, string $to): string
    {
        return $this->workbook([mb_substr(self::REPORTS[$report], 0, 31) => [[self::REPORTS[$report].', '.$from.' to '.$to], [], ...$this->rows($report, $from, $to)]]);
    }

    public function csv(string $report, string $from, string $to): string
    {
        return "\xEF\xBB\xBF".implode("\r\n", array_map(fn (array $row) => implode(',', array_map(function ($cell) {
            $cell = (string) $cell;
            // A cell that starts like a formula is written as text, so a spreadsheet does not run it.
            if ($cell !== '' && in_array($cell[0], ['=', '+', '@', "\t", "\r"], true)) {
                $cell = "'".$cell;
            }

            return preg_match('/[",\r\n]/', $cell) ? '"'.str_replace('"', '""', $cell).'"' : $cell;
        }, $row)), $this->rows($report, $from, $to)));
    }

    /**
     * @param  array<string, list<list<mixed>>>  $sheets  sheet name => rows
     * @return string the workbook's bytes
     */
    private function workbook(array $sheets): string
    {
        $path = tempnam(sys_get_temp_dir(), 'gala-xlsx');
        $writer = new Writer;
        $writer->openToFile($path);
        $first = true;

        foreach ($sheets as $name => $rows) {
            $sheet = $first ? $writer->getCurrentSheet() : $writer->addNewSheetAndMakeItCurrent();
            $sheet->setName(mb_substr(preg_replace('~[\\\\/?*\[\]:]~', ' ', $name), 0, 31));
            $first = false;
            foreach ($rows as $row) {
                $writer->addRow(Row::fromValues(array_map(function ($cell) {
                    // Text that starts like a formula is written as text.
                    return is_string($cell) && $cell !== '' && in_array($cell[0], ['=', '+', '@'], true) ? "'".$cell : $cell;
                }, $row)));
            }
        }
        $writer->close();
        $bytes = file_get_contents($path);
        @unlink($path);

        return $bytes;
    }

    public function channels(): Collection
    {
        return Channel::orderBy('sort')->get();
    }
}
