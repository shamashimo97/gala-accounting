<?php

namespace App\Mcp\Tools;

use App\Enums\VatTreatment;
use App\Mcp\Call;
use App\Mcp\Result;
use App\Mcp\S;
use App\Mcp\Tool;
use App\Mcp\ToolError;
use App\Mcp\Uploads;
use App\Models\CompanyExpense;
use App\Models\RecurringExpenseRule;
use App\Models\Supplier;
use App\Services\Expenses\ExpenseRegister;
use App\Services\Expenses\ExpenseService;
use App\Services\Expenses\SupplierService;
use App\Services\Vat\InputVatClaims;
use Illuminate\Validation\ValidationException;

/** Follow-up 5 §3: Gala Guests' own company expenses. There are no landlord or property expenses. */
final class ExpenseTools
{
    public static function lineSchema(): array
    {
        return S::object([
            'description!' => S::string('', 255),
            'account!' => S::string('Expense account code in Gala\'s chart, 6000–6899 (e.g. "6100")', 10),
            'vat_treatment!' => S::enum(array_map(fn ($c) => $c->value, VatTreatment::cases())),
            'net!' => S::money('Net amount in the invoice currency'),
            'vat' => S::money('VAT in the invoice currency, as printed'),
        ]);
    }

    public static function headerArgs(): array
    {
        return [
            'supplier_id' => S::int('Supplier (see list_suppliers / upsert_supplier)'),
            'supplier_invoice_no' => S::string('', 100),
            'invoice_date' => S::date('Supplier invoice date'),
            'received_on' => S::date('Day the tax invoice was received, if later: opens the input VAT claim window'),
            'source_url' => S::string('Link to the bill in Google Drive', 500),
            'ct_treatment' => S::enum(array_keys(ExpenseService::CT_TREATMENTS), 'Corporate tax deductibility'),
            'currency' => S::string('ISO code, default AED', 3),
            'fx_rate' => S::string('AED per unit on the invoice date, required for non-AED', 12),
            'cost_centre' => S::enum(CompanyExpense::COST_CENTRES),
            'notes' => S::string('', 2000),
            'lines' => S::list(self::lineSchema(), 'At least one line'),
        ];
    }

    public static function fromUploadArgs(): array
    {
        return [
            'upload_id!' => S::string('The supplier invoice or receipt upload'),
            'supplier_id' => S::int('Use this supplier; otherwise it is found by TRN, or created from supplier_name and supplier_trn'),
            'supplier_name' => S::string('', 255), 'supplier_trn' => S::string('', 15), 'supplier_country' => S::string('ISO code', 2),
            'supplier_emirate' => S::enum(Supplier::EMIRATES, 'Needed to create a UAE supplier'),
            'supplier_invoice_no' => S::string('', 100), 'invoice_date' => S::date(),
            'received_on' => S::date('Day the invoice was received, if later'), 'source_url' => S::string('Link to the bill in Google Drive', 500),
            'ct_treatment' => S::enum(array_keys(ExpenseService::CT_TREATMENTS)),
            'currency' => S::string('', 3), 'fx_rate' => S::string('', 12), 'cost_centre' => S::enum(CompanyExpense::COST_CENTRES), 'notes' => S::string('', 2000),
            'lines!' => S::list(self::lineSchema(), 'The checked lines'),
            'post' => S::bool('Post to the ledger straight away (two-step). Default: save as a draft.'),
        ];
    }

    /** Shared by book_company_expense_from_upload and apply_extraction. */
    public static function bookFromUpload(array $a, Call $call): Result
    {
        $uploads = app(Uploads::class);
        $upload = $uploads->find($a['upload_id']);

        $supplier = isset($a['supplier_id']) ? Supplier::findOrFail($a['supplier_id'])
            : (filled($a['supplier_trn'] ?? null) ? Supplier::where('trn', $a['supplier_trn'])->first() : null);
        if ($supplier === null) {
            if (blank($a['supplier_name'] ?? null)) {
                throw new ToolError('No supplier: give supplier_id, a supplier_trn we know, or supplier_name to create one.');
            }
            $supplier = app(SupplierService::class)->save(array_filter([
                'name' => $a['supplier_name'], 'trn' => $a['supplier_trn'] ?? null, 'country' => $a['supplier_country'] ?? 'AE', 'emirate' => $a['supplier_emirate'] ?? null, 'active' => true,
            ], fn ($v) => $v !== null));
        }

        $input = array_intersect_key($a, array_flip(['supplier_invoice_no', 'invoice_date', 'received_on', 'source_url', 'ct_treatment', 'currency', 'fx_rate', 'cost_centre', 'notes', 'lines'])) + ['supplier_id' => $supplier->id];
        $service = app(ExpenseService::class);
        $expense = $service->saveDraft($input, null, $upload->asUploadedFile());
        $upload->update(['attachment_id' => $expense->attachments()->latest('id')->value('id')]);

        if ($a['post'] ?? false) {
            $expense = $service->post($expense);

            return Result::ok($expense->load('lines'), "{$expense->ref} from {$supplier->name} posted ({$expense->gross} AED).");
        }

        return Result::ok($expense, "{$expense->ref} from {$supplier->name} saved as a draft ({$expense->gross} AED). Post it with post_company_expense.");
    }

    /** @return list<Tool> */
    public static function tools(): array
    {
        $expense = fn (array $a) => CompanyExpense::findOrFail($a['expense_id']);

        return [
            Tool::make('list_company_expenses', 'Gala Guests\' company expenses, newest first.')
                ->covers('ExpenseController@index')
                ->args(['status' => S::enum(['draft', 'posted', 'reversed']), 'supplier_id' => S::int(), 'month' => S::month('Invoice month'), 'unpaid_only' => S::bool(), 'limit' => S::int('Up to 500, default 100')])
                ->handle(function (array $a) {
                    $rows = CompanyExpense::with('supplier:id,name,trn')
                        ->when($a['status'] ?? null, fn ($q, $v) => $q->where('status', $v))
                        ->when($a['supplier_id'] ?? null, fn ($q, $v) => $q->where('supplier_id', $v))
                        ->when($a['unpaid_only'] ?? false, fn ($q) => $q->where('status', CompanyExpense::POSTED)->whereNull('paid_on'))
                        ->when($a['month'] ?? null, fn ($q, $m) => $q->whereBetween('invoice_date', [$m.'-01', date('Y-m-t', strtotime($m.'-01')).' 23:59:59']))
                        ->orderByDesc('id')->limit(min(500, (int) ($a['limit'] ?? 100)))->get();

                    return Result::ok($rows, $rows->count().' expense(s).');
                }),

            Tool::make('get_company_expense', 'One expense with its lines, tax codes, attachments and journal entries.')
                ->covers('ExpenseController@show')
                ->args(['expense_id!' => S::int()])
                ->handle(fn (array $a) => Result::ok($expense($a)->load(['supplier', 'lines.account', 'attachments', 'journalEntry.lines', 'paymentEntry']), 'Expense.')),

            Tool::make('book_company_expense', 'Create or update a draft company expense. The supplier\'s invoice is mandatory before posting: pass upload_id (or attach it later with attach_upload). Set post true to post it at once (two-step).')
                ->scope('write:finance')->can('manage-expenses')->confirm(fn (array $a) => (bool) ($a['post'] ?? false))
                ->covers('ExpenseController@store', 'ExpenseController@update')
                ->args(['expense_id' => S::int('A draft to update; leave out to create'), 'upload_id' => S::string('The supplier\'s invoice'), 'post' => S::bool()] + self::headerArgs())
                ->handle(function (array $a) {
                    $service = app(ExpenseService::class);
                    $existing = isset($a['expense_id']) ? CompanyExpense::findOrFail($a['expense_id']) : null;
                    $file = isset($a['upload_id']) ? app(Uploads::class)->find($a['upload_id'])->asUploadedFile() : null;
                    $input = array_intersect_key($a, self::headerArgs());
                    if ($existing) {
                        $input += $existing->only(['supplier_id', 'supplier_invoice_no', 'currency', 'fx_rate', 'cost_centre', 'notes', 'source_url', 'ct_treatment'])
                            + ['invoice_date' => $existing->invoice_date?->toDateString(), 'received_on' => $existing->received_on?->toDateString(), 'lines' => $existing->lines->map(fn ($l) => [
                                'description' => $l->description, 'account' => $l->account->code, 'vat_treatment' => $l->vat_treatment->value,
                                'net' => (string) ($l->net_fcy ?? $l->net), 'vat' => (string) ($l->vat_fcy ?? $l->vat)])->all()];
                    }
                    $saved = $service->saveDraft($input, $existing, $file);
                    if ($a['post'] ?? false) {
                        $saved = $service->post($saved);

                        return Result::ok($saved, "{$saved->ref} posted ({$saved->gross} AED).");
                    }

                    return Result::ok($saved, "{$saved->ref} saved as a draft ({$saved->gross} AED).");
                }),

            Tool::make('book_company_expense_from_upload', 'One flow from a supplier invoice upload: run extract_document first, check the fields, then call this with the checked values. Draft by default; post true posts it (two-step).')
                ->scope('write:finance')->can('manage-expenses')->confirm(fn (array $a) => (bool) ($a['post'] ?? false))
                ->args(self::fromUploadArgs())
                ->handle(fn (array $a, Call $call) => self::bookFromUpload($a, $call)),

            Tool::make('bulk_book_company_expenses', 'Book several supplier invoices in one confirm. Each item takes the same fields as book_company_expense_from_upload. All or none.')
                ->scope('write:finance')->can('manage-expenses')->confirm()
                ->args(['items!' => S::list(S::object(array_diff_key(self::fromUploadArgs(), ['post' => true])), 'One per invoice'), 'post' => S::bool('Post every one (default: drafts)')])
                ->handle(function (array $a, Call $call) {
                    $done = [];
                    foreach ($a['items'] as $i => $item) {
                        try {
                            $done[] = self::bookFromUpload($item + ['post' => $a['post'] ?? false], $call)->data;
                        } catch (\Throwable $e) {
                            throw new ToolError('Item '.($i + 1).': '.($e instanceof ValidationException ? collect($e->errors())->flatten()->implode(' ') : $e->getMessage()));
                        }
                    }

                    return Result::ok($done, count($done).' expense(s) '.(($a['post'] ?? false) ? 'posted.' : 'saved as drafts.'));
                }),

            Tool::make('post_company_expense', 'Post a draft expense to the ledger: Dr expense, Dr input VAT (recoverable part), Cr payable. Dated on the supplier invoice date, or today if that month is locked.')
                ->scope('write:finance')->can('manage-expenses')->confirm()->covers('ExpenseController@post')
                ->args(['expense_id!' => S::int()])
                ->handle(function (array $a) use ($expense) {
                    $posted = app(ExpenseService::class)->post($expense($a));

                    return Result::ok($posted, "{$posted->ref} posted on ".$posted->posted_on->format('Y-m-d').'.');
                }),

            Tool::make('mark_expense_paid', 'Record that a posted expense was paid from the operating account.')
                ->scope('write:finance')->can('manage-expenses')->confirm()->covers('ExpenseController@pay')
                ->args(['expense_id!' => S::int(), 'date!' => S::date('Payment date'), 'reference!' => S::string('Bank reference', 100)])
                ->handle(fn (array $a) => Result::ok(app(ExpenseService::class)->pay($expense($a), $a['date'], $a['reference']), 'Marked as paid.')),

            Tool::make('reverse_company_expense', 'Reverse a posted expense (and its payment) with entries dated today. The original entries stay.')
                ->scope('write:finance')->can('manage-expenses')->confirm()->covers('ExpenseController@reverse')
                ->args(['expense_id!' => S::int(), 'reason!' => S::string('', 255)])
                ->handle(fn (array $a) => Result::ok(app(ExpenseService::class)->reverse($expense($a), $a['reason']), 'Reversed.')),

            Tool::make('get_expense_register', 'The company expense register: every posted expense under its PUR register number (gapless, in recording order), with the VAT return its input VAT is claimed in, whether that return is filed, and corporate tax treatment. Also the numbering check.')
                ->covers('ExpenseController@register')
                ->args(['claim_period' => S::string('e.g. 2026-Q4', 10), 'claim_status' => S::enum(['scheduled', 'filed', 'disclosure', 'claimed_outside', 'no_vat', 'reversed']), 'from' => S::date('Invoice date from'), 'to' => S::date('Invoice date to'), 'year' => S::int('Corporate tax year')])
                ->handle(function (array $a) {
                    $register = app(ExpenseRegister::class);
                    $rows = $register->rows($a)->map(fn ($r) => array_diff_key($r, ['expense' => true]) + ['expense_id' => $r['expense']->id, 'ref' => $r['expense']->ref])->values();

                    return Result::ok(['rows' => $rows, 'summary' => $register->summary($register->rows($a)), 'numbering_problems' => $register->numberingProblems()], $rows->count().' register line(s).');
                }),

            Tool::make('set_expense_vat_claim', 'Choose the VAT return a posted expense\'s input VAT is claimed in (a period such as 2026-Q4 from its window), or voluntary_disclosure, or claimed_outside (already claimed in a return filed outside this system). Refused once the claim\'s return is filed.')
                ->scope('write:finance')->can('manage-expenses')->confirm()->covers('ExpenseController@changeClaim')
                ->args(['expense_id!' => S::int(), 'target!' => S::string('A period like 2026-Q4, voluntary_disclosure or claimed_outside', 30), 'note' => S::string('Why (needed outside the normal window)', 255)])
                ->handle(function (array $a) use ($expense) {
                    $claims = app(InputVatClaims::class);
                    $e = $claims->change($expense($a), $a['target'], $a['note'] ?? null);

                    return Result::ok($e, 'VAT claim: '.$claims->status($e)['label'].'.');
                }),

            Tool::make('set_expense_register_details', 'Set a posted expense\'s corporate tax treatment and its Google Drive link.')
                ->scope('write:finance')->can('manage-expenses')->covers('ExpenseController@updateRegisterDetails')
                ->args(['expense_id!' => S::int(), 'ct_treatment!' => S::enum(array_keys(ExpenseService::CT_TREATMENTS)), 'source_url' => S::string('', 500)])
                ->handle(function (array $a) use ($expense) {
                    $e = $expense($a);
                    $e->update(['ct_treatment' => $a['ct_treatment'], 'source_url' => $a['source_url'] ?? $e->source_url]);

                    return Result::ok($e, 'Saved.');
                }),

            Tool::make('discard_expense_draft', 'Discard a draft that was never posted.')
                ->scope('write:finance')->can('manage-expenses')->destructive()->covers('ExpenseController@destroy')
                ->args(['expense_id!' => S::int()])
                ->handle(function (array $a) use ($expense) {
                    $draft = $expense($a);
                    app(ExpenseService::class)->discardDraft($draft);

                    return Result::ok(['discarded' => $draft->ref], "Draft {$draft->ref} discarded.");
                }),

            Tool::make('list_recurring_expense_rules', 'Repeating bills and when each is next due.')
                ->covers('ExpenseController@recurring')
                ->handle(fn () => Result::ok(RecurringExpenseRule::with(['supplier:id,name', 'account:id,code,name'])->orderBy('next_due')->get(), 'Recurring bills.')),

            Tool::make('recurring_expense_rule', 'Add a repeating bill (rent, internet, software). A draft is created each time it falls due; the draft still needs the real invoice before posting.')
                ->scope('write:finance')->can('manage-expenses')->covers('ExpenseController@storeRecurring')
                ->args(['supplier_id!' => S::int(), 'description!' => S::string('', 255), 'account!' => S::string('Expense account code', 10), 'cost_centre' => S::enum(CompanyExpense::COST_CENTRES),
                    'net!' => S::money(), 'vat_treatment!' => S::enum(array_map(fn ($c) => $c->value, VatTreatment::cases())),
                    'frequency!' => S::enum(array_keys(RecurringExpenseRule::FREQUENCIES)), 'next_due!' => S::date()])
                ->handle(fn (array $a, Call $call) => Result::ok(app(ExpenseService::class)->saveRecurringRule($a, $call->user), 'Recurring bill added.')),

            Tool::make('toggle_recurring_expense_rule', 'Switch a recurring bill on or off.')
                ->scope('write:finance')->can('manage-expenses')->covers('ExpenseController@toggleRecurring')
                ->args(['rule_id!' => S::int()])
                ->handle(function (array $a) {
                    $rule = app(ExpenseService::class)->toggleRecurringRule(RecurringExpenseRule::findOrFail($a['rule_id']));

                    return Result::ok($rule, $rule->active ? 'Switched on.' : 'Switched off.');
                }),
        ];
    }
}
