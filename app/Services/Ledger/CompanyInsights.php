<?php

namespace App\Services\Ledger;

use App\Models\Account;
use App\Models\BankAccount;
use App\Models\JournalEntry;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** The owner's view of how Gala Guests is doing: profit, cash, trends, and which owners and units earn the fees. */
class CompanyInsights
{
    public function __construct(private FinancialStatements $fs) {}

    /** @return array<string, mixed> */
    public function build(array $period): array
    {
        $pl = $this->fs->profitAndLoss(Account::GALA, null, $period);
        $t = $pl['totals'];
        $expenses = collect($pl['sections'])->whereIn('key', ['direct', 'operating', 'other'])->flatMap(fn ($s) => $s['rows'])->sortByDesc('amount')->values();
        $expenseTotal = $expenses->sum('amount');

        $nets = $this->fs->nets(Account::GALA, null, null, $period['to']);
        $bal = fn (string $code) => $nets[Account::of(Account::GALA, $code)->id] ?? 0;
        $banks = BankAccount::query()->whereNotNull('account_id')->get();
        $clientBankIds = $banks->filter->holdsClientMoney()->pluck('account_id')->all();
        $cashIds = $this->fs->cashAccountIds();
        $income = function (string $code) use ($pl, $period) {
            $row = collect($pl['sections'])->firstWhere('key', 'revenue')['rows']->firstWhere('code', $code);

            return [$row['amount'] ?? 0, $period['compare'] ? ($row['compare'] ?? 0) : null];
        };

        return [
            'period' => $period,
            'kpis' => [
                'revenue' => $t['revenue'], 'net_profit' => $t['net_profit'], 'gross_profit' => $t['gross_profit'],
                'management_fees' => $income('4000'), 'cleaning_recovery' => $income('4100'),
                'expenses' => [$t['direct'][0] + $t['operating'][0] + $t['other'][0], $t['direct'][1] === null ? null : $t['direct'][1] + $t['operating'][1] + $t['other'][1]],
                'margin' => $t['revenue'][0] ? round($t['net_profit'][0] / $t['revenue'][0] * 100, 1) : null,
            ],
            'position' => [
                'own_cash' => collect($nets)->only(array_diff($cashIds, $clientBankIds))->sum(),
                'client_bank' => collect($nets)->only($clientBankIds)->sum(),
                'client_liability' => -$bal(Account::CLIENT_MONEY),
                'ota_receivable' => $bal('1100'),
                'suppliers_payable' => -$bal('2400'),
                'govt_fees_payable' => -$bal('2100'),
                'vat_payable' => -($bal('2200') + $bal('2210') + $bal('2300') + $bal('1300') + $bal('1310') + $bal('1320')),
                'suspense' => $bal('1900'),
            ],
            'expenses' => $expenses->map(fn ($r) => $r + ['share' => $expenseTotal ? round($r['amount'] / $expenseTotal * 100, 1) : 0])->all(),
            'expense_total' => $expenseTotal,
            'trend' => $this->trend(CarbonImmutable::parse($period['to'])),
            'landlords' => $this->landlords($period['from'], $period['to']),
            'properties' => $this->properties($period['from'], $period['to']),
        ];
    }

    /** Twelve months to the period's end: revenue, expenses and profit per month. */
    private function trend(CarbonImmutable $end): array
    {
        $months = [];
        for ($i = 11; $i >= 0; $i--) {
            $start = $end->startOfMonth()->subMonthsNoOverflow($i);
            $stop = $i === 0 ? $end : $start->endOfMonth();
            $sums = $this->fs->sums(Account::GALA, null, $start->toDateString(), $stop->toDateString());
            $types = Account::where('book', Account::GALA)->whereIn('type', ['income', 'expense'])->pluck('type', 'id');
            [$rev, $exp] = [0, 0];
            foreach ($sums as $id => [$d, $c]) {
                if (($types[$id] ?? null) === 'income') {
                    $rev += $c - $d;
                } elseif (($types[$id] ?? null) === 'expense') {
                    $exp += $d - $c;
                }
            }
            $months[] = ['month' => $start->format('M Y'), 'revenue' => $rev, 'expenses' => $exp, 'profit' => $rev - $exp];
        }

        return $months;
    }

    /** Per owner, from each landlord's own book: rental revenue, channel costs, Gala's fee and what the owner nets. */
    private function landlords(string $from, string $to): array
    {
        $rows = DB::table('journal_lines')
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
            ->join('accounts', 'accounts.id', '=', 'journal_lines.account_id')
            ->join('landlords', 'landlords.id', '=', 'journal_entries.landlord_id')
            ->where('journal_entries.kind', JournalEntry::POSTED)->where('journal_entries.book', Account::LANDLORD)
            ->whereDate('journal_entries.entry_date', '>=', $from)->whereDate('journal_entries.entry_date', '<=', $to)
            ->whereIn('accounts.type', ['income', 'expense'])
            ->groupBy('landlords.id', 'landlords.code', 'landlords.legal_name', 'accounts.code', 'accounts.type')
            ->selectRaw('landlords.id, landlords.code, landlords.legal_name, accounts.code AS account, accounts.type, SUM(journal_lines.debit) AS d, SUM(journal_lines.credit) AS c')
            ->get();

        return $rows->groupBy('id')->map(function ($lines) {
            $first = $lines->first();
            $revenue = $lines->where('type', 'income')->sum(fn ($l) => Money::fils($l->c) - Money::fils($l->d));
            $fee = $lines->whereIn('account', ['5600', '5610'])->sum(fn ($l) => Money::fils($l->d) - Money::fils($l->c));
            $costs = $lines->where('type', 'expense')->sum(fn ($l) => Money::fils($l->d) - Money::fils($l->c));

            return ['id' => $first->id, 'code' => $first->code, 'name' => $first->legal_name, 'revenue' => $revenue, 'fee' => $fee,
                'channel_costs' => $costs - $fee, 'net_to_owner' => $revenue - $costs, 'fee_share' => $revenue ? round($fee / $revenue * 100, 1) : null];
        })->sortByDesc('fee')->values()->all();
    }

    /** Per unit: bookings, the owner's rental revenue and Gala's management fee and cleaning income. */
    private function properties(string $from, string $to): array
    {
        $base = fn (string $book) => DB::table('journal_lines')
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
            ->join('accounts', 'accounts.id', '=', 'journal_lines.account_id')
            ->join('reservations', 'reservations.id', '=', 'journal_entries.reservation_id')
            ->join('hostaway_listings', 'hostaway_listings.hostaway_listing_id', '=', 'reservations.hostaway_listing_id')
            ->join('properties', 'properties.id', '=', 'hostaway_listings.property_id')
            ->where('journal_entries.kind', JournalEntry::POSTED)->where('journal_entries.book', $book)
            ->whereDate('journal_entries.entry_date', '>=', $from)->whereDate('journal_entries.entry_date', '<=', $to)
            ->where('accounts.type', 'income')
            ->groupBy('properties.id', 'properties.official_name', 'accounts.code')
            ->selectRaw('properties.id, properties.official_name AS name, accounts.code AS account, SUM(journal_lines.credit) - SUM(journal_lines.debit) AS amount, COUNT(DISTINCT journal_entries.reservation_id) AS bookings');

        $gala = $base(Account::GALA)->get();
        $owner = $base(Account::LANDLORD)->get();

        return $gala->merge($owner)->groupBy('id')->map(function ($rows) {
            $sum = fn (array $codes) => $rows->whereIn('account', $codes)->sum(fn ($r) => Money::fils($r->amount));
            $fee = $sum(['4000']);
            $revenue = $sum(['4500', '4510', '4520']);

            return ['id' => $rows->first()->id, 'name' => $rows->first()->name,
                'bookings' => (int) $rows->whereIn('account', ['4500'])->max('bookings'),
                'revenue' => $revenue, 'fee' => $fee, 'cleaning' => $sum(['4100']),
                'gala_income' => $fee + $sum(['4100']), 'fee_share' => $revenue ? round($fee / $revenue * 100, 1) : null];
        })->sortByDesc('gala_income')->values()->all();
    }
}
