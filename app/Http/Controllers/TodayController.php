<?php

namespace App\Http\Controllers;

use App\Models\BankAccount;
use App\Models\BankCycle;
use App\Models\BankLine;
use App\Models\CompanyExpense;
use App\Models\Discrepancy;
use App\Models\Landlord;
use App\Models\OwnerExpense;
use App\Models\PropertyStatement;
use App\Models\Statement;
use App\Services\AccountantQuestions;
use App\Services\Bank\BankReports;
use App\Services\Expenses\RecurringExpenses;
use App\Services\Statements\StatementService;
use App\Services\Vat\VatMonitor;
use App\Support\Dubai;
use App\Support\Money;
use Illuminate\Support\Str;
use Illuminate\View\View;

/**
 * "What to do now": only the work that is actually due today, in the order it is best done, each with a live count
 * and one link to the exact place. Work that is not due yet goes under "Coming up" with its date (a bank statement
 * is uploaded once per cycle, about every 10 days, never daily), and steps that are clear fold away.
 * It only reads; nothing is posted from here.
 */
class TodayController extends Controller
{
    public function __invoke(BankReports $bank, VatMonitor $vat, RecurringExpenses $recurring, StatementService $statements, AccountantQuestions $questions): View
    {
        $today = Dubai::today();
        $month = $today->format('Y-m');
        $last = $today->subMonthNoOverflow()->format('Y-m');
        $lastLabel = $today->subMonthNoOverflow()->format('F Y');
        $k = $bank->kpis();
        $suspense = Money::fils($k['suspense']);
        $schedule = $recurring->month($month);
        $unassigned = OwnerExpense::whereBetween('expense_date', [$last.'-01', $today->subMonthNoOverflow()->endOfMonth()->toDateString()])
            ->whereNull('property_id')
            ->where(fn ($q) => $q->whereNull('hostaway_listing_id')->orWhereDoesntHave('listing', fn ($l) => $l->whereNotNull('property_id')))
            ->where('excluded', false)->where('hidden_in_hostaway', false)
            ->count();
        $propertyDrafts = PropertyStatement::where('period', $last)->where('status', PropertyStatement::DRAFT)->count();
        $ownerDrafts = Statement::where('period', $last)->where('status', Statement::DRAFT)->count();
        $toPay = Landlord::orderBy('code')->get()->filter(fn (Landlord $l) => (float) $statements->position($l)['payable'] > 0)->count();
        $vatDue = count($vat->reminders());

        $sections = [
            'Bank cycle' => [
                ['Upload bank statements', $k['cycles_due'], ($k['cycles_overdue'] ? $k['cycles_overdue'].' overdue' : Str::plural('statement', $k['cycles_due']).' due').$this->dueCycles(), 'Once per cycle (1st–10th, 11th–20th, 21st–month end), after the cycle ends. Nothing can be matched until it is in.', route('bank.upload'), 'bank-upload'],
            ],
            'Every day' => [
                ['Confirm suggested matches', $k['to_review'], 'matched automatically, waiting for your OK', 'Each confirm posts the journal for that bank line.', route('bank.review', ['queue' => 'review']), 'bank-review'],
                ['Explain unmatched bank lines', $k['unmatched'], $k['unexpected'].' with nothing expected', 'Say what each line is: a payout, a bill, a transfer, or suspense for now.', route('bank.review', ['queue' => 'unmatched']), 'bank-review'],
                ['Clear suspense', $suspense === 0 ? 0 : 1, Money::format($k['suspense']).' parked', 'A cycle cannot lock while anything is in suspense.', route('bank.review'), 'bank-review'],
                ['Resolve Hostaway discrepancies', Discrepancy::active()->count(), 'differences between Hostaway and the books', 'Each one would make a statement or invoice wrong.', route('discrepancies.index'), 'reconciliation'],
                ['Post expense drafts', CompanyExpense::where('status', CompanyExpense::DRAFT)->count(), 'drafts not in the ledger yet', 'A draft does not count in the books or the VAT return until it is posted.', route('expenses.index', ['status' => 'draft']), 'expenses'],
            ],
            'Every week' => [
                ['Chase missing money', $k['missing_count'], Money::format($k['missing_amount']).' overdue', 'Payouts and guest payments that should have reached the bank and have not.', route('bank.missing'), 'bank-missing'],
            ],
            'Month end' => [
                ['Book this month\'s recurring bills', $schedule['totals']['open'], 'bills still open in '.$today->format('F'), '"Book all from bank" books every bill already paid in one go.', route('expenses.recurring'), 'recurring'],
                ['Give owner expenses a property', $unassigned, 'lines in '.$lastLabel.' with no property', 'A line with no property is on no statement.', route('owner-expenses.index', ['month' => $last, 'show' => 'unassigned']), 'owner-expenses'],
                ['Finalise property statements', $propertyDrafts, 'drafts for '.$lastLabel, 'Check each ties to Hostaway, then finalise.', route('property-statements.index', ['period' => $last]), 'statements'],
                ['Finalise owner statements', $ownerDrafts, 'drafts for '.$lastLabel, 'Finalising freezes the figures and makes the PDF for the owner.', route('statements.index', ['period' => $last]), 'statements'],
            ],
            'Payout day' => [
                ['Pay landlords', $toPay, Str::plural('landlord', $toPay).' with money payable now', 'Pay in the bank, then record it, or explain the bank line as a payout.', route('payouts.index'), 'payouts'],
            ],
            'Quarter end' => [
                ['File VAT returns', $vatDue, Str::plural('return', $vatDue).' due soon or overdue', 'Due by the 28th day after the quarter ends.', route('vat.index'), 'vat'],
            ],
        ];

        $open = $questions->openCount();
        if ($open > 0) {
            $sections['Every day'][] = ['Answer the accountant\'s questions', $open, 'open', 'Some figures wait on these answers.', route('accountant-questions.index'), null];
        }

        return view('today', ['sections' => $sections, 'upcoming' => $this->upcoming($vat), 'coverage' => $this->coverage()]);
    }

    /** " (Mashreq 8981 11–20 Dec)": which cycles are waiting, so the button says exactly what to upload. */
    private function dueCycles(): string
    {
        $due = app(\App\Services\Bank\BankCycles::class)->due();
        if ($due->isEmpty()) {
            return '';
        }

        return ' · '.$due->take(3)->map(fn (BankCycle $c) => $c->account->name.' '.$c->from_date->format('j').'–'.$c->to_date->format('j M'))->implode(', ')
            .($due->count() > 3 ? ' and '.($due->count() - 3).' more' : '');
    }

    /**
     * What falls due next, with its date, so nothing has to be checked every day "just in case".
     *
     * @return list<array{date: \Carbon\CarbonImmutable, label: string, note: string, url: string}>
     */
    private function upcoming(VatMonitor $vat): array
    {
        $today = Dubai::today();
        $rows = [];

        $next = BankCycle::with('account')->whereNull('uploaded_at')->where('status', '!=', BankCycle::LOCKED)
            ->whereDate('to_date', '>=', $today->toDateString())
            ->whereHas('account', fn ($q) => $q->where('active', true)->whereNotIn('type', [BankAccount::CASH, BankAccount::CRYPTO]))
            ->orderBy('to_date')->get()->unique('bank_account_id');
        foreach ($next as $cycle) {
            $rows[] = [
                'date' => \Carbon\CarbonImmutable::parse($cycle->to_date->toDateString())->addDay(),
                'label' => 'Upload '.$cycle->account->name.' statement',
                'note' => 'For '.$cycle->from_date->format('j').'–'.$cycle->to_date->format('j M').'. Download it from online banking once the cycle has ended.',
                'url' => route('bank.upload'),
            ];
        }

        $fifteenth = $today->day < 15 ? $today->setDay(15) : $today->addMonthNoOverflow()->setDay(15);
        $rows[] = ['date' => $fifteenth, 'label' => 'Pay owners and referral agents', 'note' => 'Payout cycle runs 15th to 14th.', 'url' => route('payouts.index')];

        $firstOfNext = $today->startOfMonth()->addMonthNoOverflow();
        $rows[] = ['date' => $firstOfNext, 'label' => 'Month end for '.$today->format('F'), 'note' => 'Book recurring bills, finalise property and owner statements.', 'url' => route('property-statements.index')];

        $vatNext = collect($vat->deadlines())->first(fn ($d) => $d['days_left'] > 0 && ! $d['remind']);
        if ($vatNext) {
            $rows[] = ['date' => \Carbon\CarbonImmutable::parse($vatNext['due']), 'label' => 'VAT return '.$vatNext['label'].' ('.$vatNext['entity_name'].')', 'note' => 'Return and payment due.', 'url' => route('vat.index')];
        }

        usort($rows, fn ($a, $b) => $a['date'] <=> $b['date']);

        return $rows;
    }

    /**
     * How far each bank account's lines go, so it is obvious whether a statement is already in.
     *
     * @return list<array{account: string, through: ?string}>
     */
    private function coverage(): array
    {
        return BankAccount::where('active', true)->whereNotIn('type', [BankAccount::CASH, BankAccount::CRYPTO])->orderBy('name')->get()
            ->map(fn (BankAccount $a) => [
                'account' => $a->name,
                'through' => ($d = BankLine::where('bank_account_id', $a->id)->max('booked_on')) ? \Carbon\CarbonImmutable::parse($d)->format('j M Y') : null,
            ])->all();
    }
}
