<?php

namespace App\Http\Controllers;

use App\Enums\AttachmentType;
use App\Enums\VatTreatment;
use App\Models\Account;
use App\Models\CompanyExpense;
use App\Models\RecurringExpenseRule;
use App\Models\Supplier;
use App\Services\Expenses\ExpenseService;
use App\Services\MasterData\AttachmentService;
use App\Support\Dubai;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class ExpenseController extends Controller
{
    private const FIELDS = ['supplier_id', 'supplier_invoice_no', 'invoice_date', 'currency', 'fx_rate', 'cost_centre', 'notes', 'lines'];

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

    public function show(CompanyExpense $expense): View
    {
        return view('expenses.show', ['expense' => $expense->load(['supplier', 'lines.account', 'attachments.uploader', 'journalEntry', 'paymentEntry', 'postedBy'])]);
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

    public function destroy(CompanyExpense $expense): RedirectResponse
    {
        abort_unless($expense->status === CompanyExpense::DRAFT, 404);
        $expense->delete();

        return redirect()->route('expenses.index')->with('status', "Draft {$expense->ref} discarded.");
    }

    // ---- Recurring bills ---------------------------------------------------------------------

    public function recurring(): View
    {
        return view('expenses.recurring', ['rules' => RecurringExpenseRule::with(['supplier', 'account'])->orderBy('next_due')->get()] + $this->options());
    }

    public function storeRecurring(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'supplier_id' => ['required', Rule::exists('suppliers', 'id')],
            'description' => ['required', 'string', 'max:255'],
            'account' => ['required', Rule::exists('accounts', 'code')->where('book', Account::GALA)->where('type', 'expense')],
            'cost_centre' => ['nullable', Rule::in(CompanyExpense::COST_CENTRES)],
            'net' => ['required', 'regex:/^\d{1,11}(\.\d{1,2})?$/'],
            'vat_treatment' => ['required', Rule::enum(VatTreatment::class)],
            'frequency' => ['required', Rule::in(array_keys(RecurringExpenseRule::FREQUENCIES))],
            'next_due' => ['required', 'date_format:Y-m-d'],
        ]);

        RecurringExpenseRule::create(['account_id' => Account::of(Account::GALA, $data['account'])->id, 'created_by' => $request->user()->id] + collect($data)->except('account')->all());

        return back()->with('status', 'Recurring bill added. A draft is created each time it falls due.');
    }

    public function toggleRecurring(RecurringExpenseRule $rule): RedirectResponse
    {
        $rule->update(['active' => ! $rule->active]);

        return back()->with('status', $rule->active ? 'Recurring bill switched on.' : 'Recurring bill switched off.');
    }

    private function options(): array
    {
        return [
            'suppliers' => Supplier::where('active', true)->orderBy('name')->get(),
            'accounts' => Account::where('book', Account::GALA)->where('type', 'expense')->where('code', '>=', '6000')->where('code', '<', '6900')->orderBy('code')->get(),
            'treatments' => VatTreatment::cases(),
            'costCentres' => CompanyExpense::COST_CENTRES,
            'today' => Dubai::today()->toDateString(),
        ];
    }
}
