<?php

namespace Tests\Feature\Money;

use App\Enums\Role;
use App\Models\Account;
use App\Models\CompanyExpense;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\RecurringExpenseRule;
use App\Models\Supplier;
use App\Services\Expenses\ExpenseService;
use App\Services\Expenses\SupplierService;
use App\Services\Ledger\LedgerReports;
use App\Services\PeriodLocks;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;
use Throwable;

class ExpenseTest extends TestCase
{
    use RefreshDatabase;

    private Supplier $local;

    private Supplier $foreign;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-11 10:00', 'Asia/Dubai'));
        Storage::fake('local');
        $this->actingAs($this->userWithRole(Role::Accountant));

        $suppliers = app(SupplierService::class);
        $this->local = $suppliers->save(['name' => 'Bay Square Offices LLC', 'country' => 'ae', 'emirate' => 'Dubai', 'trn' => '100 4000 5000 6003']);
        $this->foreign = $suppliers->save(['name' => 'Cloudware Inc', 'country' => 'US']);
    }

    private function invoice(string $name = 'invoice.pdf'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, '%PDF-1.4 '.$name.' '.uniqid());
    }

    private function draft(array $lines, array $overrides = [], bool $attach = true): CompanyExpense
    {
        return app(ExpenseService::class)->saveDraft($overrides + [
            'supplier_id' => $this->local->id, 'supplier_invoice_no' => 'INV-'.uniqid(), 'invoice_date' => '2026-12-01', 'lines' => $lines,
        ], null, $attach ? $this->invoice() : null);
    }

    private function bal(string $code): string
    {
        $fils = app(LedgerReports::class)->balance('gala', $code);

        return Money::decimal(Account::of('gala', $code)->isDebitNormal() ? $fils : -$fils);
    }

    private function shape(JournalEntry $entry): array
    {
        return $entry->lines->map(fn (JournalLine $l) => $l->account->code.' '.((float) $l->debit > 0 ? 'Dr '.$l->debit : 'Cr '.$l->credit).' '.($l->tax_code ?? '-'))->all();
    }

    private function assertRefused(callable $attempt, string $contains): void
    {
        try {
            $attempt();
            $this->fail("Allowed, expected a refusal containing: {$contains}");
        } catch (ValidationException $e) {
            $this->assertStringContainsString($contains, implode(' ', array_merge(...array_values($e->errors()))));
        }
    }

    // ---- Postings by VAT treatment -----------------------------------------------------------

    public function test_a_standard_recoverable_expense_posts_net_input_vat_and_payable_on_the_invoice_date(): void
    {
        $expense = $this->draft([['description' => 'Office rent, December', 'account' => '6030', 'vat_treatment' => 'standard_recoverable', 'net' => '1000.00', 'vat' => '50.00']]);

        $this->assertSame('EXP-000001', $expense->ref);
        $this->assertSame('draft', $expense->status);
        $this->assertSame(0, JournalEntry::count()); // a draft posts nothing

        $expense = app(ExpenseService::class)->post($expense);

        $this->assertSame('posted', $expense->status);
        $this->assertSame('2026-12-01', $expense->posted_on->format('Y-m-d'));
        $this->assertSame('2026-12-01', $expense->journalEntry->entry_date->format('Y-m-d'));
        $this->assertSame(['6030 Dr 1000.00 P-SR', '1300 Dr 50.00 P-SR', '2400 Cr 1050.00 -'], $this->shape($expense->journalEntry));
        $this->assertSame(['1000.00', '50.00', '1050.00'], [$expense->net, $expense->vat, $expense->gross]);

        // Paying it clears the payable from the bank.
        app(ExpenseService::class)->pay($expense, '2026-12-05', 'TRF-881');
        $this->assertSame('0.00', $this->bal('2400'));
        $this->assertSame('-1050.00', $this->bal('1010'));
        $this->assertSame('50.00', $this->bal('1300'));
        $this->assertSame([], app(LedgerReports::class)->integrityProblems());
    }

    public function test_blocked_input_tax_goes_into_the_cost_and_other_treatments_carry_no_vat(): void
    {
        $expense = app(ExpenseService::class)->post($this->draft([
            ['description' => 'Client dinner', 'account' => '6010', 'vat_treatment' => 'standard_non_recoverable', 'net' => '400.00', 'vat' => '20.00'],
            ['description' => 'International courier', 'account' => '6000', 'vat_treatment' => 'zero_rated', 'net' => '120.00'],
            ['description' => 'Bank charges', 'account' => '6080', 'vat_treatment' => 'exempt', 'net' => '30.00'],
            ['description' => 'Trade licence renewal', 'account' => '6070', 'vat_treatment' => 'out_of_scope', 'net' => '5000.00'],
        ]));

        $this->assertSame(['6010 Dr 420.00 P-SR-NR', '6000 Dr 120.00 P-ZR', '6080 Dr 30.00 P-EX', '6070 Dr 5000.00 P-OS', '2400 Cr 5570.00 -'], $this->shape($expense->journalEntry));
        $this->assertSame('0.00', $this->bal('1300'));
        $this->assertSame(['5550.00', '20.00', '5570.00'], [$expense->net, $expense->vat, $expense->gross]);
    }

    public function test_foreign_services_are_reverse_charged_in_aed_at_the_given_rate(): void
    {
        $expense = app(ExpenseService::class)->post($this->draft(
            [['description' => 'Channel manager subscription', 'account' => '6020', 'vat_treatment' => 'reverse_charge_import_services', 'net' => '100.00']],
            ['supplier_id' => $this->foreign->id, 'currency' => 'USD', 'fx_rate' => '3.6725'],
        ));

        // 100 USD × 3.6725 = 367.25 AED; self-accounted VAT 5% = 18.3625 → 18.36. The supplier is owed the net only.
        $this->assertSame(['6020 Dr 367.25 P-RC', '1310 Dr 18.36 P-RC', '2210 Cr 18.36 RC-OUT', '2400 Cr 367.25 -'], $this->shape($expense->journalEntry));
        $this->assertSame(['367.25', '0.00', '367.25'], [$expense->net, $expense->vat, $expense->gross]);
        $this->assertSame('100.00', $expense->lines[0]->net_fcy);
        $this->assertSame('18.36', $this->bal('2210'));
        $this->assertSame('18.36', $this->bal('1310'));

        // A foreign-currency expense needs its rate; reverse charge needs a foreign supplier.
        $this->assertRefused(fn () => $this->draft([['description' => 'x', 'account' => '6020', 'vat_treatment' => 'out_of_scope', 'net' => '10']], ['currency' => 'USD']), 'exchange rate');
        $this->assertRefused(fn () => app(ExpenseService::class)->post($this->draft([['description' => 'Local consultant', 'account' => '6070', 'vat_treatment' => 'reverse_charge_import_services', 'net' => '10']])), 'outside the UAE');
    }

    // ---- [RULE]s -----------------------------------------------------------------------------

    public function test_an_expense_cannot_be_posted_without_the_suppliers_invoice_attached(): void
    {
        $line = [['description' => 'Internet', 'account' => '6030', 'vat_treatment' => 'standard_recoverable', 'net' => '300.00']];
        $expense = $this->draft($line, attach: false);

        $this->assertRefused(fn () => app(ExpenseService::class)->post($expense), 'Attach the supplier');
        $this->assertSame('draft', $expense->fresh()->status);
        $this->assertSame(0, JournalEntry::count());

        // The invoice number and date are needed too.
        $this->assertRefused(fn () => app(ExpenseService::class)->post($this->draft($line, ['supplier_invoice_no' => null, 'invoice_date' => null])), 'invoice number and date');

        app(ExpenseService::class)->saveDraft(['supplier_id' => $this->local->id, 'supplier_invoice_no' => 'INV-77', 'invoice_date' => '2026-12-01', 'lines' => $line], $expense, $this->invoice());
        $this->assertSame('posted', app(ExpenseService::class)->post($expense)->status);
        $this->assertSame('15.00', $this->bal('1300')); // VAT left empty defaults to 5%
    }

    public function test_input_vat_is_not_recoverable_without_a_valid_tax_invoice(): void
    {
        $noTrn = app(SupplierService::class)->save(['name' => 'Corner Stationery', 'country' => 'AE', 'emirate' => 'Dubai']);
        $expense = $this->draft([['description' => 'Paper', 'account' => '6030', 'vat_treatment' => 'standard_recoverable', 'net' => '100.00', 'vat' => '5.00']], ['supplier_id' => $noTrn->id]);

        $this->assertRefused(fn () => app(ExpenseService::class)->post($expense), 'cannot be recovered without a valid tax invoice');

        // VAT that is not 5% of the net is questioned before it is saved.
        $this->assertRefused(fn () => $this->draft([['description' => 'Odd', 'account' => '6030', 'vat_treatment' => 'standard_recoverable', 'net' => '100.00', 'vat' => '9.00']]), 'VAT is not 5.00%');
        $this->assertRefused(fn () => $this->draft([['description' => 'Odd', 'account' => '6030', 'vat_treatment' => 'zero_rated', 'net' => '100.00', 'vat' => '5.00']]), 'has no supplier VAT');
        // Only Gala's expense categories can be used: not client money, not income.
        $this->assertRefused(fn () => $this->draft([['description' => 'x', 'account' => '2000', 'vat_treatment' => 'out_of_scope', 'net' => '10']]), 'category');
    }

    public function test_the_same_supplier_invoice_cannot_be_booked_twice(): void
    {
        $line = [['description' => 'Rent', 'account' => '6030', 'vat_treatment' => 'standard_recoverable', 'net' => '1000']];
        $first = app(ExpenseService::class)->post($this->draft($line, ['supplier_invoice_no' => 'INV-001']));

        $this->assertRefused(fn () => $this->draft($line, ['supplier_invoice_no' => 'inv 001']), "already booked as {$first->ref}");

        // Same TRN under another supplier record is the same supplier.
        $twin = app(SupplierService::class)->save(['name' => 'Bay Square Offices (duplicate record)', 'country' => 'AE', 'emirate' => 'Dubai', 'trn' => '100400050006003']);
        $this->assertRefused(fn () => $this->draft($line, ['supplier_id' => $twin->id, 'supplier_invoice_no' => 'INV-001']), 'already booked');

        // A different invoice number is fine; so is re-booking after a reversal.
        $this->assertSame('draft', $this->draft($line, ['supplier_invoice_no' => 'INV-002'])->status);
        app(ExpenseService::class)->reverse($first, 'Booked against the wrong month');
        $this->assertSame('draft', $this->draft($line, ['supplier_invoice_no' => 'INV-001'])->status);
    }

    public function test_an_invoice_dated_in_a_locked_month_is_posted_today(): void
    {
        app(PeriodLocks::class)->lock('2026-10', $this->userWithRole(Role::SuperAdmin), 'Q3 follow-up closed');

        $expense = app(ExpenseService::class)->post($this->draft(
            [['description' => 'Late invoice', 'account' => '6000', 'vat_treatment' => 'standard_recoverable', 'net' => '200']], ['invoice_date' => '2026-10-20']));

        $this->assertSame('2026-12-11', $expense->posted_on->format('Y-m-d'));
        $this->assertSame('2026-10-20', $expense->journalEntry->details['invoice_date']);

        // An open month keeps the invoice date.
        $open = app(ExpenseService::class)->post($this->draft([['description' => 'November invoice', 'account' => '6000', 'vat_treatment' => 'standard_recoverable', 'net' => '200']], ['invoice_date' => '2026-11-20']));
        $this->assertSame('2026-11-20', $open->posted_on->format('Y-m-d'));
        $this->assertRefused(fn () => $this->draft([['description' => 'x', 'account' => '6000', 'vat_treatment' => 'out_of_scope', 'net' => '1']], ['invoice_date' => '2026-12-12']), 'future');
    }

    public function test_a_posted_expense_cannot_be_edited_or_deleted_only_reversed(): void
    {
        $line = [['description' => 'Rent', 'account' => '6030', 'vat_treatment' => 'standard_recoverable', 'net' => '1000']];
        $service = app(ExpenseService::class);
        $expense = $service->pay($service->post($this->draft($line)), '2026-12-02', 'TRF-1');

        $this->assertRefused(fn () => $service->saveDraft(['supplier_id' => $this->local->id, 'lines' => $line], $expense), 'cannot be edited');
        $this->assertRefused(fn () => $service->post($expense), 'already posted');
        $this->assertRefused(fn () => $service->pay($expense, '2026-12-03', 'TRF-2'), 'not an unpaid');
        $this->assertRefused(fn () => $service->reverse($expense, ''), 'Say why');

        try {
            $expense->delete();
            $this->fail('A posted expense was deleted.');
        } catch (Throwable $e) {
            $this->assertStringContainsString('cannot be deleted', $e->getMessage());
        }

        $service->reverse($expense, 'Supplier cancelled the invoice');

        $this->assertSame('reversed', $expense->fresh()->status);
        foreach (['6030', '1300', '2400', '1000'] as $code) {
            $this->assertSame('0.00', $this->bal($code), $code);
        }
        $this->assertSame(4, JournalEntry::count()); // expense, payment and their reversals: all still there
        $this->assertSame([], app(LedgerReports::class)->integrityProblems());

        // A draft, on the other hand, can simply be discarded.
        $draft = $this->draft($line);
        $draft->delete();
        $this->assertNull(CompanyExpense::find($draft->id));
    }

    // ---- Recurring bills ---------------------------------------------------------------------

    public function test_recurring_bills_create_one_draft_per_period_that_still_needs_its_invoice(): void
    {
        $rule = RecurringExpenseRule::create([
            'supplier_id' => $this->local->id, 'description' => 'Office rent', 'account_id' => Account::of('gala', '6030')->id,
            'net' => '1000.00', 'vat_treatment' => 'standard_recoverable', 'frequency' => 'monthly', 'next_due' => '2026-11-01',
        ]);

        $this->artisan('expenses:recurring')->expectsOutputToContain('2 draft expense(s) created')->assertSuccessful();
        $this->artisan('expenses:recurring')->expectsOutputToContain('0 draft expense(s) created')->assertSuccessful();

        $drafts = CompanyExpense::where('recurring_expense_rule_id', $rule->id)->get();
        $this->assertCount(2, $drafts);
        $this->assertSame(['draft', 'draft'], $drafts->pluck('status')->all());
        $this->assertSame('1050.00', $drafts[0]->gross);
        $this->assertSame('2027-01-01', $rule->fresh()->next_due->format('Y-m-d'));
        $this->assertSame(0, JournalEntry::count());
        $this->assertRefused(fn () => app(ExpenseService::class)->post($drafts[0]), 'Attach the supplier');

        $event = collect(app(Schedule::class)->events())->first(fn ($e) => str_contains($e->command, 'expenses:recurring'));
        $this->assertSame('0 6 * * *', $event->expression);
    }

    // ---- Screens -----------------------------------------------------------------------------

    public function test_an_accountant_books_posts_and_pays_an_expense_through_the_screens(): void
    {
        $this->get(route('expenses.create'))->assertOk()->assertSee('Save draft')->assertSee('Reverse charge: services from abroad');

        $response = $this->post(route('expenses.store'), [
            'supplier_id' => $this->local->id, 'supplier_invoice_no' => 'BSO-2291', 'invoice_date' => '2026-12-01', 'currency' => 'AED',
            'lines' => [['description' => 'Office rent', 'account' => '6030', 'vat_treatment' => 'standard_recoverable', 'net' => '1000', 'vat' => ''], ['description' => '', 'account' => '', 'vat_treatment' => 'standard_recoverable', 'net' => '']],
            'file' => $this->invoice('BSO-2291.pdf'),
        ]);
        $expense = CompanyExpense::sole();
        $response->assertRedirect(route('expenses.show', $expense));

        $this->get(route('expenses.show', $expense))->assertOk()->assertSee('BSO-2291.pdf')->assertSee('Post expense')->assertSee('1,050.00');
        $this->post(route('expenses.post', $expense))->assertSessionHas('status');
        $this->post(route('expenses.pay', $expense), ['date' => '2026-12-03', 'reference' => 'TRF-9'])->assertSessionHas('status');
        $this->get(route('expenses.show', $expense))->assertOk()->assertSee('Posted · paid')->assertSee('TRF-9')->assertDontSee('>Post expense</button>', false);
        $this->get(route('expenses.index', ['status' => 'posted']))->assertOk()->assertSee('EXP-000001');
        $this->get(route('expenses.edit', $expense))->assertNotFound();
        $this->get(route('suppliers.index'))->assertOk()->assertSee('Cloudware Inc');
        $this->get(route('expenses.recurring'))->assertOk()->assertSee('Add a recurring bill');

        // Read-only and operations users can look but not book.
        foreach ([Role::ReadOnly, Role::Operations] as $role) {
            $this->actingAs($this->userWithRole($role));
            $this->get(route('expenses.index'))->assertOk()->assertDontSee('>Book expense</a>', false);
            $this->get(route('expenses.create'))->assertForbidden();
            $this->post(route('expenses.reverse', $expense), ['reason' => 'x'])->assertForbidden();
            $this->post(route('suppliers.store'), ['name' => 'x', 'country' => 'AE'])->assertForbidden();
        }
        $this->assertSame('posted', $expense->fresh()->status);
    }
}
