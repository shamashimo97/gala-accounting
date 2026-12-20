<?php

namespace Tests\Feature\Money;

use App\Enums\Role;
use App\Models\Account;
use App\Models\Property;
use App\Models\PropertyStatement;
use App\Models\Reservation;
use App\Models\User;
use App\Services\Documents\ProFormaService;
use App\Services\Ledger\MoneyMovements;
use App\Services\Statements\PropertyStatementService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Documents\BuildsInvoicing;
use Tests\TestCase;

/** Owner balance carried between monthly statements (Owner, 20 Dec 2026). */
class OwnerBalanceTest extends TestCase
{
    use BuildsInvoicing, RefreshDatabase;

    private User $accountant;

    private Property $property;

    /** Owner share for the default booking: 2,000 revenue − 354 OTA − 345.66 management fee. */
    private const OWNER_SHARE = '1300.34';

    protected function setUp(): void
    {
        parent::setUp();

        $this->at('2026-09-25 09:00');
        Storage::fake('local');
        $this->setUpInvoicing();
        $this->accountant = $this->userWithRole(Role::Accountant);
        $this->actingAs($this->accountant);
        $this->property = $this->unit();
    }

    private function at(string $dubaiTime): void
    {
        $this->travelTo(CarbonImmutable::parse($dubaiTime, 'Asia/Dubai'));
    }

    private function stay(int $id, string $arrive, string $leave, array $overrides = [], ?array $finance = null, ?Property $property = null): Reservation
    {
        $nights = CarbonImmutable::parse($arrive)->diffInDays(CarbonImmutable::parse($leave));
        $reservation = $this->book($property ?? $this->property, $id, $overrides + ['arrivalDate' => $arrive, 'departureDate' => $leave, 'nights' => (int) $nights], $finance);
        app(ProFormaService::class)->sync($reservation);

        return $reservation->fresh();
    }

    private function service(): PropertyStatementService
    {
        return app(PropertyStatementService::class);
    }

    private function finalise(string $period, ?Property $property = null): PropertyStatement
    {
        $service = $this->service();
        $statement = $service->open($property ?? $this->property, $period);

        return $service->finalise($statement, $this->accountant);
    }

    public function test_an_unpaid_month_is_brought_forward_as_a_credit_balance(): void
    {
        $this->stay(8001, '2026-10-05', '2026-10-09');
        $this->stay(8002, '2026-11-10', '2026-11-14');

        $this->at('2026-11-02 10:00');
        $october = $this->finalise('2026-10')->data();
        $this->assertSame('0.00', $october['owner_balance']['brought_forward']);
        $this->assertSame(self::OWNER_SHARE, $october['owner_balance']['closing']);
        $this->assertSame('due_to_owner', $october['owner_balance']['position']);

        $november = $this->service()->build($this->property, '2026-11');
        $this->assertSame(self::OWNER_SHARE, $november['owner_balance']['brought_forward']);
        $this->assertSame([], $november['adjustments']);
        $this->assertSame('2600.68', $november['owner_balance']['closing']); // two months, nothing paid
        $this->assertSame('2600.68', $november['owner_balance']['to_pay']);
    }

    public function test_a_cancellation_after_the_statement_is_deducted_on_the_next_one_once(): void
    {
        $this->stay(8003, '2026-10-05', '2026-10-09');
        $this->stay(8004, '2026-11-10', '2026-11-14');

        $this->at('2026-11-02 10:00');
        $this->finalise('2026-10');

        // The October stay is cancelled in November with nothing kept.
        $this->at('2026-11-05 10:00');
        $this->stay(8003, '2026-10-05', '2026-10-09', ['status' => 'cancelled', 'cancellationDate' => '2026-11-05', 'totalPrice' => 0], []);

        $november = $this->service()->build($this->property, '2026-11');
        $this->assertCount(1, $november['adjustments']);
        $adjustment = $november['adjustments'][0];
        $this->assertSame('-'.self::OWNER_SHARE, $adjustment['amount']);
        $this->assertSame('Cancelled after the earlier statement', $adjustment['reason']);
        $this->assertSame(self::OWNER_SHARE, $adjustment['shown_before']);
        $this->assertSame(self::OWNER_SHARE, $november['owner_balance']['brought_forward']);
        $this->assertSame(self::OWNER_SHARE, $november['owner_balance']['closing']); // Oct gone, Nov earned
        $this->assertSame('0.00', $november['net_with_adjustments']);

        // Once November is final, December does not deduct it again.
        $this->at('2026-12-02 10:00');
        $this->finalise('2026-11');
        $december = $this->service()->build($this->property, '2026-12');
        $this->assertSame([], $december['adjustments']);
        $this->assertSame(self::OWNER_SHARE, $december['owner_balance']['brought_forward']);

        $this->get(route('property-statements.show', [$this->property, '2026-11']))->assertOk()
            ->assertSee('Owner balance carried forward')->assertSee('Cancelled after the earlier statement');
    }

    public function test_a_higher_amount_after_the_statement_is_added_and_a_payout_is_deducted(): void
    {
        $this->stay(8005, '2026-10-05', '2026-10-09');

        $this->at('2026-11-02 10:00');
        $this->finalise('2026-10');

        // Extended at a higher price after October was final.
        $this->stay(8005, '2026-10-05', '2026-10-09', [], [
            ['name' => 'baseRate', 'type' => 'price', 'title' => 'Base rate', 'total' => 2500],
            ['name' => 'cleaningFee', 'type' => 'fee', 'title' => 'Cleaning fee', 'total' => 300],
            ['name' => 'tourismFee', 'type' => 'tax', 'title' => 'Tourism Dirham', 'total' => 60],
            ['name' => 'hostChannelFee', 'type' => 'commissions', 'title' => 'Host channel fee', 'total' => 354],
        ]);

        $november = $this->service()->build($this->property, '2026-11');
        $this->assertCount(1, $november['adjustments']);
        $this->assertGreaterThan(0, (float) $november['adjustments'][0]['amount']);
        $this->assertStringStartsWith('More now', $november['adjustments'][0]['reason']);
        $due = (float) $november['adjustments'][0]['due_now'];
        $this->assertSame(number_format($due, 2, '.', ''), $november['owner_balance']['closing']);
    }

    public function test_payouts_reduce_the_balance_and_overpaying_leaves_a_debit(): void
    {
        $this->stay(8006, '2026-10-05', '2026-10-09');
        $landlord = $this->property->landlord;

        $this->at('2026-11-15 10:00');
        $this->finalise('2026-10');
        // A payout of 1,000, then the rest and 100 too many.
        $balance = $this->service()->build($this->property, '2026-11')['owner_balance'];
        $this->assertSame(self::OWNER_SHARE, $balance['brought_forward']);

        $this->recordPayout($landlord, 100000, '2026-11-15', 'TT-1');
        $balance = $this->freshBuild('2026-11')['owner_balance'];
        $this->assertSame('1000.00', $balance['paid_out']);
        $this->assertSame('300.34', $balance['closing']);

        $this->recordPayout($landlord, 40034, '2026-11-16', 'TT-2');
        $balance = $this->freshBuild('2026-11')['owner_balance'];
        $this->assertSame('-100.00', $balance['closing']);
        $this->assertSame('due_from_owner', $balance['position']);
        $this->assertSame('0.00', $balance['to_pay']);
    }

    public function test_held_owners_keep_a_credit_balance_without_a_payout_due(): void
    {
        $this->property->landlord->update(['payout_rule' => 'hold', 'payout_note' => 'Kept for later investment']);
        $this->stay(8007, '2026-10-05', '2026-10-09');

        $balance = $this->service()->build($this->property, '2026-10')['owner_balance'];
        $this->assertSame('held', $balance['position']);
        $this->assertSame(self::OWNER_SHARE, $balance['closing']);
        $this->assertSame('0.00', $balance['to_pay']);
        $this->assertStringContainsString('Kept for later investment', $balance['position_label']);
    }

    public function test_an_owner_with_two_properties_has_one_balance(): void
    {
        $second = $this->unit(landlord: $this->property->landlord);
        $this->stay(8008, '2026-10-05', '2026-10-09');
        $this->stay(8009, '2026-10-12', '2026-10-16', [], null, $second);

        $this->at('2026-11-02 10:00');
        $this->finalise('2026-10'); // only the first property is final
        $balance = $this->service()->build($second, '2026-11')['owner_balance'];

        $this->assertSame('2600.68', $balance['brought_forward']);
        $this->assertCount(2, $balance['properties']);
    }

    private function freshBuild(string $period): array
    {
        $this->app->forgetInstance(PropertyStatementService::class);

        return $this->service()->build($this->property->fresh(), $period);
    }

    private function recordPayout($landlord, int $fils, string $date, string $ref): void
    {
        app(MoneyMovements::class)->landlordPayout($landlord, $fils, $date, $ref, 'test', Account::BANK_CLIENT);
    }
}
