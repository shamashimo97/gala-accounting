<?php

namespace Tests\Feature\Financials;

use App\Enums\Role;
use App\Models\Account;
use App\Services\Ledger\FinancialStatements;
use App\Services\Ledger\ManualJournals;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Documents\BuildsInvoicing;
use Tests\Feature\Mcp\CallsMcp;
use Tests\TestCase;

class FinancialStatementsTest extends TestCase
{
    use BuildsInvoicing, CallsMcp, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-11 10:00', 'Asia/Dubai'));
        $this->setUpInvoicing();
    }

    private function seedBooks(): array
    {
        $property = $this->unit();
        $this->book($property, 5001);
        $this->convert();
        // A Gala expense paid from the operating bank, and capital put in by the owner.
        app(ManualJournals::class)->post(['scope' => 'gala', 'date' => '2026-12-05', 'memo' => 'Owner capital paid in', 'lines' => [
            ['account' => '1010', 'debit' => '10000.00'], ['account' => '3000', 'credit' => '10000.00'],
        ]]);
        app(ManualJournals::class)->post(['scope' => 'gala', 'date' => '2026-12-06', 'memo' => 'Software subscription', 'lines' => [
            ['account' => '6020', 'debit' => '120.00'], ['account' => '1010', 'credit' => '120.00'],
        ]]);

        return [$property->landlord];
    }

    public function test_statements_balance_and_tie_out(): void
    {
        [$landlord] = $this->seedBooks();
        $fs = app(FinancialStatements::class);
        $period = $fs->period('custom', '2026-01-01', '2026-12-11', 'previous');

        $pl = $fs->profitAndLoss(Account::GALA, null, $period);
        $this->assertSame(32920, collect($pl['sections'])->firstWhere('key', 'revenue')['rows']->firstWhere('code', '4000')['amount']);
        $this->assertSame(12000, $pl['totals']['operating'][0]);
        $this->assertSame($pl['totals']['revenue'][0] - $pl['totals']['direct'][0] - 12000 - $pl['totals']['other'][0], $pl['totals']['net_profit'][0]);

        $bs = $fs->balanceSheet(Account::GALA, null, $period);
        $this->assertTrue($bs['balanced']);
        $equity = collect($bs['groups'])->firstWhere('key', 'equity')['rows'];
        $this->assertSame($pl['totals']['net_profit'][0], $equity->firstWhere('name', 'Profit for the year to date')['amount']);

        $tb = $fs->trialBalance(Account::GALA, null, $period);
        $this->assertTrue($tb['balanced']);

        $cf = $fs->cashFlow($period);
        $this->assertTrue($cf['ties']);
        $this->assertSame(1000000 - 12000, $cf['closing'][0]);
        $this->assertSame(1000000, collect($cf['sections'])->firstWhere('key', 'financing')['total'][0]);

        // The landlord's book balances too.
        $this->assertTrue($fs->balanceSheet(Account::LANDLORD, $landlord->id, $period)['balanced']);
        $this->assertTrue($fs->trialBalance(Account::LANDLORD, $landlord->id, $period)['balanced']);
    }

    public function test_periods_and_comparatives(): void
    {
        $fs = app(FinancialStatements::class);
        $p = $fs->period('last_month', null, null, 'previous');
        $this->assertSame(['2026-11-01', '2026-11-30', '2026-10-01', '2026-10-31'], [$p['from'], $p['to'], $p['compare']['from'], $p['compare']['to']]);
        $p = $fs->period(null, null, null, 'last_year');
        $this->assertSame(['2026-01-01', '2026-12-11', '2025-01-01', '2025-12-11'], [$p['from'], $p['to'], $p['compare']['from'], $p['compare']['to']]);
        $p = $fs->period('this_quarter', null, null, 'none');
        $this->assertSame('2026-10-01', $p['from']);
        $this->assertNull($p['compare']);
    }

    public function test_screens_and_exports(): void
    {
        [$landlord] = $this->seedBooks();
        $this->actingAs($this->userWithRole(Role::Accountant));

        $this->get(route('financials.index'))->assertOk()->assertSee('Profit and loss')->assertSee('Management Fee Income')->assertSee('329.20')
            ->assertSee('Balance sheet')->assertSee('Cash flow')->assertSee('Software and Subscriptions')->assertSee('Trial balance');
        $this->get(route('financials.index', ['landlord_id' => $landlord->id]))->assertOk()->assertSee('Rental Revenue')->assertDontSee('Cash flow (direct');

        $pdf = $this->get(route('financials.index', ['format' => 'pdf']))->assertOk();
        $this->assertStringStartsWith('%PDF', $pdf->getContent());
        $xlsx = $this->get(route('financials.index', ['format' => 'xlsx', 'compare' => 'last_year']))->assertOk();
        $this->assertStringStartsWith('PK', $xlsx->getContent());

        // Insights are for the super admin only.
        $this->get(route('insights.index'))->assertForbidden();
        $this->actingAs($this->userWithRole(Role::Operations));
        $this->get(route('financials.index'))->assertForbidden();
        $this->actingAs($this->userWithRole(Role::SuperAdmin));
        $this->get(route('insights.index'))->assertOk()->assertSee('Company insights')->assertSee('Profitability by owner')->assertSee($landlord->code)
            ->assertSee('Software and Subscriptions')->assertSee('Last 12 months');
    }

    public function test_mcp_tools(): void
    {
        $this->seedBooks();
        $this->mcpTokenFor($this->userWithRole(Role::SuperAdmin));

        $fs = $this->toolOk('financial_statements', ['from' => '2026-01-01', 'to' => '2026-12-11']);
        $this->assertStringContainsString('Gala Guests', json_encode($fs));
        $this->assertStringContainsString('"329.20"', json_encode($fs));
        $this->toolOk('company_insights');
        $this->toolOk('einvoicing_status');
    }
}
