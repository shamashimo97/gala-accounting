<?php

namespace Tests\Feature\Documents;

use App\Models\Reservation;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Real October 2026 bookings from the accountant's Hostaway payout master (Crest Visions).
 * Owner's choice 18 Dec 2026: follow Hostaway's sound parts (Expedia commission, Expedia 12% as tax,
 * Booking.com's VAT on its fees borne by the owner) but keep guest VAT out of the fee base.
 */
class PayoutMasterAlignmentTest extends TestCase
{
    use BuildsInvoicing, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-11 10:00', 'Asia/Dubai'));
        $this->setUpInvoicing();
    }

    private function feeBase(Reservation $reservation): string
    {
        return $this->proForma($reservation, 'proforma_fee')->data()['fee']['fee_base'];
    }

    public function test_expedia_commission_is_23_5_percent_of_the_room_rate_and_its_12_percent_is_tax(): void
    {
        // BCC 710, Abdullah Alanazi: 633.93 rent + 150 cleaning + 30 Tourism Dirham + 97.67 Expedia taxes = 911.60.
        $reservation = $this->book($this->unit(true), 8801, ['channelId' => 2005, 'channelName' => 'expedia', 'totalPrice' => 911.60], [
            ['name' => 'baseRate', 'type' => 'price', 'title' => 'Base rate', 'total' => 633.93],
            ['name' => 'cleaningFee', 'type' => 'fee', 'title' => 'Cleaning fee', 'total' => 150],
            ['name' => 'tourismFee', 'type' => 'tax', 'title' => 'Tourism Dirham', 'total' => 30],
        ]);

        $commission = $reservation->lines->firstWhere('source_name', 'derived:expedia_commission');
        $this->assertSame('-148.97', (string) $commission->amount); // Expedia compensation 104.60 + Accelerator 44.37
        $this->assertSame('762.63', (string) $reservation->expected_payout); // Expedia's remittance
        $this->assertSame('484.96', $this->feeBase($reservation)); // Hostaway: 484.96, owner payout 387.97 at 20%
    }

    public function test_booking_com_vat_on_its_fees_comes_off_before_the_fee_and_guest_vat_stays_out(): void
    {
        // BCW 3401, Melody Lai. The 360 city tax was paid at the flat, so it is not in Hostaway's total.
        $reservation = $this->book($this->unit(true), 8802, ['channelId' => 2002, 'channelName' => 'bookingcom', 'totalPrice' => 6915.55], [
            ['name' => 'baseRate', 'type' => 'price', 'title' => 'Base rate', 'total' => 6086.24],
            ['name' => 'cleaningFee', 'type' => 'fee', 'title' => 'Cleaning fee', 'total' => 505],
            ['name' => 'tourismFee', 'type' => 'tax', 'title' => 'Tourism fee', 'total' => 20],
            ['name' => 'vat', 'type' => 'tax', 'title' => 'VAT', 'total' => 304.31],
            ['name' => 'hostChannelFee', 'type' => 'commissions', 'title' => 'Host channel fee', 'total' => 1318.25],
            ['name' => 'otaPaymentProcessingFee', 'type' => 'commissions', 'title' => 'Payment fee', 'total' => 172.89],
        ]);

        $vat = $reservation->lines->firstWhere('source_name', 'derived:booking_fee_vat');
        $this->assertSame('-74.56', (string) $vat->amount); // 5% of 1,318.25 + 172.89
        $this->assertSame('5349.85', (string) $reservation->expected_payout); // Hostaway 5,709.85 less the 360 paid at the flat
        // Hostaway 4,824.85 less the guest VAT 304.31: the owner pays no management fee on VAT.
        $this->assertSame('4520.54', $this->feeBase($reservation));
    }

    public function test_stored_bookings_pick_up_the_new_rules_on_rederive(): void
    {
        $reservation = $this->book($this->unit(true), 8803, ['channelId' => 2005, 'channelName' => 'expedia', 'totalPrice' => 911.60], [
            ['name' => 'baseRate', 'type' => 'price', 'title' => 'Base rate', 'total' => 633.93],
            ['name' => 'cleaningFee', 'type' => 'fee', 'title' => 'Cleaning fee', 'total' => 150],
            ['name' => 'tourismFee', 'type' => 'tax', 'title' => 'Tourism Dirham', 'total' => 30],
        ]);
        \App\Models\Setting::query()->updateOrCreate(['key' => 'expedia_commission_percent'], ['value' => '0']);
        app()->forgetInstance(\App\Services\Settings::class);
        $this->artisan('hostaway:rederive', ['--channel' => ['expedia']])->expectsOutputToContain('Re-derived 1')->assertSuccessful();
        $this->assertNull($reservation->fresh()->lines->firstWhere('source_name', 'derived:expedia_commission'));
    }
}
