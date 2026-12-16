<?php

namespace Tests\Feature\Financials;

use App\Enums\Role;
use App\Models\Company;
use App\Models\EInvoiceSubmission;
use App\Models\Reservation;
use App\Services\EInvoicing\EInvoicing;
use App\Services\EInvoicing\PintAe;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Documents\BuildsInvoicing;
use Tests\TestCase;

class EInvoicingTest extends TestCase
{
    use BuildsInvoicing, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-11 10:00', 'Asia/Dubai'));
        $this->setUpInvoicing();
    }

    public function test_a_fee_invoice_exports_as_pint_ae_xml(): void
    {
        $property = $this->unit(registered: true);
        $reservation = $this->book($property, 5001);
        $this->convert();
        Company::current()->update(['trn' => '100123456700003', 'trade_licence_no' => '1234567', 'address_street' => 'Office 1, Business Bay', 'address_city' => 'Dubai', 'emirate' => 'DXB']);

        $fee = $this->invoice($reservation, 'tax_invoice_fee');
        $xml = app(EInvoicing::class)->xml($fee);
        $dom = new \DOMDocument;
        $dom->loadXML($xml);
        $x = new \DOMXPath($dom);
        $x->registerNamespace('cbc', 'urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2');
        $x->registerNamespace('cac', 'urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2');
        $v = fn (string $q) => $x->evaluate("string({$q})");

        $this->assertSame(PintAe::CUSTOMIZATION_ID, $v('/*/cbc:CustomizationID'));
        $this->assertSame('380', $v('/*/cbc:InvoiceTypeCode'));
        $this->assertSame('00000000', $v('/*/cbc:ProfileExecutionID'));
        $this->assertSame($fee->serial, $v('/*/cbc:ID'));
        $this->assertSame('1001234567', $v('/*/cac:AccountingSupplierParty/cac:Party/cbc:EndpointID'));
        $this->assertSame('0235', $v('/*/cac:AccountingSupplierParty/cac:Party/cbc:EndpointID/@schemeID'));
        $this->assertSame('TL', $v('/*/cac:AccountingSupplierParty/cac:Party/cac:PartyLegalEntity/cbc:CompanyID/@schemeAgencyID'));
        $this->assertSame('DXB', $v('/*/cac:AccountingSupplierParty/cac:Party/cac:PostalAddress/cbc:CountrySubentity'));
        $this->assertSame('97', $v('/*/cac:PaymentMeans/cbc:PaymentMeansCode'));
        $this->assertSame((string) $fee->vat, $v('/*/cac:TaxTotal/cbc:TaxAmount'));
        $this->assertSame((string) $fee->gross, $v('/*/cac:LegalMonetaryTotal/cbc:PayableAmount'));
        $this->assertSame('S', $v('/*/cac:InvoiceLine/cac:Item/cac:ClassifiedTaxCategory/cbc:ID'));
        $this->assertSame((string) $fee->gross, $v('/*/cac:InvoiceLine/cac:ItemPriceExtension/cbc:Amount'));
        $this->assertSame([], app(EInvoicing::class)->companyProblems());
        $this->assertSame([], app(EInvoicing::class)->documentProblems($fee));
        $this->assertSame('b2b', app(EInvoicing::class)->scope($fee));

        // The guest invoice is B2C and carries the disclosed-agent flag.
        $guest = $this->invoice($reservation);
        $this->assertSame('b2c', app(EInvoicing::class)->scope($guest));
        $this->assertStringContainsString('<cbc:ProfileExecutionID>00000100</cbc:ProfileExecutionID>', app(EInvoicing::class)->xml($guest));
    }

    public function test_screen_download_and_outbox_submission(): void
    {
        Storage::fake('local');
        $property = $this->unit();
        $reservation = $this->book($property, 5001);
        $this->convert();
        $fee = $this->invoice($reservation, 'tax_invoice_fee');
        $this->actingAs($this->userWithRole(Role::Accountant));

        $this->get(route('einvoicing.index'))->assertOk()->assertSee($fee->serial)->assertSee('Revenue under AED 50m')
            ->assertDontSee('Send to ASP');
        $this->get(route('einvoicing.xml', $fee))->assertOk()->assertHeader('Content-Type', 'application/xml');

        config(['gala.einvoicing.connector' => 'outbox']);
        Company::current()->update(['trn' => '100123456700003', 'trade_licence_no' => '1234567', 'address_street' => 'Office 1', 'address_city' => 'Dubai', 'emirate' => 'DXB']);
        // A landlord without a TRN is B2C: not e-invoiced.
        $this->assertSame('b2c', app(EInvoicing::class)->scope($fee));
        $this->post(route('einvoicing.submit', $fee))->assertSessionHasErrors('einvoicing');
        $this->assertSame(0, EInvoiceSubmission::count());

        $this->book($this->unit(registered: true), 5002);
        $this->convert();
        $fee = $this->invoice(Reservation::where('hostaway_reservation_id', 5002)->sole(), 'tax_invoice_fee');
        $this->assertSame('b2b', app(EInvoicing::class)->scope($fee));
        $this->post(route('einvoicing.submit', $fee))->assertRedirect();
        $submission = EInvoiceSubmission::sole();
        $this->assertSame('queued', $submission->status);
        Storage::disk('local')->assertExists($submission->xml_path);
        $this->post(route('einvoicing.submit', $fee))->assertSessionHasErrors('einvoicing');

        $this->actingAs($this->userWithRole(Role::Operations));
        $this->get(route('einvoicing.index'))->assertForbidden();
    }
}
