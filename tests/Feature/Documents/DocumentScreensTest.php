<?php

namespace Tests\Feature\Documents;

use App\Enums\Role;
use App\Models\Document;
use App\Services\Documents\SampleDocuments;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class DocumentScreensTest extends TestCase
{
    use BuildsInvoicing, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-11 10:00', 'Asia/Dubai'));
        $this->setUpInvoicing();
    }

    public function test_register_document_page_pdf_and_json_are_available_to_every_role_and_carry_no_private_data(): void
    {
        $reservation = $this->book($this->unit(registered: true), 5001, ['totalPrice' => 2370], [
            ['name' => 'baseRate', 'total' => 2100], ['name' => 'cleaningFee', 'total' => 210],
            ['name' => 'tourismFee', 'total' => 60], ['name' => 'hostChannelFee', 'total' => 300],
        ]);
        $this->convert();
        $invoice = $this->invoice($reservation);
        $fee = $this->invoice($reservation, 'tax_invoice_fee');

        $this->actingAs($this->userWithRole(Role::ReadOnly));

        $this->get(route('documents.index'))->assertOk()->assertSee('LL0001-INV-000001')->assertSee('GG-LL0001-000001')->assertSee('GG-2026-000001');
        $this->get(route('documents.index', ['kind' => 'pro_formas']))->assertOk()->assertSee('PF-LL0001-000001')->assertDontSee('>LL0001-INV-000001<', false);
        $this->get(route('documents.index', ['q' => '5001', 'side' => 'fee']))->assertOk()->assertSee('GG-LL0001-000001')->assertDontSee('>LL0001-INV-000001<', false);

        $this->get(route('documents.show', $fee))->assertOk()
            ->assertSee('This document is final')->assertSee('How the management fee was calculated')->assertSee($fee->chain_hash)->assertSee('1,700.00');
        $this->get(route('documents.show', $invoice->proForma))->assertOk()->assertSee('Converted')->assertSee('LL0001-INV-000001');

        // The PDF served is the stored file, byte for byte.
        $response = $this->get(route('documents.pdf', $invoice))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertSame($invoice->pdf_hash, hash('sha256', $response->getContent()));
        $this->assertDatabaseHas('audit_logs', ['event' => 'document.downloaded', 'auditable_id' => $invoice->id]);

        $this->assertStringStartsWith('%PDF-', $this->get(route('documents.pdf', $invoice->proForma))->assertOk()->getContent());

        $json = $this->get(route('documents.json', $invoice))->assertOk()
            ->assertJsonPath('register.serial', 'LL0001-INV-000001')
            ->assertJsonPath('register.chain_position', 1)
            ->assertJsonPath('document.totals.gross', '2370.00')
            ->assertJsonPath('document.lines.0.tax_code', 'SR-DXB')
            ->assertJsonPath('document.supplier.trn', $invoice->landlord->trn)
            ->getContent();
        $csv = $this->get(route('documents.export', ['kind' => 'all']))->assertOk()->streamedContent();
        $this->assertStringContainsString('LL0001-INV-000001', $csv);
        $this->assertStringContainsString('PF-GG-LL0001-000001', $csv);

        foreach ($this->secrets as $what => $secret) {
            $this->assertStringNotContainsString($secret, $json, $what);
            $this->assertStringNotContainsString($secret, $csv, $what);
        }
    }

    public function test_a_pdf_that_no_longer_matches_its_hash_is_not_served(): void
    {
        $reservation = $this->book($this->unit(), 5001);
        $this->convert();
        $invoice = $this->invoice($reservation);
        Storage::disk('documents')->put($invoice->pdf_path, 'not the invoice');

        $this->actingAs($this->userWithRole(Role::Accountant))->get(route('documents.pdf', $invoice))->assertStatus(500);
    }

    public function test_the_conversion_calendar_shows_due_converted_blocked_and_voided_and_exports(): void
    {
        $property = $this->unit();
        $converted = $this->book($property, 5001);                                                        // due 19 Oct
        $this->travelTo(CarbonImmutable::parse('2026-10-19 03:00', 'Asia/Dubai'));
        $this->convert();

        $this->travelTo(CarbonImmutable::parse('2026-10-21 10:00', 'Asia/Dubai'));
        $this->book($property, 5002, ['arrivalDate' => '2026-10-14', 'departureDate' => '2026-10-18']);  // due 28 Oct: waiting
        $this->book($property, 5003, ['arrivalDate' => '2026-10-06', 'departureDate' => '2026-10-10', 'totalPrice' => 9999]); // due 20 Oct: no pro forma, blocked
        $noPermit = $this->unit();
        $noPermit->update(['dtcm_permit_no' => null]);
        $this->book($noPermit, 5004, ['arrivalDate' => '2026-10-07', 'departureDate' => '2026-10-11']);   // due 21 Oct: pro forma, blocked
        $this->book($property, 5005, ['arrivalDate' => '2026-10-15', 'departureDate' => '2026-10-19']);
        $this->book($property, 5005, ['arrivalDate' => '2026-10-15', 'departureDate' => '2026-10-19', 'status' => 'cancelled', 'totalPrice' => 0], []); // voided today

        $this->actingAs($this->userWithRole(Role::Operations));

        $this->get(route('conversions.index'))->assertOk()
            ->assertSee('October 2026')
            ->assertSeeInOrder(['Due to convert: 1', 'Converted: 1', 'Blocked: 2', 'Voided: 1'])
            ->assertSee('LL0001-INV-000001')->assertSee('GG-LL0001-000001')
            ->assertSee('DTCM permit number missing')->assertSee('The financial breakdown does not tie')
            ->assertSee('No pro forma yet')
            ->assertDontSee('Convert due now');

        $this->get(route('conversions.index', ['view' => 'week', 'date' => '2026-10-19']))->assertOk()->assertSee('Week of 19 Oct 2026')->assertSee('Mon 19 Oct');
        $this->get(route('conversions.index', ['property_id' => $noPermit->id]))->assertOk()->assertSee('Blocked: 1')->assertSee('Converted: 0');
        $this->get(route('conversions.index', ['channel_id' => 999]))->assertOk()->assertSee('Nothing is due, converted, blocked or voided');

        $csv = $this->get(route('conversions.export'))->assertOk()->streamedContent();
        $this->assertStringContainsString('2026-10-19,converted,5001', $csv);
        $this->assertStringContainsString('2026-10-28,due,5002', $csv);
        $this->assertStringContainsString('2026-10-20,blocked,5003', $csv);
        $this->assertStringContainsString('2026-10-21,blocked,5004', $csv);
        $this->assertStringContainsString('2026-10-21,voided,5005', $csv);

        $this->assertSame('LL0001-INV-000001', $this->invoice($converted)->serial);
    }

    public function test_only_accountants_and_super_admins_can_issue_documents_from_the_screens(): void
    {
        $reservation = $this->book($this->unit(), 5001);

        $this->actingAs($this->userWithRole(Role::Operations));
        $this->post(route('conversions.run'))->assertForbidden();
        $this->post(route('reservations.credit', $reservation), ['reason' => 'x'])->assertForbidden();
        $this->post(route('reservations.pro-forma', $reservation))->assertRedirect();
        $this->assertSame(0, Document::tax()->count());

        $this->actingAs($this->userWithRole(Role::ReadOnly));
        $this->post(route('reservations.pro-forma', $reservation))->assertForbidden();

        $accountant = $this->userWithRole(Role::Accountant);
        $this->actingAs($accountant);
        $this->get(route('conversions.index'))->assertSee('Convert due now');
        $this->post(route('conversions.run'))->assertRedirect()->assertSessionHas('status', '1 converted, 0 blocked.');

        $invoice = $this->invoice($reservation);
        $this->assertSame([$accountant->id, 'ui'], [$invoice->issued_by, $invoice->source]);

        $this->get(route('reservations.show', $reservation))->assertOk()->assertSee('LL0001-INV-000001')->assertSee('Credit and re-issue');
        $this->post(route('reservations.credit', $reservation), ['reason' => ''])->assertSessionHasErrors('reason');
        $this->post(route('reservations.credit', $reservation), ['reason' => 'Guest refunded in full by the channel'])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame(['LL0001-CN-000001', 'GG-LL0001-CN-000001'], Document::whereIn('type', ['credit_note_guest', 'credit_note_fee'])->orderBy('id')->pluck('serial')->all());
        $this->get(route('reservations.show', $reservation))->assertOk()->assertSee('Credited')->assertSee('LL0001-CN-000001');
        $this->get(route('documents.index', ['kind' => 'credit_notes']))->assertOk()->assertSee('GG-CN-2026-000001');
    }

    public function test_the_reservation_page_explains_why_a_booking_cannot_be_invoiced(): void
    {
        $property = $this->unit();
        $property->update(['title_deed_no' => null]);
        $reservation = $this->book($property, 5001);

        $this->actingAs($this->userWithRole(Role::Operations))->get(route('reservations.show', $reservation))->assertOk()
            ->assertSee('Cannot be invoiced yet')->assertSee('Title deed number missing')->assertSee('PF-LL0001-000001')->assertDontSee('Credit and re-issue');

        $this->get(route('dashboard'))->assertOk()->assertSee('Pro formas due to convert');
    }

    public function test_sample_invoices_render_from_the_real_template_without_saving_anything(): void
    {
        $this->actingAs($this->userWithRole(Role::ReadOnly));
        $this->get(route('styleguide.invoices'))->assertOk()->assertSee('Guest tax invoice, VAT-registered landlord');

        foreach (array_keys(SampleDocuments::SAMPLES) as $sample) {
            $response = $this->get(route('styleguide.invoices.sample', $sample))->assertOk()->assertHeader('Content-Type', 'application/pdf');
            $this->assertStringStartsWith('%PDF-', $response->getContent(), $sample);
        }

        $this->get(route('styleguide.invoices.sample', 'nope'))->assertNotFound();
        $this->assertSame(0, Document::count());

        $data = app(SampleDocuments::class)->make('fee-tax-invoice-inclusive');
        $this->assertSame(['323.81', '16.19', '340.00'], [$data['totals']['net'], $data['totals']['vat'], $data['totals']['gross']]);
        $this->assertTrue($data['sample']);
    }
}
