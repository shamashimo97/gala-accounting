<?php

namespace App\Services\Ledger;

use App\Models\Account;
use App\Models\BankAccount;
use App\Models\JournalEntry;
use App\Models\Landlord;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Financial statements straight from the posted journals: profit and loss, balance sheet, trial balance
 * (opening, movement, closing) and cash flow, for Gala Guests' book or one landlord's book, for any
 * period, with a comparative column.
 *
 * [RULE] Read-only. Memo entries never count. Amounts are integer fils; every statement proves itself
 * (the balance sheet balances, the cash flow ties to the bank accounts, the trial balance balances).
 *
 * There are no year-end closing entries: retained earnings are worked out (income less expenses up to the
 * start of the financial year), and the year's profit is shown on its own line, as an accountant expects.
 */
class FinancialStatements
{
    /** Gala costs that vary with bookings: shown as direct costs above gross profit. */
    public const GALA_DIRECT_COSTS = ['6050', '6100', '6900'];

    /** Gala expense codes from here up are "other gains and losses" (foreign exchange). */
    public const GALA_OTHER_FROM = '6800';

    public const COMPARE = ['previous' => 'Previous period', 'last_year' => 'Same period last year', 'none' => 'No comparative'];

    /**
     * Resolve a period from a preset or explicit dates, plus its comparative period.
     *
     * @return array{from: string, to: string, label: string, compare: ?array{from: string, to: string, label: string}, fy_start: string}
     */
    public function period(?string $preset, ?string $from, ?string $to, string $compare = 'previous'): array
    {
        $today = CarbonImmutable::now(config('gala.timezone'))->startOfDay();
        $valid = fn ($d) => is_string($d) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d);

        [$start, $end] = match ($preset) {
            'this_month' => [$today->startOfMonth(), $today],
            'last_month' => [$today->subMonthNoOverflow()->startOfMonth(), $today->subMonthNoOverflow()->endOfMonth()],
            'this_quarter' => [$today->firstOfQuarter(), $today],
            'last_quarter' => [$today->subQuarterNoOverflow()->firstOfQuarter(), $today->subQuarterNoOverflow()->lastOfQuarter()],
            'last_year' => [$this->fyStart($today)->subYear(), $this->fyStart($today)->subDay()],
            'custom' => [$valid($from) ? CarbonImmutable::parse($from) : $this->fyStart($today), $valid($to) ? CarbonImmutable::parse($to) : $today],
            default => [$this->fyStart($today), $today], // year to date
        };
        if ($end->lt($start)) {
            [$start, $end] = [$end, $start];
        }

        $cmp = match ($compare) {
            'none' => null,
            'last_year' => [$start->subYearNoOverflow(), $this->sameDayLastYear($end)],
            default => $this->previous($start, $end),
        };

        return [
            'from' => $start->toDateString(), 'to' => $end->toDateString(), 'label' => $this->label($start, $end),
            'compare' => $cmp ? ['from' => $cmp[0]->toDateString(), 'to' => $cmp[1]->toDateString(), 'label' => $this->label($cmp[0], $cmp[1])] : null,
            'fy_start' => $this->fyStart($end)->toDateString(),
        ];
    }

    public function fyStart(CarbonImmutable $date): CarbonImmutable
    {
        $month = (int) config('gala.financial_year_start_month', 1);
        $start = $date->setDate($date->year, $month, 1)->startOfDay();

        return $start->gt($date) ? $start->subYear() : $start;
    }

    /**
     * Profit and loss for a period (and its comparative).
     *
     * @return array{sections: list<array>, totals: array<string, array{0: int, 1: ?int}>, book: string}
     */
    public function profitAndLoss(string $book, ?int $landlordId, array $period): array
    {
        $cur = $this->nets($book, $landlordId, $period['from'], $period['to']);
        $cmp = $period['compare'] ? $this->nets($book, $landlordId, $period['compare']['from'], $period['compare']['to']) : null;
        $accounts = $this->accounts($book)->whereIn('type', ['income', 'expense']);

        // Income shows as a positive figure (credits), costs as a positive figure (debits).
        $row = fn (Account $a) => [
            'code' => $a->code, 'name' => $a->name, 'account_id' => $a->id,
            'amount' => $a->type === 'income' ? -($cur[$a->id] ?? 0) : ($cur[$a->id] ?? 0),
            'compare' => $cmp === null ? null : ($a->type === 'income' ? -($cmp[$a->id] ?? 0) : ($cmp[$a->id] ?? 0)),
        ];
        $active = fn (array $r) => $r['amount'] !== 0 || ($r['compare'] ?? 0) !== 0;

        $income = $accounts->where('type', 'income')->map($row)->filter($active)->values();
        $expenses = $accounts->where('type', 'expense')->map($row)->filter($active)->values();

        if ($book === Account::GALA) {
            $direct = $expenses->filter(fn ($r) => in_array($r['code'], self::GALA_DIRECT_COSTS, true))->values();
            $other = $expenses->filter(fn ($r) => $r['code'] >= self::GALA_OTHER_FROM && ! in_array($r['code'], self::GALA_DIRECT_COSTS, true))->values();
            $operating = $expenses->filter(fn ($r) => $r['code'] < self::GALA_OTHER_FROM && ! in_array($r['code'], self::GALA_DIRECT_COSTS, true))->values();
            $sections = [
                ['key' => 'revenue', 'title' => 'Revenue', 'rows' => $income, 'sign' => 1],
                ['key' => 'direct', 'title' => 'Direct costs', 'rows' => $direct, 'sign' => -1],
                ['key' => 'operating', 'title' => 'Operating expenses', 'rows' => $operating, 'sign' => -1],
                ['key' => 'other', 'title' => 'Other gains and losses', 'rows' => $other, 'sign' => -1],
            ];
        } else {
            $sections = [
                ['key' => 'revenue', 'title' => 'Rental revenue', 'rows' => $income, 'sign' => 1],
                ['key' => 'direct', 'title' => 'Channel costs', 'rows' => $expenses->filter(fn ($r) => $r['code'] < '5600')->values(), 'sign' => -1],
                ['key' => 'operating', 'title' => 'Management and operating costs', 'rows' => $expenses->filter(fn ($r) => $r['code'] >= '5600')->values(), 'sign' => -1],
                ['key' => 'other', 'title' => 'Other', 'rows' => collect(), 'sign' => -1],
            ];
        }

        $sum = fn (string $key, string $col) => collect($sections)->firstWhere('key', $key)['rows']->sum(fn ($r) => $r[$col] ?? 0);
        $pair = fn (callable $f) => [$f('amount'), $cmp === null ? null : $f('compare')];

        $totals = [
            'revenue' => $pair(fn ($c) => $sum('revenue', $c)),
            'direct' => $pair(fn ($c) => $sum('direct', $c)),
            'gross_profit' => $pair(fn ($c) => $sum('revenue', $c) - $sum('direct', $c)),
            'operating' => $pair(fn ($c) => $sum('operating', $c)),
            'operating_profit' => $pair(fn ($c) => $sum('revenue', $c) - $sum('direct', $c) - $sum('operating', $c)),
            'other' => $pair(fn ($c) => $sum('other', $c)),
            'net_profit' => $pair(fn ($c) => $sum('revenue', $c) - $sum('direct', $c) - $sum('operating', $c) - $sum('other', $c)),
        ];

        return ['sections' => $sections, 'totals' => $totals, 'book' => $book];
    }

    /**
     * Balance sheet at the end of the period (and at the end of the comparative period).
     *
     * @return array{groups: list<array>, totals: array<string, array{0: int, 1: ?int}>, balanced: bool, suspense: int}
     */
    public function balanceSheet(string $book, ?int $landlordId, array $period): array
    {
        $asOf = $period['to'];
        $cmpAsOf = $period['compare']['to'] ?? null;
        $cur = $this->nets($book, $landlordId, null, $asOf);
        $cmp = $cmpAsOf ? $this->nets($book, $landlordId, null, $cmpAsOf) : null;
        $accounts = $this->accounts($book);

        $row = fn (Account $a, array $nets) => $a->isDebitNormal() ? ($nets[$a->id] ?? 0) : -($nets[$a->id] ?? 0);
        $rows = fn (string $type) => $accounts->where('type', $type)->map(fn (Account $a) => [
            'code' => $a->code, 'name' => $a->name, 'account_id' => $a->id,
            'amount' => $row($a, $cur), 'compare' => $cmp === null ? null : $row($a, $cmp),
        ])->filter(fn ($r) => $r['amount'] !== 0 || ($r['compare'] ?? 0) !== 0)->values();

        // Profit: this financial year's to date, and everything before it (retained).
        $earnings = function (string $date) use ($book, $landlordId) {
            $fy = $this->fyStart(CarbonImmutable::parse($date))->toDateString();
            $before = $this->profit($book, $landlordId, null, CarbonImmutable::parse($fy)->subDay()->toDateString());
            $year = $this->profit($book, $landlordId, $fy, $date);

            return [$before, $year];
        };
        [$retained, $year] = $earnings($asOf);
        [$cRetained, $cYear] = $cmpAsOf ? $earnings($cmpAsOf) : [null, null];

        $equity = $rows('equity');
        $equity->push(['code' => '', 'name' => 'Retained earnings', 'account_id' => null, 'amount' => $retained, 'compare' => $cRetained]);
        $equity->push(['code' => '', 'name' => $book === Account::GALA ? 'Profit for the year to date' : 'Net income for the year to date', 'account_id' => null, 'amount' => $year, 'compare' => $cYear]);
        $equity = $equity->filter(fn ($r) => $r['amount'] !== 0 || ($r['compare'] ?? 0) !== 0)->values();

        $groups = [
            ['key' => 'assets', 'title' => 'Assets', 'rows' => $rows('asset')],
            ['key' => 'liabilities', 'title' => 'Liabilities', 'rows' => $rows('liability')],
            ['key' => 'equity', 'title' => 'Equity', 'rows' => $equity],
        ];
        $total = fn (string $key, string $col) => collect($groups)->firstWhere('key', $key)['rows']->sum(fn ($r) => $r[$col] ?? 0);
        $pair = fn (string $key) => [$total($key, 'amount'), $cmp === null ? null : $total($key, 'compare')];

        $totals = ['assets' => $pair('assets'), 'liabilities' => $pair('liabilities'), 'equity' => $pair('equity')];
        $totals['liabilities_and_equity'] = [$totals['liabilities'][0] + $totals['equity'][0], $cmp === null ? null : $totals['liabilities'][1] + $totals['equity'][1]];

        $suspense = $book === Account::GALA ? ($cur[Account::of(Account::GALA, '1900')->id] ?? 0) : 0;

        return [
            'groups' => $groups, 'totals' => $totals, 'suspense' => $suspense,
            'balanced' => $totals['assets'][0] === $totals['liabilities_and_equity'][0] && ($cmp === null || $totals['assets'][1] === $totals['liabilities_and_equity'][1]),
        ];
    }

    /**
     * Trial balance for the period: opening balance, debits and credits in the period, closing balance.
     *
     * @return array{rows: Collection, totals: array<string, int>, balanced: bool}
     */
    public function trialBalance(string $book, ?int $landlordId, array $period): array
    {
        $opening = $this->nets($book, $landlordId, null, CarbonImmutable::parse($period['from'])->subDay()->toDateString());
        $moves = $this->sums($book, $landlordId, $period['from'], $period['to']);

        $rows = $this->accounts($book)->map(function (Account $a) use ($opening, $moves) {
            $open = $opening[$a->id] ?? 0;
            [$dr, $cr] = $moves[$a->id] ?? [0, 0];
            $close = $open + $dr - $cr;

            return [
                'code' => $a->code, 'name' => $a->name, 'type' => $a->type, 'account_id' => $a->id,
                'opening_debit' => max($open, 0), 'opening_credit' => max(-$open, 0),
                'debit' => $dr, 'credit' => $cr,
                'closing_debit' => max($close, 0), 'closing_credit' => max(-$close, 0),
            ];
        })->filter(fn ($r) => $r['opening_debit'] || $r['opening_credit'] || $r['debit'] || $r['credit'])->values();

        $totals = [];
        foreach (['opening_debit', 'opening_credit', 'debit', 'credit', 'closing_debit', 'closing_credit'] as $col) {
            $totals[$col] = $rows->sum($col);
        }

        return [
            'rows' => $rows, 'totals' => $totals,
            'balanced' => $totals['opening_debit'] === $totals['opening_credit'] && $totals['debit'] === $totals['credit'] && $totals['closing_debit'] === $totals['closing_credit'],
        ];
    }

    /**
     * Cash flow for Gala Guests (direct method): every posted entry that moves a bank account is read through
     * its other lines, so each line says where the money came from or went to. Bank-to-bank transfers net to nil.
     *
     * @return array{sections: list<array>, opening: array, closing: array, net: array, ties: bool, client_money: array}
     */
    public function cashFlow(array $period): array
    {
        $cashIds = $this->cashAccountIds();
        $flows = fn (string $from, string $to) => $this->contraFlows($cashIds, $from, $to);
        $cur = $flows($period['from'], $period['to']);
        $cmp = $period['compare'] ? $flows($period['compare']['from'], $period['compare']['to']) : null;

        $accounts = $this->accounts(Account::GALA)->keyBy('id');
        $ids = collect(array_keys($cur))->merge(array_keys($cmp ?? []))->unique();
        $lines = $ids->map(fn ($id) => [
            'code' => $accounts[$id]->code, 'name' => $accounts[$id]->name, 'type' => $accounts[$id]->type,
            'amount' => $cur[$id] ?? 0, 'compare' => $cmp === null ? null : ($cmp[$id] ?? 0),
            'section' => match (true) {
                $accounts[$id]->code === '3900' => 'opening',
                $accounts[$id]->type === 'equity' => 'financing',
                $accounts[$id]->code === Account::CLIENT_MONEY => 'client',
                default => 'operating',
            },
        ])->sortBy('code')->values();

        $sections = [];
        foreach (['operating' => 'Operating activities (Gala Guests\' own)', 'client' => 'Client money (held for landlords)', 'financing' => 'Financing activities', 'opening' => 'Opening balances taken on'] as $key => $title) {
            $rows = $lines->where('section', $key)->values();
            $sections[] = ['key' => $key, 'title' => $title, 'rows' => $rows, 'total' => [$rows->sum('amount'), $cmp === null ? null : $rows->sum('compare')]];
        }

        $balance = fn (?string $date) => $date === null ? 0 : collect($this->nets(Account::GALA, null, null, $date))->only($cashIds)->sum();
        $dayBefore = fn (string $d) => CarbonImmutable::parse($d)->subDay()->toDateString();
        $opening = [$balance($dayBefore($period['from'])), $cmp === null ? null : $balance($dayBefore($period['compare']['from']))];
        $closing = [$balance($period['to']), $cmp === null ? null : $balance($period['compare']['to'])];
        $net = [array_sum(array_column(array_map(fn ($s) => ['t' => $s['total'][0]], $sections), 't')),
            $cmp === null ? null : array_sum(array_map(fn ($s) => $s['total'][1], $sections))];

        // Client money in the bank versus what Gala owes landlords.
        $clientBanks = BankAccount::query()->get()->filter(fn (BankAccount $b) => $b->holdsClientMoney())->pluck('account_id')->filter()->all();
        $nets = $this->nets(Account::GALA, null, null, $period['to']);

        return [
            'sections' => $sections, 'opening' => $opening, 'closing' => $closing, 'net' => $net,
            'ties' => $opening[0] + $net[0] === $closing[0] && ($cmp === null || $opening[1] + $net[1] === $closing[1]),
            'client_money' => [
                'bank' => collect($nets)->only($clientBanks)->sum(),
                'liability' => -($nets[Account::of(Account::GALA, Account::CLIENT_MONEY)->id] ?? 0),
                'has_client_bank' => $clientBanks !== [],
            ],
        ];
    }

    /** Net profit (income less expenses) between two dates, in fils; null from = since the beginning. */
    public function profit(string $book, ?int $landlordId, ?string $from, string $to): int
    {
        $types = $this->accounts($book)->whereIn('type', ['income', 'expense'])->pluck('id')->all();

        return -collect($this->nets($book, $landlordId, $from, $to))->only($types)->sum();
    }

    /** @return list<int> the Gala ledger accounts that are bank accounts */
    public function cashAccountIds(): array
    {
        $linked = BankAccount::query()->whereNotNull('account_id')->pluck('account_id')->all();
        $default = Account::where('book', Account::GALA)->whereIn('code', [Account::BANK_CLIENT, Account::BANK_OPERATING])->pluck('id')->all();

        return array_values(array_unique(array_map('intval', array_merge($linked, $default))));
    }

    /** @return array<int, int> account id => debits less credits, in fils */
    public function nets(string $book, ?int $landlordId, ?string $from, string $to): array
    {
        return collect($this->sums($book, $landlordId, $from, $to))->map(fn ($s) => $s[0] - $s[1])->all();
    }

    /** @return array<int, array{0: int, 1: int}> account id => [debits, credits], in fils */
    public function sums(string $book, ?int $landlordId, ?string $from, string $to): array
    {
        return $this->lines($book, $landlordId, $from, $to)
            ->groupBy('journal_lines.account_id')
            ->selectRaw('journal_lines.account_id, COALESCE(SUM(journal_lines.debit), 0) AS d, COALESCE(SUM(journal_lines.credit), 0) AS c')
            ->get()->mapWithKeys(fn ($r) => [(int) $r->account_id => [Money::fils($r->d), Money::fils($r->c)]])->all();
    }

    /** @return array<int, int> contra account id => cash in (positive) or out (negative), in fils */
    private function contraFlows(array $cashIds, string $from, string $to): array
    {
        return $this->lines(Account::GALA, null, $from, $to)
            ->whereNotIn('journal_lines.account_id', $cashIds)
            ->whereExists(fn ($q) => $q->select(DB::raw(1))->from('journal_lines as cash')
                ->whereColumn('cash.journal_entry_id', 'journal_entries.id')->whereIn('cash.account_id', $cashIds))
            ->groupBy('journal_lines.account_id')
            ->selectRaw('journal_lines.account_id, COALESCE(SUM(journal_lines.credit), 0) - COALESCE(SUM(journal_lines.debit), 0) AS flow')
            ->get()->mapWithKeys(fn ($r) => [(int) $r->account_id => Money::fils($r->flow)])->filter()->all();
    }

    private function lines(string $book, ?int $landlordId, ?string $from, string $to)
    {
        return DB::table('journal_lines')
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
            ->where('journal_entries.kind', JournalEntry::POSTED)
            ->where('journal_entries.book', $book)
            ->when($book === Account::LANDLORD, fn ($q) => $q->where('journal_entries.landlord_id', $landlordId))
            ->when($from, fn ($q) => $q->whereDate('journal_entries.entry_date', '>=', $from))
            ->whereDate('journal_entries.entry_date', '<=', $to);
    }

    /** @return Collection<int, Account> */
    private function accounts(string $book): Collection
    {
        return Account::where('book', $book)->orderBy('code')->get();
    }

    private function previous(CarbonImmutable $start, CarbonImmutable $end): array
    {
        // Whole months shift by the same number of months; any other range shifts by its length in days.
        if ($start->day === 1 && $end->isSameDay($end->endOfMonth())) {
            $months = ($end->year - $start->year) * 12 + $end->month - $start->month + 1;

            return [$start->subMonthsNoOverflow($months), $start->subDay()->startOfDay()];
        }
        $days = (int) $start->diffInDays($end) + 1;

        return [$start->subDays($days), $start->subDay()];
    }

    private function sameDayLastYear(CarbonImmutable $date): CarbonImmutable
    {
        return $date->isSameDay($date->endOfMonth()) ? $date->subYearNoOverflow()->endOfMonth()->startOfDay() : $date->subYearNoOverflow();
    }

    private function label(CarbonImmutable $start, CarbonImmutable $end): string
    {
        return $start->format('j M Y').' – '.$end->format('j M Y');
    }

    public function bookName(?Landlord $landlord): string
    {
        return $landlord ? $landlord->code.' · '.$landlord->legal_name : 'Gala Guests Vacation Homes';
    }
}
