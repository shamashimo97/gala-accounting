<?php

namespace Tests\Feature\Money;

use App\Enums\Role;
use App\Models\Account;
use App\Models\CompanyExpense;
use App\Models\JournalEntry;
use App\Models\Supplier;
use App\Models\VatReturn;
use App\Services\Expenses\ExpenseRegister;
use App\Services\Expenses\ExpenseService;
use App\Services\Expenses\SupplierService;
use App\Services\Ledger\LedgerReports;
use App\Services\Vat\InputVatClaims;
use App\Services\Vat\VatReturnBuilder;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** Company expense register: register numbers, the VAT return input VAT is claimed in, and the filed lock (Owner, 2026-12-19). */
class ExpenseRegisterTest extends TestCase
{
    use RefreshDatabase;

    private Supplier $supplier;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-11 10:00', 'Asia/Dubai'));
        Storage::fake('local');
        $this->actingAs($this->userWithRole(Role::Accountant));
        $this->supplier = app(SupplierService::class)->save(['name' => 'Bayut FZ LLC', 'country' => 'ae', 'emirate' => 'Dubai', 'trn' => '100 4000 5000 6003']);
    }

    private function expense(string $invoiceDate, ?string $received = null, string $net = '1000.00'): CompanyExpense
    {
        $draft = app(ExpenseService::class)->saveDraft([
            'supplier_id' => $this->supplier->id, 'supplier_invoice_no' => 'BY-'.uniqid(), 'invoice_date' => $invoiceDate, 'received_on' => $received,
            'lines' => [['description' => 'Listing package', 'account' => '6100', 'vat_treatment' => 'standard_recoverable', 'net' => $net]],
        ], null, UploadedFile::fake()->createWithContent('bill.pdf', '%PDF-1.4 '.uniqid()));

        return $draft;
    }

    private function book(CompanyExpense $draft): CompanyExpense
    {
        return app(ExpenseService::class)->post($draft)->fresh();
    }

    private function balance(string $code): string
    {
        return Money::decimal(app(LedgerReports::class)->balance('gala', $code));
    }

    private function box9(string $period): array
    {
        $r = app(VatReturnBuilder::class)->build($period);

        return [$r['boxes']['9']['amount'], $r['boxes']['9']['vat'], $r['ok']];
    }

    public function test_register_numbers_are_issued_at_posting_in_order_and_the_check_passes(): void
    {
        $first = $this->expense('2026-12-01');
        $second = $this->expense('2026-11-20');

        $b = $this->book($second);
        $a = $this->book($first);

        $this->assertSame('PUR-000001', $b->register_no);
        $this->assertSame('PUR-000002', $a->register_no);
        $this->assertSame([], app(ExpenseRegister::class)->numberingProblems());

        app(ExpenseService::class)->reverse($a, 'Booked twice');
        $this->assertSame('PUR-000002', $a->fresh()->register_no, 'a reversed expense keeps its number');
        $this->assertSame([], app(ExpenseRegister::class)->numberingProblems());

        $this->get(route('expenses.register'))->assertOk()->assertSee('PUR-000001')->assertSee('Numbering check passed');
        $this->get(route('expenses.register', ['format' => 'csv']))->assertOk()->assertSee('PUR-000002');
    }

    public function test_an_old_invoice_from_a_quarter_filed_outside_the_system_is_claimed_in_the_next_period(): void
    {
        // Invoice dated in Q3 (filed outside the system): the window is Q3 or Q4, so it is claimed in Q4.
        $e = $this->book($this->expense('2026-08-10'));

        $this->assertSame(['2026-Q4', InputVatClaims::NEXT_PERIOD], [$e->vat_claim_period, $e->vat_claim_basis]);
        $this->assertSame('2026-08-10', $e->posted_on->toDateString(), 'the expense itself stays in August (corporate tax)');
        $this->assertSame(['1000.00', '50.00', true], $this->box9('2026-Q4'));
        $this->assertSame(['0.00', '0.00', true], $this->box9('2026-Q3'));
        $this->assertSame('0.00', $this->balance('1305'));
        $this->assertSame('50.00', $this->balance('1300'));

        $claim = JournalEntry::where('source_type', 'input_vat_claim')->where('source_id', $e->id)->first();
        $this->assertSame('2026-10-01', $claim->entry_date->toDateString());
    }

    public function test_an_invoice_received_late_opens_its_window_when_received(): void
    {
        $e = $this->book($this->expense('2026-03-15', '2026-12-05'));

        $this->assertSame(['2026-Q4', InputVatClaims::IN_PERIOD], [$e->vat_claim_period, $e->vat_claim_basis]);
        $this->assertSame(['1000.00', '50.00', true], $this->box9('2026-Q4'));
    }

    public function test_vat_outside_the_window_is_kept_out_of_box_9_for_a_voluntary_disclosure(): void
    {
        $e = $this->book($this->expense('2026-03-15'));

        $this->assertSame([null, InputVatClaims::DISCLOSURE], [$e->vat_claim_period, $e->vat_claim_basis]);
        $this->assertSame(['0.00', '0.00', true], $this->box9('2026-Q4'));
        $this->assertSame('50.00', $this->balance('1305'));
        $this->assertSame('disclosure', app(InputVatClaims::class)->status($e)['key']);
    }

    public function test_marking_vat_as_claimed_outside_needs_a_note_and_takes_it_out_of_the_return(): void
    {
        $e = $this->book($this->expense('2026-12-01'));
        $this->assertSame(['1000.00', '50.00', true], $this->box9('2026-Q4'));

        try {
            app(InputVatClaims::class)->change($e, InputVatClaims::CLAIMED_OUTSIDE, null);
            $this->fail('A claim moved outside its window needs a note.');
        } catch (ValidationException) {
        }

        app(InputVatClaims::class)->change($e, InputVatClaims::CLAIMED_OUTSIDE, 'Claimed by Crest Visions in the Q3 return');

        $this->assertSame(['0.00', '0.00', true], $this->box9('2026-Q4'));
        $this->assertSame('0.00', $this->balance('1300'));
        $this->assertSame('0.00', $this->balance('1305'));

        // And back: the VAT returns to Box 9 and the ledger still ties.
        app(InputVatClaims::class)->change($e->fresh(), '2026-Q4', null);
        $this->assertSame(['1000.00', '50.00', true], $this->box9('2026-Q4'));
        $this->assertSame('50.00', $this->balance('1300'));
    }

    public function test_a_claim_in_a_filed_return_is_locked_and_cannot_be_claimed_again(): void
    {
        $e = $this->book($this->expense('2026-10-05'));
        $return = VatReturn::create(['entity_type' => 'gala', 'period' => '2026-Q4', 'from_date' => '2026-10-01', 'to_date' => '2026-12-31', 'due_date' => '2027-01-28', 'status' => VatReturn::FILED]);
        app(InputVatClaims::class)->stampFiled($return);

        $e = $e->fresh();
        $this->assertSame($return->id, $e->vat_claim_return_id);
        $this->assertSame('filed', app(InputVatClaims::class)->status($e)['key']);

        $this->expectException(ValidationException::class);
        app(InputVatClaims::class)->change($e, InputVatClaims::DISCLOSURE, 'try');
    }

    public function test_reversing_a_deferred_claim_clears_both_vat_accounts_and_the_return_ties(): void
    {
        $e = $this->book($this->expense('2026-08-10'));
        app(ExpenseService::class)->reverse($e, 'Wrong supplier');

        $this->assertSame('0.00', $this->balance('1300'));
        $this->assertSame('0.00', $this->balance('1305'));
        $this->assertSame(['0.00', '0.00', true], $this->box9('2026-Q4'));
    }

    public function test_posting_period_rule_keeps_the_old_behaviour(): void
    {
        app(\App\Services\Settings::class)->set('input_vat_claim_rule', 'posting_period');
        $e = $this->book($this->expense('2026-11-10'));

        $this->assertSame(['2026-Q4', InputVatClaims::IN_PERIOD], [$e->vat_claim_period, $e->vat_claim_basis]);
        $this->assertSame(0, JournalEntry::where('source_type', 'input_vat_claim')->count());
        $this->assertSame('50.00', $this->balance('1300'));
    }

    public function test_the_expense_page_shows_the_claim(): void
    {
        $e = $this->book($this->expense('2026-08-10'));

        $this->get(route('expenses.show', $e))->assertOk()->assertSee('Input VAT claim')->assertSee('To claim in 2026-Q4');
        $this->post(route('expenses.vat-claim', $e), ['target' => 'voluntary_disclosure', 'note' => 'VD for Q3'])->assertRedirect();
        $this->assertSame(InputVatClaims::DISCLOSURE, $e->fresh()->vat_claim_basis);
    }
}
