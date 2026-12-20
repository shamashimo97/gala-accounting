<?php

namespace App\Http\Controllers;

use App\Enums\AttachmentType;
use App\Enums\VatTreatment;
use App\Models\Account;
use App\Models\BankAccount;
use App\Models\BankLine;
use App\Models\CompanyExpense;
use App\Models\RecurringExpenseRule;
use App\Models\Supplier;
use App\Services\Expenses\ExpenseRegister;
use App\Services\Expenses\ExpenseService;
use App\Services\Expenses\RecurringExpenses;
use App\Services\MasterData\AttachmentService;
use App\Services\Vat\InputVatClaims;
use App\Support\Dubai;
use App\Support\Money;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

class ExpenseController extends Controller
{
    private const FIELDS = ['supplier_id', 'supplier_invoice_no', 'invoice_date', 'received_on', 'currency', 'fx_rate', 'cost_centre', 'source_url', 'ct_treatment', 'notes', 'lines'];

    public function index(Request $request): View
    {
        $filters = $request->only(['status', 'supplier_id', 'month', 'paid']);

        $expenses = CompanyExpense::with('supplier')->withCount(['attachments' => fn ($q) => $q->current()])
            ->when($filters['status'] ?? null, fn ($q, $status) => $q->where('status', $status))
            ->when($filters['supplier_id'] ?? null, fn ($q, $id) => $q->where('supplier_id', $id))
            ->when(($filters['paid'] ?? '') === 'no', fn ($q) => $q->where('status', CompanyExpense::POSTED)->whereNull('paid_on'))
            ->when(preg_match('/^\d{4}-\d{2}$/', $filters['month'] ?? ''), fn ($q) => $q->whereBetween('invoice_date', [$filters['month'].'-01', date('Y-m-t', strtotime($filters['month'].'-01')).' 23:59:59']))
            ->orderByDesc('id');

        return view('expenses.index', [
            'expenses' => $expenses->paginate(50)->withQueryString(),
            'filters' => $filters,
            'suppliers' => Supplier::orderBy('name')->get(['id', 'name']),
            'drafts' => CompanyExpense::where('status', CompanyExpense::DRAFT)->count(),
            'unpaid' => CompanyExpense::where('status', CompanyExpense::POSTED)->whereNull('paid_on')->sum('gross'),
        ]);
    }

    public function create(): View
    {
        return view('expenses.form', ['expense' => new CompanyExpense(['currency' => 'AED', 'fx_rate' => 1])] + $this->options());
    }

    public function store(Request $request, ExpenseService $expenses): RedirectResponse
    {
        $expense = $expenses->saveDraft($request->only(self::FIELDS), null, $request->file('file'));

        return redirect()->route('expenses.show', $expense)->with('status', "{$expense->ref} saved as a draft. Check it, then post it.");
    }

    public function show(CompanyExpense $expense, InputVatClaims $claims): View
    {
        $expense->load(['supplier', 'lines.account', 'attachments.uploader', 'journalEntry', 'paymentEntry', 'postedBy', 'vatClaimReturn']);

        return view('expenses.show', [
            'expense' => $expense,
            'claim' => $expense->register_no ? [
                'status' => $claims->status($expense), 'recoverable' => $claims->recoverable($expense), 'eligible_from' => $claims->eligibleFrom($expense),
                'options' => $expense->status === CompanyExpense::POSTED && ! $claims->isFiled($expense) ? $claims->options($expense) : [],
                'locked' => $claims->isFiled($expense), 'unpaid_too_long' => $claims->unpaidTooLong($expense),
                'moves' => \App\Models\JournalEntry::where('source_type', 'input_vat_claim')->where('source_id', $expense->id)->orderBy('id')->get(),
            ] : null,
            'ctTreatments' => ExpenseService::CT_TREATMENTS,
        ]);
    }

    /** The company expense register: register number, VAT claim period and status, corporate tax. */
    public function register(Request $request, ExpenseRegister $register): View|Response
    {
        $filters = $request->only(['claim_period', 'claim_status', 'from', 'to', 'year']);
        $rows = $register->rows($filters);

        if ($request->query('format') === 'csv') {
            return response($register->csv($rows), 200, ['Content-Type' => 'text/csv', 'Content-Disposition' => 'attachment; filename="expense-register.csv"']);
        }

        return view('expenses.register', [
            'rows' => $rows, 'filters' => $filters, 'summary' => $register->summary($rows),
            'problems' => $register->numberingProblems(),
            'periods' => CompanyExpense::whereNotNull('vat_claim_period')->distinct()->orderByDesc('vat_claim_period')->pluck('vat_claim_period'),
            'ctTreatments' => ExpenseService::CT_TREATMENTS,
        ]);
    }

    public function changeClaim(Request $request, CompanyExpense $expense, InputVatClaims $claims): RedirectResponse
    {
        $expense = $claims->change($expense, (string) $request->input('target'), $request->input('note'));

        return back()->with('status', 'VAT claim updated: '.$claims->status($expense)['label'].'.');
    }

    public function updateRegisterDetails(Request $request, CompanyExpense $expense): RedirectResponse
    {
        $data = $request->validate([
            'ct_treatment' => ['required', 'in:'.implode(',', array_keys(ExpenseService::CT_TREATMENTS))],
            'source_url' => ['nullable', 'url', 'max:500'],
        ]);
        $expense->update($data);

        return back()->with('status', 'Register details saved.');
    }

    public function edit(CompanyExpense $expense): View
    {
        abort_unless($expense->status === CompanyExpense::DRAFT, 404);

        return view('expenses.form', ['expense' => $expense->load('lines.account')] + $this->options());
    }

    public function update(Request $request, CompanyExpense $expense, ExpenseService $expenses): RedirectResponse
    {
        $expenses->saveDraft($request->only(self::FIELDS), $expense, $request->file('file'));

        return redirect()->route('expenses.show', $expense)->with('status', 'Draft updated.');
    }

    public function attach(Request $request, CompanyExpense $expense, AttachmentService $attachments): RedirectResponse
    {
        $request->validate(['file' => ['required', 'file']], ['file.required' => 'Choose the supplier\'s invoice to attach.']);
        $attachments->store($request->file('file'), $expense, AttachmentType::SupplierInvoice);

        return back()->with('status', 'Invoice attached.');
    }

    public function post(CompanyExpense $expense, ExpenseService $expenses): RedirectResponse
    {
        $expense = $expenses->post($expense);

        return back()->with('status', "{$expense->ref} posted on ".$expense->posted_on->format('d M Y').'.');
    }

    public function pay(Request $request, CompanyExpense $expense, ExpenseService $expenses): RedirectResponse
    {
        $expenses->pay($expense, (string) $request->input('date'), $request->input('reference'));

        return back()->with('status', "{$expense->ref} marked as paid.");
    }

    public function reverse(Request $request, CompanyExpense $expense, ExpenseService $expenses): RedirectResponse
    {
        $expenses->reverse($expense, $request->input('reason'));

        return back()->with('status', "{$expense->ref} reversed. The original entries are unchanged; reversing entries were posted today.");
    }

    public function destroy(CompanyExpense $expense, ExpenseService $expenses): RedirectResponse
    {
        abort_unless($expense->status === CompanyExpense::DRAFT, 404);
        $expenses->discardDraft($expense);

        return redirect()->route('expenses.index')->with('status', "Draft {$expense->ref} discarded.");
    }

    // ---- Recurring bills ---------------------------------------------------------------------

    public function recurring(Request $request, RecurringExpenses $recurring): View
    {
        $month = (string) $request->query('month', Dubai::today()->format('Y-m'));

        return view('expenses.recurring', [
            'rules' => RecurringExpenseRule::with(['supplier', 'account'])->orderBy('active', 'desc')->orderBy('due_day')->orderBy('next_due')->get(),
            'schedule' => $recurring->month($month),
            'detected' => $request->user()->can('manage-expenses') ? $recurring->detect() : [],
            'bankAccounts' => BankAccount::where('active', true)->orderBy('id')->get(),
        ] + $this->options());
    }

    /** "Mark paid": book the month's bill if needed and record its payment. */
    public function markRecurringPaid(Request $request, RecurringExpenseRule $rule, RecurringExpenses $recurring): RedirectResponse
    {
        $expense = $recurring->markPaid($rule, (string) $request->input('month'), $request->only(['amount', 'paid_on', 'reference', 'bank_account_id']), $request->file('invoice'), $request->user());

        return back()->with('status', "{$expense->ref}: {$rule->supplier->name} ".Money::format($expense->gross).' marked paid on '.$expense->paid_on->format('d M Y').'.');
    }

    /** Book the month's bill at the bank amount and match the bank line to it. */
    public function bookRecurringFromBank(Request $request, RecurringExpenseRule $rule, BankLine $line, RecurringExpenses $recurring): RedirectResponse
    {
        $expense = $recurring->bookFromBank($rule, $line, $request->user());

        return back()->with('status', "{$expense->ref} booked from the bank line of ".$line->booked_on->format('d M Y').' and matched.');
    }

    /** Book and match every bank line that a rule recognises and that is not booked yet. */
    public function bookAllRecurringFromBank(Request $request, RecurringExpenses $recurring): RedirectResponse
    {
        $done = collect($recurring->bookAllFromBank($request->user(), $request->input('from')));
        $failed = $done->whereNotNull('error');

        return back()->with('status', $done->whereNull('error')->count().' recurring bill(s) booked from the bank and matched.'
            .($failed->isNotEmpty() ? ' Not done: '.$failed->map(fn ($d) => "{$d['rule']} {$d['month']} ({$d['error']})")->implode('; ') : ''));
    }

    /** A payee found on the bank statement becomes a monthly rule. */
    public function storeDetectedRecurring(Request $request, RecurringExpenses $recurring): RedirectResponse
    {
        $rule = $recurring->createRule($request->only(['name', 'pattern', 'amount', 'day', 'account', 'vat_treatment', 'country', 'first_month']), $request->user());

        return back()->with('status', "Recurring bill added: {$rule->supplier->name}, due on the {$rule->due_day}th, found on the bank by \"{$rule->bank_pattern}\".");
    }

    public function updateRecurringMatching(Request $request, RecurringExpenseRule $rule): RedirectResponse
    {
        $data = $request->validate(['due_day' => ['nullable', 'integer', 'between:1,28'], 'bank_pattern' => ['nullable', 'string', 'min:5', 'max:100']],
            ['bank_pattern.min' => 'Use at least five letters, so the bank words are specific to this payee.']);
        $rule->update(['due_day' => $data['due_day'] ?? null, 'bank_pattern' => filled($data['bank_pattern'] ?? null) ? mb_strtoupper(trim($data['bank_pattern'])) : null]);

        return back()->with('status', 'Recurring bill updated.');
    }

    public function storeRecurring(Request $request, ExpenseService $expenses): RedirectResponse
    {
        $expenses->saveRecurringRule($request->only(['supplier_id', 'description', 'account', 'cost_centre', 'net', 'vat_treatment', 'frequency', 'next_due', 'due_day', 'bank_pattern']), $request->user());

        return back()->with('status', 'Recurring bill added. A draft is created each time it falls due.');
    }

    public function toggleRecurring(RecurringExpenseRule $rule, ExpenseService $expenses): RedirectResponse
    {
        $expenses->toggleRecurringRule($rule);

        return back()->with('status', $rule->active ? 'Recurring bill switched on.' : 'Recurring bill switched off.');
    }

    private function options(): array
    {
        return [
            'suppliers' => Supplier::where('active', true)->orderBy('name')->get(),
            'accounts' => Account::where('book', Account::GALA)->where('type', 'expense')->where('code', '>=', '6000')->where('code', '<', '6900')->orderBy('code')->get(),
            'treatments' => VatTreatment::cases(),
            'costCentres' => CompanyExpense::COST_CENTRES,
            'ctTreatments' => ExpenseService::CT_TREATMENTS,
            'today' => Dubai::today()->toDateString(),
        ];
    }
}
