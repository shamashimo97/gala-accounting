<?php

namespace Tests\Feature\Mcp;

use App\Enums\AuditSource;
use App\Models\AuditLog;
use App\Models\BankCycle;
use App\Models\Channel;
use App\Models\CompanyExpense;
use App\Models\Document;
use App\Models\JournalEntry;
use App\Models\McpUpload;
use App\Models\Payout;
use App\Models\Statement;
use App\Models\Supplier;
use Dompdf\Dompdf;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Bank\BuildsBank;
use Tests\TestCase;

/** Phase 8 acceptance: the month's work done entirely through JSON-RPC calls to /mcp. */
class McpEndToEndTest extends TestCase
{
    use BuildsBank;
    use CallsMcp;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpBank();
    }

    private function upload(string $name, string $bytes, string $purpose, ?string $mime = null): array
    {
        return $this->toolOk('upload_file_base64', ['filename' => $name, 'mime' => $mime ?? 'application/octet-stream', 'content_base64' => base64_encode($bytes), 'purpose' => $purpose])['data'];
    }

    private function supplierInvoicePdf(): string
    {
        $pdf = new Dompdf;
        $pdf->loadHtml('<p>Bay Square Offices LLC</p><p>TRN 100400050006003</p><p>Tax Invoice No: BSO-2026-118</p><p>Date: 01/12/2026</p>'
            .'<p>Office rent, December 1,000.00</p><p>VAT 5% AED 50.00</p><p>Total AED 1,050.00</p>');
        $pdf->render();

        return $pdf->output();
    }

    public function test_a_supplier_invoice_goes_from_upload_to_the_ledger(): void
    {
        $this->at('2026-12-11 10:00');
        $this->mcpTokenFor($this->accountant, ['write:documents', 'write:finance']);
        $bytes = $this->supplierInvoicePdf();

        $upload = $this->upload('bso-118.pdf', $bytes, 'supplier_invoice', 'application/pdf');
        $this->assertSame(hash('sha256', $bytes), $upload['sha256']);

        // The same file again is recognised, not stored twice.
        $again = $this->toolOk('upload_file_base64', ['filename' => 'copy.pdf', 'content_base64' => base64_encode($bytes), 'purpose' => 'supplier_invoice']);
        $this->assertSame($upload['upload_id'], $again['data']['upload_id']);
        $this->assertSame(1, McpUpload::where('status', 'received')->count()); // the second call is kept only as a pointer
        $this->assertStringContainsString('already uploaded', $again['summary']);

        $read = $this->toolOk('extract_document', ['upload_id' => $upload['upload_id']])['data'];
        $this->assertSame('text_patterns', $read['method']);
        $this->assertSame('100400050006003', $read['fields']['supplier_trn']['value']);
        $this->assertSame('BSO-2026-118', $read['fields']['invoice_no']['value']);
        $this->assertSame('2026-12-01', $read['fields']['invoice_date']['value']);
        $this->assertSame('1050.00', $read['fields']['gross']['value']);
        $this->assertSame('50.00', $read['fields']['vat']['value']);

        $args = ['upload_id' => $upload['upload_id'], 'supplier_name' => 'Bay Square Offices LLC', 'supplier_emirate' => 'Dubai', 'supplier_trn' => $read['fields']['supplier_trn']['value'],
            'supplier_invoice_no' => $read['fields']['invoice_no']['value'], 'invoice_date' => $read['fields']['invoice_date']['value'],
            'lines' => [['description' => 'Office rent, December', 'account' => '6030', 'vat_treatment' => 'standard_recoverable', 'net' => '1000.00', 'vat' => '50.00']],
            'post' => true, 'idempotency_key' => 'bso-118'];

        $preview = $this->toolOk('book_company_expense_from_upload', $args);
        $this->assertTrue($preview['preview']);
        $this->assertSame(0, CompanyExpense::count(), 'The preview books nothing.');
        $this->assertSame(0, Supplier::where('trn', '100400050006003')->count());

        $done = $this->toolOk('book_company_expense_from_upload', $args + ['confirm_token' => $preview['confirm_token']]);
        $expense = CompanyExpense::sole();
        $this->assertSame('posted', $expense->status);
        $this->assertSame('1050.00', $expense->gross);
        $this->assertSame(1, $expense->attachments()->count());
        $this->assertStringContainsString($expense->ref, $done['summary']);

        $ledger = $this->toolOk('ledger_account', ['account_code' => '6030'])['data'];
        $this->assertSame('1000.00', $this->gl('6030'));
        $this->assertNotEmpty($ledger);

        // The posting is audited as an MCP change by this token.
        $log = AuditLog::where('auditable_type', CompanyExpense::class)->latest('id')->first();
        $this->assertSame(AuditSource::Mcp, $log->source);
        $this->assertSame('Test client', $log->meta['mcp_token']['name']);
    }

    public function test_a_large_file_goes_through_the_signed_upload_url(): void
    {
        $this->mcpTokenFor($this->accountant, ['write:documents']);
        $bytes = "Date,Confirmation Code,Amount\n2026-10-08,HM9001,2006.00\n";

        $start = $this->toolOk('get_upload_url', ['filename' => 'airbnb.csv', 'size' => strlen($bytes), 'purpose' => 'ota_statement'])['data'];
        $this->call('PUT', $start['upload_url'], [], [], [], ['CONTENT_TYPE' => 'text/csv'], $bytes)->assertOk()->assertJsonPath('sha256', hash('sha256', $bytes));
        $this->call('PUT', $start['upload_url'], [], [], [], ['CONTENT_TYPE' => 'text/csv'], $bytes)->assertStatus(409);

        // A tampered signature is refused.
        $this->call('PUT', $start['upload_url'].'x', [], [], [], [], $bytes)->assertStatus(403);

        $this->assertSame('received', $this->toolOk('get_upload', ['upload_id' => $start['upload_id']])['data']['status']);
    }

    public function test_the_month_close_through_the_mcp(): void
    {
        $stays = collect([9001, 9002, 9003])->map(fn ($id) => $this->stay($id));
        $landlords = $stays->map(fn ($r) => $r->property()->landlord);
        $this->mcpTokenFor($this->accountant, ['write:finance', 'write:documents']);

        // 1. Conversion: the preview issues nothing, the confirmed run issues the invoices.
        $this->at('2026-10-19 03:30');
        $preview = $this->toolOk('run_conversion');
        $this->assertTrue($preview['preview']);
        $this->assertCount(3, $preview['data']['converted']);
        $this->assertSame(0, Document::where('type', 'tax_invoice_guest')->count());

        $this->toolOk('run_conversion', ['confirm_token' => $preview['confirm_token']]);
        $this->assertSame(3, Document::where('type', 'tax_invoice_guest')->count());
        $this->assertSame(3, Document::where('type', 'tax_invoice_fee')->count());

        // 2. Airbnb payout file: imported, matched, recorded.
        $csv = "Date,Confirmation Code,Amount,Payout ID\n2026-10-08,HM9001,2006.00,P-1\n2026-10-08,HM9002,2006.00,P-1\n2026-10-08,HM9003,2006.00,P-1\n";
        $file = $this->upload('airbnb-october.csv', $csv, 'ota_statement', 'text/csv');
        $airbnb = Channel::where('code', 'airbnb')->sole();
        $import = $this->toolOk('import_channel_payout_file', ['upload_id' => $file['upload_id'], 'channel_id' => $airbnb->id]);
        $this->assertStringContainsString('3 matched', $import['summary']);
        $recorded = $this->confirmed('record_channel_payouts', ['import_id' => $import['data']['id']]);
        $this->assertSame(3, $recorded['data']['recorded']);

        // 3. Statement for October: finalise (two-step).
        $this->at('2026-11-03 10:00');
        $landlord = $landlords->first();
        $statement = $this->toolOk('get_statement', ['landlord_id' => $landlord->id, 'period' => '2026-10'])['data']['statement'];
        $this->confirmed('finalise_statement', ['statement_id' => $statement['id']]);
        $this->assertSame('final', Statement::find($statement['id'])->status);

        // 4. Payout to the landlord, with the bank proof.
        $proof = $this->upload('transfer.pdf', '%PDF-1.4 transfer '.uniqid(), 'payout_proof', 'application/pdf');
        $available = $this->toolOk('landlord_balance', ['landlord_id' => $landlord->id])['data'];
        $this->assertNotEmpty($available);
        $this->confirmed('record_payout', ['landlord_id' => $landlord->id, 'amount' => '300.00', 'paid_on' => '2026-11-03', 'bank_reference' => 'TRF-881', 'upload_id' => $proof['upload_id']]);
        $payout = Payout::sole();
        $this->assertSame('300.00', $payout->amount);
        $this->assertSame(1, $payout->attachments()->count());

        // 5. The audit pack comes back as a short-lived download link.
        $pack = $this->toolOk('generate_audit_pack', ['from' => '2026-10-01', 'to' => '2026-10-31'])['data'];
        $this->assertGreaterThan(0, $pack['files']);
        $this->get($pack['download_url'])->assertOk()->assertDownload($pack['name']);
    }

    public function test_a_bank_statement_is_reconciled_through_the_mcp(): void
    {
        $stays = collect([9001, 9002, 9003])->map(fn ($id) => $this->stay($id));
        $this->at('2026-10-11 09:00');
        $this->mcpTokenFor($this->accountant, ['write:finance', 'write:documents']);

        $csv = $this->csv('0.00', [['2026-10-07', 'AIRBNB PAYMENTS LUXEMBOURG', 'TT123456', '6018.00']])->getContent();
        $file = $this->upload('enbd-oct.csv', $csv, 'bank_statement', 'text/csv');

        $preview = $this->toolOk('upload_bank_statement', ['account_id' => $this->client->id, 'upload_id' => $file['upload_id']])['data'];
        $this->assertTrue($preview['preview']['can_commit']);
        $this->confirmed('confirm_bank_statement', ['import_id' => $preview['import_id']]);

        $open = $this->toolOk('list_unmatched_lines', ['account_id' => $this->client->id])['data'];
        $this->assertCount(1, $open);
        $this->assertSame(0, JournalEntry::where('stage', 'S4')->count(), 'Nothing is posted before a person confirms.');

        $this->confirmed('confirm_match', ['line_id' => $open[0]['id'], 'use_suggestion' => true]);
        $this->assertSame(3, JournalEntry::posted()->where('book', 'gala')->where('stage', 'S4')->count());
        $this->assertSame('6018.00', $this->gl('1000'));

        $cycle = $this->cycle($this->client, '2026-10', 1);
        $status = $this->toolOk('get_cycle_status', ['cycle_id' => $cycle->id]);
        $this->assertSame(BankCycle::RECONCILED, $cycle->fresh()->status);
        $this->assertStringNotContainsString('AE07 0331 2345 6789 0123 456', json_encode($status), 'IBANs are masked.');
    }
}
