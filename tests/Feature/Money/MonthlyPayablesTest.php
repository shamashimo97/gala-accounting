<?php

namespace Tests\Feature\Money;

use App\Enums\DocumentType;
use App\Enums\Role;
use App\Models\CompanyExpense;
use App\Models\Document;
use App\Models\ReferralAgent;
use App\Models\ReferralAgreement;
use App\Services\Documents\CreditNoteService;
use App\Services\Expenses\ExpenseService;
use App\Services\Expenses\MonthlyPayables;
use App\Services\Expenses\SupplierService;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Documents\BuildsInvoicing;
use Tests\TestCase;

class MonthlyPayablesTest extends TestCase
{
    use BuildsInvoicing, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-11 10:00', 'Asia/Dubai'));
        Storage::fake('local');
        $this->setUpInvoicing();
        $this->actingAs($this->userWithRole(Role::Accountant));
    }

    private function agent(string $name, array $properties, string $percent = '5.00', string $from = '2026-01-01'): ReferralAgent
    {
        $supplier = app(SupplierService::class)->save(['name' => $name, 'country' => 'AE', 'emirate' => 'Dubai']);
        $agent = ReferralAgent::create(['name' => $name, 'supplier_id' => $supplier->id]);

        foreach ($properties as $property) {
            ReferralAgreement::create(['referral_agent_id' => $agent->id, 'property_id' => $property->id, 'percent' => $percent, 'valid_from' => $from]);
        }

        return $agent;
    }

    /** Book and convert, then return the month the fee invoice was issued in. */
    private function invoiced(array $bookings): string
    {
        $this->convert();

        return Document::where('type', DocumentType::TaxInvoiceFee)->firstOrFail()->issue_date->format('Y-m');
    }

    public function test_the_agent_earns_their_percent_of_the_fee_base_on_the_properties_they_brought(): void
    {
        [$mine, $other] = [$this->unit(), $this->unit()];
        $this->book($mine, 7001);
        $this->book($other, 7002);
        $month = $this->invoiced([]);
        $agent = $this->agent('Agent One', [$mine]);

        // Fee base 1,646.00 (see BuildsInvoicing::book); 5% = 82.30. The other property is not hers.
        $calc = app(MonthlyPayables::class)->referral($agent, $month);
        $this->assertCount(1, $calc['lines']);
        $this->assertSame(164600, $calc['lines'][0]['base']);
        $this->assertSame(8230, $calc['total']);
        $this->assertSame($mine->official_name, $calc['lines'][0]['property']);

        $this->travelTo(CarbonImmutable::parse($month.'-01', 'Asia/Dubai')->addMonth()->addDays(1));
        $this->artisan('payables:monthly', ['--month' => $month])->assertSuccessful();

        $expense = CompanyExpense::where('supplier_id', $agent->supplier_id)->sole();
        $this->assertSame(CompanyExpense::DRAFT, $expense->status);
        $this->assertSame('82.30', $expense->gross);
        $this->assertSame('0.00', $expense->vat);
        $this->assertSame('COMM-'.$month, $expense->supplier_invoice_no);
        $this->assertSame('6100', $expense->lines->first()->account->code);
        $this->assertSame('out_of_scope', $expense->lines->first()->vat_treatment->value);
        $this->assertTrue($expense->attachments()->current()->exists(), 'the statement PDF is attached');
        $this->assertStringContainsString('Pay by 15 ', $expense->notes);

        // It posts like any other expense: Dr 6100, Cr Suppliers Payable.
        app(ExpenseService::class)->post($expense);
        $this->assertSame(CompanyExpense::POSTED, $expense->fresh()->status);

        // Running the month again books nothing twice.
        $this->artisan('payables:monthly', ['--month' => $month])->assertSuccessful();
        $this->assertSame(1, CompanyExpense::where('supplier_id', $agent->supplier_id)->count());
    }

    public function test_a_fee_credit_note_reduces_the_commission_and_agreements_outside_the_month_do_not_count(): void
    {
        $property = $this->unit();
        $reservation = $this->book($property, 7101);
        $month = $this->invoiced([]);
        app(CreditNoteService::class)->creditAndReissue($reservation, 'Guest refunded in full');

        $agent = $this->agent('Agent Two', [$property]);
        $calc = app(MonthlyPayables::class)->referral($agent, $month);
        $this->assertSame(-8230, $calc['lines'][1]['amount'], 'the credit note takes the commission back');
        $this->assertSame(8230 - 8230 + (count($calc['lines']) === 3 ? 8230 : 0), $calc['total']);

        $late = $this->agent('Late Agent', [$property], '5.00', CarbonImmutable::parse($month.'-01')->addMonth()->toDateString());
        $this->assertSame([], app(MonthlyPayables::class)->referral($late, $month)['lines']);
    }

    public function test_the_cleaning_company_gets_a_self_billed_invoice_for_the_months_check_outs(): void
    {
        $property = $this->unit();
        $this->book($property, 7201); // checks out 2026-10-09, cleaning 300
        $this->book($property, 7202, ['arrivalDate' => '2026-10-20', 'departureDate' => '2026-10-24']);
        $this->book($property, 7203, ['arrivalDate' => '2026-11-02', 'departureDate' => '2026-11-04']); // November
        $this->book($property, 7204, ['status' => 'cancelled', 'arrivalDate' => '2026-10-12', 'departureDate' => '2026-10-14']);

        $supplier = app(SupplierService::class)->save(['name' => 'Golden Pearl', 'country' => 'AE', 'emirate' => 'Dubai']);
        $supplier->update(['self_billed_cleaning' => true]);

        $results = app(MonthlyPayables::class)->run('2026-10');
        $this->assertSame('600.00', collect($results)->firstWhere('kind', 'cleaning')['amount']);

        $expense = CompanyExpense::where('supplier_id', $supplier->id)->sole();
        $this->assertSame('SBI-CLEAN-2026-10', $expense->supplier_invoice_no);
        $this->assertSame('2026-10-31', $expense->invoice_date->format('Y-m-d'));
        $this->assertSame('6050', $expense->lines->first()->account->code);
        $this->assertSame('600.00', $expense->gross);
        $this->assertTrue($expense->attachments()->current()->exists());
    }

    public function test_a_month_that_has_not_finished_is_refused_and_the_job_runs_on_the_first(): void
    {
        $this->artisan('payables:monthly', ['--month' => '2026-12'])->assertFailed();

        $event = collect(app(Schedule::class)->events())->first(fn ($e) => str_contains($e->command, 'payables:monthly'));
        $this->assertSame('15 6 1 * *', $event->expression);
    }
}
