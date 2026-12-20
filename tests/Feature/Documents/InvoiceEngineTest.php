<?php

namespace Tests\Feature\Documents;

use App\Enums\Role;
use App\Models\Discrepancy;
use App\Models\Document;
use App\Models\HostawayListing;
use App\Models\Landlord;
use App\Models\Reservation;
use App\Services\Documents\CreditNoteService;
use App\Services\Documents\DocumentPdf;
use App\Services\Documents\DocumentVerifier;
use App\Services\Documents\ProFormaService;
use App\Services\PeriodLocks;
use App\Services\Settings;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use LogicException;
use Tests\TestCase;

class InvoiceEngineTest extends TestCase
{
    use BuildsInvoicing, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-11 10:00', 'Asia/Dubai'));
        $this->setUpInvoicing();
    }

    private function counter(string $series): ?int
    {
        $value = DB::table('serial_counters')->where('series', $series)->value('last_number');

        return $value === null ? null : (int) $value;
    }

    // ---- Pro forma ---------------------------------------------------------------------------

    public function test_a_confirmed_booking_gets_two_pro_formas_with_pf_numbers_and_no_tax_serial(): void
    {
        $reservation = $this->book($this->unit(), 5001);

        $guest = $this->proForma($reservation);
        $fee = $this->proForma($reservation, 'proforma_fee');

        $this->assertSame('PF-LL0001-000001', $guest->serial);
        $this->assertSame('PF-GG-LL0001-000001', $fee->serial);
        $this->assertSame(1, $guest->version);
        $this->assertNull($guest->master_serial);
        $this->assertNull($guest->chain_hash);
        $this->assertSame('Pro Forma Invoice — Not a Tax Invoice', $guest->data()['title']);
        $this->assertFalse($guest->data()['is_tax_document']);

        // Issued on or before the date of supply; converts 14 days after it.
        $this->assertSame('2026-10-05', $guest->date_of_supply->format('Y-m-d'));
        $this->assertSame('2026-10-05', $guest->issue_date->format('Y-m-d'));
        $this->assertSame('2026-10-19', $guest->conversion_due_date->format('Y-m-d'));

        // No tax series has been touched.
        $this->assertNull($this->counter('LL0001-INV'));
        $this->assertNull($this->counter('GG-LL0001'));
        $this->assertSame(0, Document::tax()->count());

        $html = app(DocumentPdf::class)->html($guest->data());
        $this->assertStringContainsString('PRO FORMA — NOT A TAX INVOICE', $html);
        $this->assertStringContainsString('carries no tax serial number', $html);
    }

    public function test_the_management_fee_matches_the_agreed_worked_example_and_is_stored_with_its_formula(): void
    {
        $reservation = $this->book($this->unit(), 5001);
        $fee = $this->proForma($reservation, 'proforma_fee');
        $calc = $fee->data()['fee'];

        // 2,360 guest paid − 354 OTA commission − 300 cleaning − 60 Tourism Dirham = 1,646.
        $this->assertSame('1646.00', $calc['fee_base']);
        $this->assertSame('329.20', $calc['net']);
        $this->assertSame('16.46', $calc['vat']);
        $this->assertSame('345.66', $calc['gross']);
        $this->assertSame('329.20', $fee->net);
        $this->assertSame('16.46', $fee->vat);
        $this->assertSame('345.66', $fee->gross);

        // [RULE] formula, inputs and result are kept on the document.
        $this->assertStringContainsString('fee_base = accommodation + other_revenue_fees + discounts - ota_host_commission - ota_payment_processing', $calc['formula']);
        $this->assertSame('20.00', $calc['fee_percent']);
        $this->assertSame('exclusive', $calc['vat_mode']);
        $this->assertSame('net_of_ota_and_pass_through', $calc['basis']);
        $this->assertSame([
            'total_guest_paid' => '2360.00', 'guest_vat' => '0.00', 'accommodation' => '2000.00', 'other_revenue_fees' => '0.00',
            'discounts' => '0.00', 'cleaning_fee' => '300.00', 'pass_through_fees' => '60.00', 'ota_host_commission' => '354.00',
            'ota_payment_processing' => '0.00', 'agent_commission' => '0.00', 'expected_payout' => '2006.00',
        ], $calc['inputs']);
        $this->assertSame($fee->fee_agreement_id, $calc['fee_agreement_id']);

        $line = $fee->lines->sole();
        $this->assertSame('SR-DXB', $line->tax_code);
        $this->assertSame('5.00', $line->vat_rate);
        $this->assertStringContainsString('Management fee 20.00% of 1646.00 AED', $line->description);
        $this->assertStringNotContainsStringIgnoringCase('commission of', $line->description);
    }

    public function test_an_inclusive_agreement_takes_vat_out_of_the_fee(): void
    {
        $reservation = $this->book($this->unit(agreement: ['vat_mode' => 'inclusive']), 5001);
        $fee = $this->proForma($reservation, 'proforma_fee');

        // 1,646 × 20% = 329.20 including VAT; 329.20 ÷ 1.05 = 313.52; VAT 15.68.
        $this->assertSame(['313.52', '15.68', '329.20'], [$fee->net, $fee->vat, $fee->gross]);
        $this->assertStringContainsString('inclusive of VAT', $fee->data()['vat_note']);
    }

    public function test_other_fee_bases_are_calculated_as_named(): void
    {
        $expected = ['gross_guest_paid' => '2360.00', 'accommodation_only' => '2000.00', 'net_payout' => '2006.00'];

        foreach (array_keys($expected) as $i => $basis) {
            $reservation = $this->book($this->unit(agreement: ['fee_basis' => $basis]), 5100 + $i);
            $this->assertSame($expected[$basis], $this->proForma($reservation, 'proforma_fee')->data()['fee']['fee_base'], $basis);
        }
    }

    public function test_rounding_is_half_up_to_the_fil(): void
    {
        // Base 742.50 × 20% = 148.50; VAT 5% = 7.425 → 7.43.
        $reservation = $this->book($this->unit(), 5001, ['totalPrice' => 1050], [
            ['name' => 'baseRate', 'total' => 900], ['name' => 'cleaningFee', 'total' => 150], ['name' => 'hostChannelFee', 'total' => 157.5],
        ]);
        $fee = $this->proForma($reservation, 'proforma_fee');

        $this->assertSame(['148.50', '7.43', '155.93'], [$fee->net, $fee->vat, $fee->gross]);
    }

    // ---- Guest invoice VAT -------------------------------------------------------------------

    public function test_guest_document_for_an_unregistered_landlord_has_no_vat_and_no_trn(): void
    {
        $reservation = $this->book($this->unit(), 5001);
        $this->convert();
        $invoice = $this->invoice($reservation);
        $data = $invoice->data();

        $this->assertSame('Invoice', $data['title']);
        $this->assertNull($data['supplier']['trn']);
        $this->assertSame(['2360.00', '0.00', '2360.00'], [$invoice->net, $invoice->vat, $invoice->gross]);
        $this->assertTrue($invoice->lines->every(fn ($l) => $l->tax_code === null && $l->vat_rate === null));

        $accommodation = $invoice->lines->firstWhere('code', 'accommodation');
        $this->assertSame(['4.00', '500.00', '2000.00'], [$accommodation->quantity, $accommodation->unit_price, $accommodation->net]);

        // Gala's fee invoice still carries VAT.
        $this->assertSame('Tax Invoice', $this->invoice($reservation, 'tax_invoice_fee')->data()['title']);
    }

    public function test_registered_landlord_with_a_hostaway_vat_line_uses_that_line(): void
    {
        $reservation = $this->book($this->unit(registered: true), 5001, ['totalPrice' => 2370], [
            ['name' => 'baseRate', 'total' => 2000], ['name' => 'cleaningFee', 'total' => 200], ['name' => 'vat', 'total' => 110],
            ['name' => 'tourismFee', 'total' => 60], ['name' => 'hostChannelFee', 'total' => 300],
        ]);
        $pf = $this->proForma($reservation);

        $this->assertSame(['2260.00', '110.00', '2370.00'], [$pf->net, $pf->vat, $pf->gross]);
        $this->assertSame(['100.00', '10.00', '0.00'], $pf->lines->pluck('vat')->all());
        $this->assertSame(['SR-DXB', 'SR-DXB', 'OS'], $pf->lines->pluck('tax_code')->all());
        $this->assertSame([], Discrepancy::active()->pluck('type')->all());

        // Guest VAT is not part of the fee base: 2,000 − 300 = 1,700.
        $this->assertSame('1700.00', $this->proForma($reservation, 'proforma_fee')->data()['fee']['fee_base']);
    }

    public function test_a_cleaning_fee_the_channel_charged_no_vat_on_carries_no_vat(): void
    {
        // Booking.com style: 5% on the nightly rate only (100 = 5% of 2,000), none on cleaning.
        $reservation = $this->book($this->unit(registered: true), 5001, ['totalPrice' => 2360], [
            ['name' => 'baseRate', 'total' => 2000], ['name' => 'cleaningFee', 'total' => 200], ['name' => 'vat', 'total' => 100],
            ['name' => 'tourismFee', 'total' => 60],
        ]);
        $pf = $this->proForma($reservation);

        $this->assertSame(['2260.00', '100.00', '2360.00'], [$pf->net, $pf->vat, $pf->gross]);
        $this->assertSame(['100.00', '0.00', '0.00'], $pf->lines->pluck('vat')->all());
        $this->assertSame(['SR-DXB', 'OS', 'OS'], $pf->lines->pluck('tax_code')->all());
        $this->assertSame([], Discrepancy::active()->pluck('type')->all());
    }

    public function test_registered_landlord_without_a_vat_line_treats_prices_as_vat_inclusive(): void
    {
        $reservation = $this->book($this->unit(registered: true), 5001, ['totalPrice' => 2370], [
            ['name' => 'baseRate', 'total' => 2100], ['name' => 'cleaningFee', 'total' => 210],
            ['name' => 'tourismFee', 'total' => 60], ['name' => 'hostChannelFee', 'total' => 300],
        ]);
        $pf = $this->proForma($reservation);

        $this->assertSame(['2260.00', '110.00', '2370.00'], [$pf->net, $pf->vat, $pf->gross]);
        $this->assertSame(['2000.00', '200.00', '60.00'], $pf->lines->pluck('net')->all());
        $this->assertStringContainsString('Prices include VAT', $pf->data()['vat_note']);
        $this->assertSame('1700.00', $this->proForma($reservation, 'proforma_fee')->data()['fee']['fee_base']);

        // The tax agent can switch the fee base to include guest VAT: 2,100 − 300 = 1,800.
        app(Settings::class)->set('fee_base_guest_vat', 'include');
        app(ProFormaService::class)->sync($reservation);
        $this->assertSame('1800.00', $this->proForma($reservation, 'proforma_fee')->data()['fee']['fee_base']);
    }

    public function test_a_vat_line_that_breaks_the_rule_blocks_the_booking_with_a_discrepancy(): void
    {
        // 150 is not 5% of 2,200.
        $wrong = $this->book($this->unit(registered: true), 5001, ['totalPrice' => 2350], [
            ['name' => 'baseRate', 'total' => 2000], ['name' => 'cleaningFee', 'total' => 200], ['name' => 'vat', 'total' => 150],
        ]);
        // VAT collected for a landlord who is not registered.
        $unregistered = $this->book($this->unit(), 5002, ['totalPrice' => 2310], [
            ['name' => 'baseRate', 'total' => 2000], ['name' => 'cleaningFee', 'total' => 200], ['name' => 'vat', 'total' => 110],
        ]);

        foreach ([$wrong, $unregistered] as $reservation) {
            $this->assertNull($this->proForma($reservation));
            $this->assertTrue($reservation->discrepancies()->where('type', 'guest_vat_mismatch')->where('severity', 'high')->exists());
        }

        $report = $this->convert();
        $this->assertSame([], $report['converted']);
        $this->assertCount(2, $report['blocked']);
        $this->assertSame(0, Document::tax()->count());
    }

    public function test_a_discount_is_shown_on_the_accommodation_line(): void
    {
        $reservation = $this->book($this->unit(), 5001, ['totalPrice' => 2100], [
            ['name' => 'baseRate', 'total' => 2000], ['name' => 'weeklyDiscount', 'total' => -200], ['name' => 'cleaningFee', 'total' => 300],
        ]);
        $pf = $this->proForma($reservation);
        $line = $pf->lines->firstWhere('code', 'accommodation');

        $this->assertSame(['500.00', '200.00', '1800.00'], [$line->unit_price, $line->discount, $line->net]);
        $this->assertSame('2100.00', $pf->gross);
        $this->assertNull($pf->lines->firstWhere('code', 'discount'));
        $this->assertSame('1800.00', $this->proForma($reservation, 'proforma_fee')->data()['fee']['fee_base']);
    }

    // ---- Changes before conversion -----------------------------------------------------------

    public function test_a_change_before_conversion_makes_a_new_version_and_only_the_latest_converts(): void
    {
        $property = $this->unit();
        $reservation = $this->book($property, 5001);
        $first = $this->proForma($reservation);

        $this->book($property, 5001, ['totalPrice' => 2760, 'latestActivityOn' => '2026-09-25 09:00:00'], [
            ['name' => 'baseRate', 'total' => 2400], ['name' => 'cleaningFee', 'total' => 300],
            ['name' => 'tourismFee', 'total' => 60], ['name' => 'hostChannelFee', 'total' => 354],
        ]);

        $second = $this->proForma($reservation);
        $this->assertSame(Document::SUPERSEDED, $first->fresh()->status);
        $this->assertSame($first->serial, $second->serial);
        $this->assertSame(2, $second->version);
        $this->assertSame('2760.00', $second->gross);
        $this->assertSame('2360.00', $first->fresh()->gross);

        // The old version stays in the audit log.
        $this->assertDatabaseHas('audit_logs', ['auditable_type' => Document::class, 'auditable_id' => $first->id, 'event' => 'updated']);

        $this->convert();
        $invoice = $this->invoice($reservation);
        $this->assertSame($second->id, $invoice->pro_forma_id);
        $this->assertSame('2760.00', $invoice->gross);
        $this->assertSame(Document::CONVERTED, $second->fresh()->status);
        $this->assertSame(Document::SUPERSEDED, $first->fresh()->status);
        $this->assertSame(1, Document::where('type', 'tax_invoice_guest')->count());
    }

    public function test_cancellation_before_conversion_voids_the_pro_formas_and_uses_no_tax_serial(): void
    {
        $property = $this->unit();
        $cancelled = $this->book($property, 5001);
        $kept = $this->book($property, 5002, ['arrivalDate' => '2026-10-06', 'departureDate' => '2026-10-10']);

        $this->book($property, 5001, ['status' => 'cancelled', 'totalPrice' => 0, 'cancellationDate' => '2026-09-28'], []);

        $this->assertNull($this->proForma($cancelled));
        $this->assertSame(2, Document::where('reservation_id', $cancelled->id)->where('status', Document::VOIDED)->whereNotNull('voided_at')->count());

        $report = $this->convert();

        $this->assertCount(1, $report['converted']);
        $this->assertSame(0, Document::tax()->where('reservation_id', $cancelled->id)->count());
        // The first tax serial goes to the booking that did happen: nothing was consumed by the cancellation.
        $this->assertSame('LL0001-INV-000001', $this->invoice($kept)->serial);
        $this->assertSame(1, $this->counter('LL0001-INV'));
        $this->assertNull($this->counter('LL0001-CN'));
    }

    public function test_a_cancellation_that_keeps_revenue_is_still_invoiced_for_what_remains(): void
    {
        $property = $this->unit();
        $reservation = $this->book($property, 5001);

        $this->book($property, 5001, ['status' => 'cancelled', 'totalPrice' => 500, 'cancellationDate' => '2026-10-01'], [
            ['name' => 'baseRate', 'total' => 500], ['name' => 'hostChannelFee', 'total' => 75],
        ]);

        $pf = $this->proForma($reservation);
        $this->assertSame(2, $pf->version);
        $this->assertSame('500.00', $pf->gross);
        $this->assertSame('85.00', $this->proForma($reservation, 'proforma_fee')->net);
    }

    // ---- Conversion and serials --------------------------------------------------------------

    public function test_nothing_converts_before_the_conversion_date(): void
    {
        $reservation = $this->book($this->unit(), 5001);

        $this->travelTo(CarbonImmutable::parse('2026-10-18 23:00', 'Asia/Dubai'));
        $this->assertSame([], $this->convert()['converted']);
        $this->assertSame(0, Document::tax()->count());

        $this->travelTo(CarbonImmutable::parse('2026-10-19 03:00', 'Asia/Dubai'));
        $this->assertCount(1, $this->convert()['converted']);

        $invoice = $this->invoice($reservation);
        $this->assertSame('2026-10-19', $invoice->issue_date->format('Y-m-d'));
        $this->assertSame('2026-10-05', $invoice->date_of_supply->format('Y-m-d'));
        $this->assertSame(Document::ISSUED, $invoice->status);

        // Running again does nothing.
        $this->assertSame([], $this->convert()['converted']);
        $this->assertSame(2, Document::tax()->count());
    }

    public function test_serials_are_per_landlord_start_at_one_and_follow_conversion_order(): void
    {
        $a = $this->unit();
        $a2 = $this->unit(landlord: $a->landlord);
        $b = $this->unit();

        // Created out of order on purpose.
        $r1 = $this->book($a, 5003);                                                                         // due 19 Oct
        $r2 = $this->book($a2, 5001);                                                                        // due 19 Oct, lower Hostaway ID
        $r3 = $this->book($a, 5009, ['arrivalDate' => '2026-10-03', 'departureDate' => '2026-10-05', 'nights' => 2]); // due 17 Oct
        $r4 = $this->book($b, 5002, ['arrivalDate' => '2026-10-04', 'departureDate' => '2026-10-08']);         // due 18 Oct

        $report = $this->convert();

        $this->assertSame([5009, 5002, 5001, 5003], array_column($report['converted'], 'hostaway_reservation_id'));

        $this->assertSame('LL0001-INV-000001', $this->invoice($r3)->serial);
        $this->assertSame('LL0001-INV-000002', $this->invoice($r2)->serial);
        $this->assertSame('LL0001-INV-000003', $this->invoice($r1)->serial);
        $this->assertSame('LL0002-INV-000001', $this->invoice($r4)->serial);

        $this->assertSame('GG-LL0001-000001', $this->invoice($r3, 'tax_invoice_fee')->serial);
        $this->assertSame('GG-LL0002-000001', $this->invoice($r4, 'tax_invoice_fee')->serial);
        $this->assertSame('GG-LL0001-000003', $this->invoice($r1, 'tax_invoice_fee')->serial);

        // Gala's master register is one gapless sequence across landlords, per year of issue.
        $this->assertSame(
            ['GG-2026-000001', 'GG-2026-000002', 'GG-2026-000003', 'GG-2026-000004'],
            [$this->invoice($r3, 'tax_invoice_fee')->master_serial, $this->invoice($r4, 'tax_invoice_fee')->master_serial,
                $this->invoice($r2, 'tax_invoice_fee')->master_serial, $this->invoice($r1, 'tax_invoice_fee')->master_serial],
        );

        $this->assertSame([], app(DocumentVerifier::class)->verify()['problems']);
    }

    public function test_the_master_register_restarts_each_year_and_the_global_scheme_uses_it_as_the_serial(): void
    {
        $property = $this->unit();
        $this->book($property, 5001);
        $this->convert();

        $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00', 'Asia/Dubai'));
        app(Settings::class)->set('serial_scheme_gala', 'global');
        $next = $this->book($property, 5002, ['arrivalDate' => '2027-01-02', 'departureDate' => '2027-01-06']);
        $this->convert();

        $fee = $this->invoice($next, 'tax_invoice_fee');
        $this->assertSame('GG-2027-000001', $fee->master_serial);
        $this->assertSame('GG-2027-000001', $fee->serial);
        $this->assertSame('LL0001-INV-000002', $this->invoice($next)->serial);
        $this->assertSame([], app(DocumentVerifier::class)->verify()['problems']);
    }

    public function test_backfill_mode_dates_each_invoice_at_its_conversion_date(): void
    {
        $property = $this->unit();
        $late = $this->book($property, 5001);                                                                   // due 19 Oct
        $early = $this->book($property, 5002, ['arrivalDate' => '2026-10-02', 'departureDate' => '2026-10-04', 'nights' => 2]); // due 16 Oct

        $this->convert('2026-10-31', backdate: true);

        $this->assertSame(['LL0001-INV-000001', '2026-10-16'], [$this->invoice($early)->serial, $this->invoice($early)->issue_date->format('Y-m-d')]);
        $this->assertSame(['LL0001-INV-000002', '2026-10-19'], [$this->invoice($late)->serial, $this->invoice($late)->issue_date->format('Y-m-d')]);
    }

    public function test_blocked_bookings_are_skipped_reported_and_use_no_serial(): void
    {
        $settings = app(Settings::class);

        $ok = $this->book($this->unit(), 6001);

        $noDeed = $this->unit();
        $noDeed->update(['title_deed_no' => null]);
        $this->book($noDeed, 6002);

        $flagged = $this->book($this->unit(), 6003, ['totalPrice' => 9999]); // components do not add up

        $long = $this->book($this->unit(), 6004, ['departureDate' => '2026-11-04', 'nights' => 30]);

        $unconfirmed = $this->unit();
        $unconfirmed->feeAgreements()->first()->forceFill(['confirmed_at' => null, 'confirmed_by' => null])->save();
        $this->book($unconfirmed, 6005);

        $this->book($this->unit(), 6006, ['listingMapId' => 777001, 'listingName' => 'Nobody mapped this']);

        $report = $this->convert();

        $this->assertSame([6001], array_column($report['converted'], 'hostaway_reservation_id'));

        $reasons = collect($report['blocked'])->mapWithKeys(fn ($row) => [$row['hostaway_reservation_id'] => implode(' | ', $row['reasons'])]);
        $this->assertStringContainsString('Title deed number missing', $reasons[6002]);
        $this->assertStringContainsString('does not tie', $reasons[6003]);
        $this->assertStringContainsString('Long stay (30 nights)', $reasons[6004]);
        $this->assertStringContainsStringIgnoringCase('fee agreement', $reasons[6005]);
        $this->assertStringContainsString('not mapped', $reasons[6006]);

        // The long stay has a pro forma, but no tax invoice.
        $this->assertNotNull($this->proForma($long));
        $this->assertSame(2, Document::tax()->count());
        $this->assertSame(1, $this->counter('LL0001-INV'));
        $this->assertSame(1, Document::tax()->where('reservation_id', $ok->id)->where('type', 'tax_invoice_guest')->count());

        // Once the rule allows single invoices, the long stay converts on the next run.
        $settings->set('long_stay_invoicing', 'single');
        $this->assertSame([6004], array_column($this->convert()['converted'], 'hostaway_reservation_id'));
    }

    public function test_bookings_already_stored_on_a_listing_later_flagged_internal_only_are_not_invoiced_or_blocked(): void
    {
        $this->book($this->unit(), 6101, ['listingMapId' => 777002, 'listingName' => 'Test listing']);
        $this->assertSame([6101], array_column($this->convert()['blocked'], 'hostaway_reservation_id'));

        HostawayListing::where('hostaway_listing_id', 777002)->update(['internal_only' => true, 'internal_only_reason' => 'Test listing']);

        $report = $this->convert();
        $this->assertSame([], $report['blocked']);
        $this->assertSame([], $report['converted']);
        $this->assertSame(0, Reservation::invoiceable()->where('hostaway_reservation_id', 6101)->count());
    }

    public function test_a_locked_period_blocks_an_invoice_dated_inside_it(): void
    {
        $reservation = $this->book($this->unit(), 5001);
        app(PeriodLocks::class)->lock('2026-10', $this->userWithRole(Role::SuperAdmin), 'October VAT return filed');

        // A backfill run would date the invoice 19 October, inside the locked month.
        $report = $this->convert('2026-10-31', backdate: true);
        $this->assertSame([], $report['converted']);
        $this->assertStringContainsString('2026-10 is locked', implode(' ', $report['blocked'][0]['reasons']));
        $this->assertSame(0, Document::tax()->count());
        $this->assertNotNull($this->proForma($reservation));

        // A normal run dates it today, in an open period.
        $this->convert();
        $this->assertSame('2026-12-11', $this->invoice($reservation)->issue_date->format('Y-m-d'));
    }

    // ---- Immutability, credit notes, hash chain ----------------------------------------------

    public function test_a_tax_invoice_cannot_be_edited_or_deleted_by_code_or_by_sql(): void
    {
        $reservation = $this->book($this->unit(), 5001);
        $this->convert();
        $invoice = $this->invoice($reservation);

        foreach ([
            fn () => $invoice->update(['gross' => '1.00']),
            fn () => $invoice->update(['status' => 'voided']),
            fn () => $invoice->delete(),
            fn () => $invoice->lines->first()->update(['net' => '1.00']),
            fn () => $this->proForma($this->book($this->unit(), 5002))->update(['gross' => '1.00']),
        ] as $attempt) {
            try {
                $attempt();
                $this->fail('A document was changed.');
            } catch (LogicException) {
                $this->addToAssertionCount(1);
            }
        }

        foreach ([
            fn () => DB::table('documents')->where('id', $invoice->id)->update(['gross' => 1]),
            fn () => DB::table('documents')->where('id', $invoice->id)->delete(),
            fn () => DB::table('document_lines')->where('document_id', $invoice->id)->update(['net' => 1]),
            fn () => DB::table('document_lines')->where('document_id', $invoice->id)->delete(),
        ] as $attempt) {
            try {
                $attempt();
                $this->fail('The database accepted a change to a tax document.');
            } catch (QueryException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->assertSame('2360.00', $invoice->fresh()->gross);
    }

    public function test_a_change_after_conversion_raises_a_discrepancy_and_is_fixed_with_credit_notes(): void
    {
        $property = $this->unit();
        $reservation = $this->book($property, 5001);
        $this->convert();
        $invoice = $this->invoice($reservation);
        $feeInvoice = $this->invoice($reservation, 'tax_invoice_fee');

        // The OTA resolves a complaint after the invoice was issued.
        $this->book($property, 5001, ['totalPrice' => 2160, 'latestActivityOn' => '2026-12-11 09:00:00'], [
            ['name' => 'baseRate', 'total' => 1800], ['name' => 'cleaningFee', 'total' => 300],
            ['name' => 'tourismFee', 'total' => 60], ['name' => 'hostChannelFee', 'total' => 324],
        ]);

        $this->assertSame('2360.00', $invoice->fresh()->gross);
        $this->assertNull($this->proForma($reservation));
        $discrepancy = $reservation->discrepancies()->where('type', 'changed_after_conversion')->sole();
        $this->assertSame('high', $discrepancy->severity);
        $this->assertStringContainsString('LL0001-INV-000001', $discrepancy->summary);

        try {
            app(CreditNoteService::class)->creditAndReissue($reservation, ' ');
            $this->fail('A credit note needs a reason.');
        } catch (ValidationException) {
        }

        $this->actingAs($this->userWithRole(Role::Accountant));
        $notes = app(CreditNoteService::class)->creditAndReissue($reservation, 'Airbnb resolution: 200 refunded to the guest');

        [$guestCn, $feeCn] = $notes;
        $this->assertSame(['LL0001-CN-000001', null], [$guestCn->serial, $guestCn->master_serial]);
        $this->assertSame(['GG-LL0001-CN-000001', 'GG-CN-2026-000001'], [$feeCn->serial, $feeCn->master_serial]);
        $this->assertSame($invoice->id, $guestCn->credits_document_id);
        $this->assertSame($feeInvoice->id, $feeCn->credits_document_id);
        $this->assertSame([$invoice->gross, $feeInvoice->gross, $feeInvoice->vat], [$guestCn->gross, $feeCn->gross, $feeCn->vat]);
        $this->assertSame('2026-12-11', $guestCn->issue_date->format('Y-m-d'));
        $this->assertSame('Credit Note', $guestCn->data()['title']);
        $this->assertSame('Tax Credit Note', $feeCn->data()['title']);
        $this->assertSame('LL0001-INV-000001', $guestCn->data()['credit']['credits_serial']);

        $html = app(DocumentPdf::class)->html($feeCn->data());
        $this->assertStringContainsString('GG-LL0001-000001', $html);
        $this->assertStringContainsString('Airbnb resolution: 200 refunded to the guest', $html);

        // The original invoices are untouched; the discrepancy is closed; a new pro forma is waiting.
        $this->assertSame('2360.00', $invoice->fresh()->gross);
        $this->assertFalse($discrepancy->fresh()->status->isActive());
        $pf = $this->proForma($reservation);
        $this->assertSame([2, 'PF-LL0001-000001', '2160.00'], [$pf->version, $pf->serial, $pf->gross]);

        $this->convert();
        $this->assertSame(['LL0001-INV-000002', '2160.00'], [$this->invoice($reservation)->serial, $this->invoice($reservation)->gross]);
        $this->assertSame([], app(DocumentVerifier::class)->verify()['problems']);

        // Nothing left to credit twice.
        $this->book($property, 5001, ['latestActivityOn' => '2026-12-11 09:30:00', 'guestName' => 'Amira G. Guest', 'totalPrice' => 2160], [
            ['name' => 'baseRate', 'total' => 1800], ['name' => 'cleaningFee', 'total' => 300],
            ['name' => 'tourismFee', 'total' => 60], ['name' => 'hostChannelFee', 'total' => 324],
        ]);
        $this->assertSame(6, Document::tax()->count());
    }

    public function test_every_tax_document_is_hash_chained_and_tampering_is_detected(): void
    {
        $property = $this->unit();
        $first = $this->book($property, 5001);
        $second = $this->book($property, 5002, ['arrivalDate' => '2026-10-06', 'departureDate' => '2026-10-10']);
        $this->convert();

        $one = $this->invoice($first);
        $two = $this->invoice($second);

        $this->assertSame(Document::GENESIS_HASH, $one->prev_hash);
        $this->assertSame($one->chain_hash, $two->prev_hash);
        $this->assertSame(hash('sha256', $two->prev_hash.$two->content_hash), $two->chain_hash);
        $this->assertSame([1, 2], [$one->chain_position, $two->chain_position]);

        // The stored PDF is the issued PDF, and the footer carries the chain hash and position.
        $pdf = Storage::disk('documents')->get($one->pdf_path);
        $this->assertStringStartsWith('%PDF-', $pdf);
        $this->assertSame($one->pdf_hash, hash('sha256', $pdf));
        $html = app(DocumentPdf::class)->html($two->data());
        $this->assertStringContainsString($two->chain_hash, $html);
        $this->assertStringContainsString('no. 2 in series', $html);

        $this->assertSame(['series' => 2, 'documents' => 4, 'problems' => []], app(DocumentVerifier::class)->verify());
        $this->artisan('documents:verify')->assertSuccessful();

        Storage::disk('documents')->put($one->pdf_path, $pdf.'tampered');
        $problems = app(DocumentVerifier::class)->verify()['problems'];
        $this->assertCount(1, $problems);
        $this->assertStringContainsString('LL0001-INV-000001: PDF file has changed', $problems[0]);
        $this->artisan('documents:verify')->assertFailed();
    }

    // ---- PDF content and privacy -------------------------------------------------------------

    public function test_tax_invoice_pdfs_carry_every_mandatory_field(): void
    {
        $property = $this->unit(registered: true);
        $landlord = $property->landlord;
        $reservation = $this->book($property, 5001, ['totalPrice' => 2370], [
            ['name' => 'baseRate', 'total' => 2100], ['name' => 'cleaningFee', 'total' => 210],
            ['name' => 'tourismFee', 'total' => 60], ['name' => 'hostChannelFee', 'total' => 300],
        ]);
        $this->convert();

        $text = fn (Document $d) => preg_replace('/\s+/', ' ', html_entity_decode(preg_replace(['#<style.*?</style>#s', '/<[^>]+>/'], ' ', app(DocumentPdf::class)->html($d->data()))));

        $guest = $text($this->invoice($reservation));
        foreach ([
            'Tax Invoice', 'LL0001-INV-000001', 'Issue date 11 Dec 2026', 'Date of supply 05 Oct 2026',
            'Supplier '.$landlord->legal_name, $property->invoiceAddress(), 'TRN '.$landlord->trn,
            'Guest Amira Guest', 'Hostaway reservation ID 5001', 'Channel: Airbnb', 'Confirmation code HM5001', $property->official_name,
            '05 Oct 2026 to 09 Oct 2026', '4 nights', 'Description', 'Qty', 'Unit price', 'Discount', 'Net (AED)', 'VAT rate', 'VAT (AED)', 'Gross (AED)',
            'Accommodation, 4 nights', '5%', 'No VAT', 'Total excluding VAT AED 2,260.00', 'VAT AED 110.00', 'Total payable including VAT AED 2,370.00',
            'Amount paid via Airbnb AED 2,370.00', 'Balance due AED 0.00', 'Prices include VAT', 'Verification:', 'no. 1 in series',
        ] as $needle) {
            $this->assertStringContainsString($needle, $guest);
        }
        // [RULE] No "Issued by … as disclosed agent" statement (accountant, 20 Dec 2026).
        $this->assertStringNotContainsString('Issued by', $guest);
        $this->assertStringNotContainsString('disclosed agent', $guest);

        $fee = $text($this->invoice($reservation, 'tax_invoice_fee'));
        foreach ([
            'Tax Invoice', 'GG-LL0001-000001', 'Gala register no. GG-2026-000001', 'Supplier Gala Guests Vacation Homes',
            'Office 12, Bay Square, Business Bay, Dubai, UAE', 'TRN 100200300400003', 'Customer '.$landlord->legal_name, $property->invoiceAddress(),
            'TRN '.$landlord->trn, 'Management fee 20.00% of 1700.00 AED', 'exclusive of VAT', 'Total excluding VAT AED 340.00', 'VAT AED 17.00',
            'Total payable including VAT AED 357.00', 'How the management fee was calculated', 'Verification:',
            // From guest paid to zero: 2,370 − 300 channel = 2,070 paid out − 60 TD − 200 cleaning − 110 VAT = 1,700 − 357 fee − 1,343 owner = 0.
            'From guest paid to zero', 'Guest paid 2,370.00', 'Less Airbnb host / channel fee 12.66% -300.00 2,070.00', '= Paid out to Gala Guests 2,070.00',
            'Less Tourism Dirham and municipality fee -60.00 2,010.00', 'Less Cleaning fee -200.00 1,810.00', 'Less VAT on the guest invoice -110.00 1,700.00',
            '= Gross rental revenue to share 1,700.00', 'Less Management fee (Gala Guests) 21% -357.00 1,343.00', 'Less Owner rental share 79% -1,343.00 0.00',
            '= Balance 0.00', 'Owner receives AED 1,453.00',
        ] as $needle) {
            $this->assertStringContainsString($needle, $fee);
        }

        $this->assertStringNotContainsStringIgnoringCase('commission of', $fee);
        $this->assertStringNotContainsString('disclosed agent', $fee);
    }

    public function test_private_contact_details_never_reach_a_document(): void
    {
        $property = $this->unit(registered: true);
        $reservation = $this->book($property, 5001, ['totalPrice' => 2370], [
            ['name' => 'baseRate', 'total' => 2100], ['name' => 'cleaningFee', 'total' => 210],
            ['name' => 'tourismFee', 'total' => 60], ['name' => 'hostChannelFee', 'total' => 300],
        ]);
        $this->convert();
        $this->actingAs($this->userWithRole(Role::Accountant));
        app(CreditNoteService::class)->creditAndReissue($reservation, 'Test of every document type');

        $documents = Document::all();
        $this->assertSame(8, $documents->count()); // 2 pro formas ×2 versions, 2 invoices, 2 credit notes

        foreach ($documents as $document) {
            $outputs = [
                'stored content' => $document->payload,
                'pdf html' => app(DocumentPdf::class)->html($document->data()),
                'lines' => $document->lines->toJson(),
            ];

            foreach ($outputs as $where => $output) {
                foreach ($this->secrets as $what => $secret) {
                    $this->assertStringNotContainsString($secret, $output, "{$what} found in {$where} of {$document->serial}");
                }
            }

            // The only contact details on a document are Gala's own.
            preg_match_all('/[\w.+-]+@[\w-]+\.[\w.-]+/', $outputs['pdf html'], $emails);
            $this->assertSame([], array_diff($emails[0], ['accounts@galaguests.example']));
        }

        // The landlord's bank details and the guest's contact details are not in the whitelist at all.
        $keys = [];
        $data = $documents->first()->data();
        array_walk_recursive($data, function ($value, $key) use (&$keys) {
            $keys[] = $key;
        });
        $this->assertSame([], array_intersect($keys, ['email_landlord', 'iban', 'bank_iban', 'guest_email', 'guest_phone', 'id_document_ref']));
    }

    // ---- Jobs --------------------------------------------------------------------------------

    public function test_the_nightly_jobs_are_scheduled_in_dubai_time_and_run_from_the_command_line(): void
    {
        $events = collect(app(Schedule::class)->events())->keyBy(fn ($e) => str($e->command)->after('artisan')->trim('"\' ')->toString());

        foreach (['documents:proformas --scheduled' => '30 2 * * *', 'documents:convert --scheduled' => '0 3 * * *'] as $command => $cron) {
            $event = $events->first(fn ($e, $key) => str_contains($key, $command));
            $this->assertNotNull($event, $command);
            $this->assertSame($cron, $event->expression);
            $this->assertSame('Asia/Dubai', (string) $event->timezone);
        }

        $reservation = $this->book($this->unit(), 5001);

        $this->artisan('documents:convert --as-of=2026-10-31')->assertExitCode(2);
        $this->artisan('documents:convert --dry-run')->expectsOutputToContain('Dry run: 1 converted, 0 blocked')->assertSuccessful();
        $this->assertSame(0, Document::tax()->count());

        $this->artisan('documents:proformas')->expectsOutputToContain('1 unchanged')->assertSuccessful();
        $this->artisan('documents:convert')->expectsOutputToContain('1 converted, 0 blocked')->assertSuccessful();

        $this->assertSame('console', $this->invoice($reservation)->source);
        $this->assertDatabaseHas('audit_logs', ['event' => 'documents.conversion_run', 'source' => 'console']);
        $this->assertSame(Landlord::first()->id, $this->invoice($reservation)->landlord_id);
        $this->assertSame(1, Reservation::count());
    }
}
