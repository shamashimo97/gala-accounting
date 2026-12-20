<?php

namespace Tests\Unit;

use App\Services\Documents\SettlementWaterfall;
use PHPUnit\Framework\TestCase;

/** Guest paid → channel → paid out → TD / cleaning / VAT → gross revenue → management fee + owner → zero. */
class SettlementWaterfallTest extends TestCase
{
    public function test_every_reservation_runs_down_to_zero(): void
    {
        $w = SettlementWaterfall::fromFee([
            'fee_percent' => '20.00', 'vat_mode' => 'inclusive', 'guest_vat_in_base' => 'excluded',
            'fee_base' => '7700.00', 'gross' => '1540.00', 'vat' => '73.33',
            'inputs' => [
                'total_guest_paid' => '10000.00', 'guest_vat' => '0.00', 'accommodation' => '9000.00', 'other_revenue_fees' => '0.00',
                'discounts' => '0.00', 'cleaning_fee' => '500.00', 'pass_through_fees' => '500.00', 'ota_host_commission' => '1000.00',
                'ota_payment_processing' => '300.00', 'agent_commission' => '0.00', 'expected_payout' => '8600.00', 'ota_resolution' => '-100.00',
            ],
        ], 'Booking.com');

        $rows = collect($w['rows'])->keyBy('label');

        $this->assertSame('10000.00', $rows['Guest paid']['balance']);
        $this->assertSame('10', $rows['Booking.com host / channel fee']['percent']);
        $this->assertSame('3', $rows['Booking.com payment processing fee']['percent']);
        $this->assertSame('8600.00', $rows['Paid out to Gala Guests']['balance']);
        $this->assertSame('7600.00', $rows['Gross rental revenue to share']['balance']);
        $this->assertSame('-1540.00', $rows['Management fee (Gala Guests)']['amount']);
        $this->assertSame('-6060.00', $rows['Owner rental share']['amount']);
        $this->assertSame('0.00', $w['balance']);
        $this->assertNull($w['payout_check']);
        $this->assertSame('6060.00', $w['owner_receives']);
    }
}
