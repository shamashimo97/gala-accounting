<?php

namespace Tests\Feature\Reconciliation;

use App\Enums\DocumentType;
use App\Enums\Role;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\Channel;
use App\Models\Discrepancy;
use App\Models\Document;
use App\Models\JournalEntry;
use App\Models\Landlord;
use App\Models\Reservation;
use App\Models\User;
use App\Services\Documents\CreditNoteService;
use App\Services\Documents\ProFormaService;
use App\Services\Expenses\ExpenseService;
use App\Services\Expenses\SupplierService;
use App\Services\Ledger\MoneyMovements;
use App\Services\Reconciliation\ReconciliationRunner;
use App\Services\Statements\PayoutService;
use App\Services\Vat\VatReturnBuilder;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Documents\BuildsInvoicing;
use Tests\TestCase;
use ZipArchive;

class VatAndAuditPackTest extends TestCase
{
    use BuildsInvoicing, RefreshDatabase;

    private User $accountant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->at('2026-10-01 09:00');
        Storage::fake('local');
        $this->setUpInvoicing();
        $this->accountant = $this->userWithRole(Role::Accountant);
        $this->actingAs($this->accountant);
    }

    private function at(string $dubaiTime): void
    {
        $this->travelTo(CarbonImmutable::parse($dubaiTime, 'Asia/Dubai'));
    }

    private function stay(int $id, string $arrive, string $leave, ?Landlord $landlord = null): Reservation
    {
        $property = $this->unit(landlord: $landlord);
        $property->landlord->update(['bank_name' => 'Emirates NBD', 'bank_account_name' => $property->landlord->legal_name, 'bank_iban' => 'AE070331234567890123456']);
        $reservation = $this->book($property, $id, ['arrivalDate' => $arrive, 'departureDate' => $leave]);
        $this->at($arrive.' 02:30');
        app(ProFormaService::class)->sync($reservation);
        app(MoneyMovements::class)->channelPayoutReceived($reservation->fresh(), Money::fils($reservation->fresh()->expected_payout), $arrive, 'ABNB-'.$id);

        return $reservation->fresh();
    }

    private function expense(array $lines, array $overrides = []): void
    {
        $service = app(ExpenseService::class);
        $service->post($service->saveDraft($overrides + ['supplier_invoice_no' => 'INV-'.uniqid(), 'invoice_date' => '2026-11-10', 'lines' => $lines], null,
            UploadedFile::fake()->createWithContent('supplier-invoice.pdf', '%PDF-1.4 '.uniqid())));
    }

    /** A quarter with fee invoices, a credit note, every kind of purchase, and one stay whose tax point is in the next quarter. */
    private function quarter(): array
    {
        $one = $this->stay(6001, '2026-10-05', '2026-10-09');
        $two = $this->stay(6002, '2026-10-06', '2026-10-09');
        $late = $this->stay(6003, '2026-12-28', '2026-12-31');

        $this->at('2026-10-20 03:00');
        $this->convert();
        $this->at('2026-10-25 10:00');
        app(CreditNoteService::class)->creditAndReissue($two, 'Airbnb resolution: part refund to the guest');

        $this->at('2026-11-10 10:00');
        $suppliers = app(SupplierService::class);
        $local = $suppliers->save(['name' => 'Bay Square Offices LLC', 'country' => 'ae', 'emirate' => 'Dubai', 'trn' => '100 4000 5000 6003']);
        $foreign = $suppliers->save(['name' => 'Cloudware Inc', 'country' => 'US']);
        $this->expense([
            ['description' => 'Office rent', 'account' => '6030', 'vat_treatment' => 'standard_recoverable', 'net' => '1000.00', 'vat' => '50.00'],
            ['description' => 'Client dinner', 'account' => '6010', 'vat_treatment' => 'standard_non_recoverable', 'net' => '400.00', 'vat' => '20.00'],
            ['description' => 'International courier', 'account' => '6000', 'vat_treatment' => 'zero_rated', 'net' => '120.00'],
        ], ['supplier_id' => $local->id]);
        $this->expense([['description' => 'Software subscription', 'account' => '6020', 'vat_treatment' => 'reverse_charge_import_services', 'net' => '200.00']], ['supplier_id' => $foreign->id]);

        $this->at('2027-01-12 03:00');
        $this->convert();

        return [$one, $two, $late];
    }

    /** Fee invoices less fee credit notes dated in the range: [net, vat] in fils. */
    private function feeTotals(string $from, string $to): array
    {
        $sum = fn (DocumentType $type, string $column) => Document::where('type', $type)->whereBetween('issue_date', [$from, $to])->get()->sum(fn (Document $d) => Money::fils($d->$column));

        return [
            $sum(DocumentType::TaxInvoiceFee, 'net') - $sum(DocumentType::CreditNoteFee, 'net'),
            $sum(DocumentType::TaxInvoiceFee, 'vat') - $sum(DocumentType::CreditNoteFee, 'vat'),
        ];
    }

    public function test_the_vat_return_fills_every_box_to_the_fil_and_ties_to_the_ledger(): void
    {
        [, , $late] = $this->quarter();
        $r = app(VatReturnBuilder::class)->build('2026-Q4');

        $this->assertSame(['2026-Q4', '2026-10-01', '2026-12-31', '2027-01-28'], [$r['period'], $r['from'], $r['to'], $r['due']]);

        // Outputs: Gala's own management fee invoices, less the credit note, by date of issue. Guest invoices are the landlords' supplies.
        [$feeNet, $feeVat] = $this->feeTotals('2026-10-01', '2026-12-31');
        $this->assertGreaterThan(0, $feeVat);
        $this->assertSame([Money::decimal($feeNet), Money::decimal($feeVat)], [$r['boxes']['1b']['amount'], $r['boxes']['1b']['vat']]);
        $this->assertSame(3, $r['boxes']['1b']['count']); // two invoices and one credit note
        $this->assertCount(1, array_filter($r['items']['1b'], fn ($i) => $i['credit_note']));
        foreach (['1a', '1c', '1d', '1e', '1f', '1g', '2', '4', '5', '7'] as $box) {
            $this->assertSame(['0.00', '0.00'], [$r['boxes'][$box]['amount'], $r['boxes'][$box]['vat']], "Box {$box}");
        }

        // Inputs. The dinner's VAT is in Box 9 by value but is not recoverable; the foreign subscription is reverse-charged.
        $this->assertSame(['200.00', '10.00'], [$r['boxes']['3']['amount'], $r['boxes']['3']['vat']]);
        $this->assertSame(['1400.00', '50.00'], [$r['boxes']['9']['amount'], $r['boxes']['9']['vat']]);
        $this->assertSame(['200.00', '10.00'], [$r['boxes']['10']['amount'], $r['boxes']['10']['vat']]);
        $this->assertSame(['International courier'], array_column($r['not_reported'], 'description'));

        $this->assertSame([Money::decimal($feeNet + 20000), Money::decimal($feeVat + 1000)], [$r['totals']['8']['amount'], $r['totals']['8']['vat']]);
        $this->assertSame(['1600.00', '60.00'], [$r['totals']['11']['amount'], $r['totals']['11']['vat']]);
        $this->assertSame([Money::decimal($feeVat + 1000), '60.00', Money::decimal($feeVat + 1000 - 6000)], [$r['totals']['12']['vat'], $r['totals']['13']['vat'], $r['totals']['14']['vat']]);

        // Every figure ties to the ledger.
        $this->assertTrue($r['ok']);
        $this->assertSame(['box1', 'box3', 'box9', 'box10', 'box14', 'serials', 'tax_codes'], array_column($r['tie_out'], 'key'));
        foreach ($r['tie_out'] as $tie) {
            $this->assertTrue($tie['ok'], $tie['label'].': '.implode(' ', $tie['problems']));
            $this->assertSame($tie['return'], $tie['ledger'], $tie['label']);
        }

        // The stay of 28 Dec was invoiced in January, and so was the replacement invoice of the credited stay:
        // their VAT belongs to the next quarter, and both returns say so.
        $this->assertSame([[6002, 'out', '2027-Q1'], [$late->hostaway_reservation_id, 'out', '2027-Q1']], array_map(fn ($i) => [$i['hostaway_reservation_id'], $i['direction'], $i['tax_period']], $r['cross_quarter']));
        $next = app(VatReturnBuilder::class)->build('2027-Q1');
        [$nextNet, $nextVat] = $this->feeTotals('2027-01-01', '2027-03-31');
        $this->assertSame([Money::decimal($nextNet), Money::decimal($nextVat), 2], [$next['boxes']['1b']['amount'], $next['boxes']['1b']['vat'], $next['boxes']['1b']['count']]);
        $this->assertGreaterThan(0, $nextVat);
        $this->assertSame([[6002, 'in', '2026-Q4'], [$late->hostaway_reservation_id, 'in', '2026-Q4']], array_map(fn ($i) => [$i['hostaway_reservation_id'], $i['direction'], $i['stay_period']], $next['cross_quarter']));
        $this->assertTrue($next['ok']);

        // OTA commissions stay off the return until the tax agent decides, and the return says so.
        $this->assertSame(['Airbnb'], array_column($r['warnings'], 'channel'));
        $this->assertGreaterThan(0, Money::fils($r['warnings'][0]['amount']));
        Channel::where('code', 'airbnb')->update(['commission_vat_treatment' => 'none']);
        $this->assertSame([], app(VatReturnBuilder::class)->build('2026-Q4')['warnings']);

        // Quarters follow the stagger the FTA assigned.
        $this->assertSame('2026-Q4', app(VatReturnBuilder::class)->periodFor('2026-11-15'));
    }

    public function test_the_vat_screens_drill_down_and_export_and_a_broken_tie_out_is_caught(): void
    {
        $this->quarter();
        $this->at('2027-01-13 09:00');

        $this->get(route('vat.index'))->assertOk()->assertSee('Current quarter 2027-Q1')->assertSee('Returns to file');
        $this->get(route('vat.gala', '2026-Q4'))->assertOk()
            ->assertSee('Standard rated supplies in Dubai')->assertSee('Every figure ties to the ledger')
            ->assertSee('host commissions of')->assertSee('reported in 2027-Q1')->assertSee('28 Jan 2027');
        $this->get(route('vat.gala.box', ['2026-Q4', '9']))->assertOk()->assertSee('Office rent')->assertSee('Client dinner')->assertSee('is not recoverable')->assertDontSee('International courier');
        $this->get(route('vat.gala.box', ['2026-Q4', 'not-reported']))->assertOk()->assertSee('International courier');
        $this->get(route('vat.gala.box', ['2026-Q4', '99']))->assertNotFound();
        $this->get('/vat/gala/2026-13')->assertNotFound();

        $csv = $this->get(route('vat.gala.export', '2026-Q4'))->assertOk()->assertHeader('content-disposition', 'attachment; filename="vat201-2026-Q4.csv"')->getContent();
        $this->assertStringContainsString('"9","Standard rated expenses","1400.00","50.00","0.00"', $csv);
        $json = $this->get(route('vat.gala.export', ['2026-Q4', 'format' => 'json']))->assertOk()->json();
        $this->assertSame(['60.00', true], [$json['totals']['13']['vat'], $json['ok']]);
        $this->assertArrayNotHasKey('items', $json);

        // Every role can read the return; the nightly check stays quiet while it ties.
        $this->actingAs($this->userWithRole(Role::ReadOnly))->get(route('vat.gala', '2026-Q4'))->assertOk();
        $this->actingAs($this->accountant);
        $run = app(ReconciliationRunner::class)->run();
        $this->assertSame('ok', $run->results['vat']['status']);

        // Someone posts output VAT straight into the database, with no invoice behind it.
        $entry = JournalEntry::where('book', Account::GALA)->posted()->whereDate('entry_date', '<=', '2026-12-31')->latest('id')->first();
        DB::table('journal_lines')->insert([
            ['journal_entry_id' => $entry->id, 'account_id' => Account::of('gala', '1900')->id, 'landlord_id' => null, 'debit' => '25.00', 'credit' => '0.00'],
            ['journal_entry_id' => $entry->id, 'account_id' => Account::of('gala', '2200')->id, 'landlord_id' => null, 'debit' => '0.00', 'credit' => '25.00'],
        ]);

        $r = app(VatReturnBuilder::class)->build('2026-Q4');
        $this->assertFalse($r['ok']);
        $this->assertFalse(collect($r['tie_out'])->firstWhere('key', 'box1')['ok']);
        $this->get(route('vat.gala', '2026-Q4'))->assertOk()->assertSee('does not tie to the ledger');

        $run = app(ReconciliationRunner::class)->run();
        $this->assertSame('problems', $run->results['vat']['status']);
        $raised = Discrepancy::active()->where('type', 'vat_tie_out')->get();
        $this->assertNotEmpty($raised);
        $this->assertSame(['high'], $raised->pluck('severity')->unique()->all());
    }

    public function test_the_audit_pack_holds_every_document_register_journal_and_proof_with_a_manifest(): void
    {
        [$one, $two] = $this->quarter();
        $landlord = $one->property()->landlord;
        $this->at('2026-11-20 10:00');
        // Dated before the test clock was moved on, so paid on a date that is already past.
        $payout = app(PayoutService::class)->record($landlord, ['amount' => '500.00', 'paid_on' => '2026-11-20', 'bank_reference' => 'TRF-500'],
            UploadedFile::fake()->createWithContent('transfer.pdf', '%PDF-1.4 proof of transfer'));
        app(ReconciliationRunner::class)->run($this->accountant);

        $open = function ($response): array {
            $response->assertOk();
            $zip = new ZipArchive;
            $this->assertTrue($zip->open($response->getFile()->getPathname()));
            $files = [];
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $files[$zip->getNameIndex($i)] = $zip->getFromIndex($i);
            }
            $zip->close();

            return $files;
        };

        $files = $open($this->post(route('audit-pack.export'), ['from' => '2026-10-01', 'to' => '2026-12-31']));
        $names = array_keys($files);

        // Every tax invoice and credit note of the range, byte for byte as issued; nothing from outside it.
        $issued = Document::tax()->whereBetween('issue_date', ['2026-10-01', '2026-12-31'])->get();
        $this->assertGreaterThanOrEqual(6, $issued->count());
        foreach ($issued as $document) {
            $this->assertSame(Storage::disk('documents')->get($document->pdf_path), $files["documents/{$document->series}/{$document->serial}.pdf"] ?? null, $document->serial);
            $this->assertStringContainsString('"'.$document->serial.'"', $files["registers/{$document->series}.csv"]);
            $this->assertStringContainsString($document->pdf_hash, $files["registers/{$document->series}.csv"]);
        }
        $january = Document::tax()->where('issue_date', '>', '2026-12-31')->first();
        $this->assertNotNull($january);
        $this->assertArrayNotHasKey("documents/{$january->series}/{$january->serial}.pdf", $files);
        $this->assertCount($issued->count(), preg_grep('#^documents/.+\.pdf$#', $names));
        $this->assertStringContainsString('GG-2026-000001', $files['registers/gala-master-register.csv']);
        $this->assertStringContainsString('GG-CN-2026-000001', $files['registers/gala-master-register.csv']);

        // Journals, trial balances, VAT, statements, payout proofs, expenses, reconciliation.
        foreach (['journals/gala-guests.csv', "journals/{$landlord->code}.csv", 'trial-balance/gala-guests.csv', "trial-balance/{$landlord->code}.csv",
            'vat/vat201-2026-Q4.csv', 'vat/vat201-2026-Q4-lines.csv', 'vat/vat201-2026-Q4-tie-out.csv', 'statements/statements.csv', 'payout-proofs/payouts.csv',
            'expense-attachments/expenses.csv', 'reconciliation/discrepancies.csv', 'reconciliation/latest-run.csv', 'README.txt', 'manifest.csv'] as $expected) {
            $this->assertArrayHasKey($expected, $files);
        }
        $this->assertArrayNotHasKey('vat/vat201-2027-Q1.csv', $files);
        $this->assertStringContainsString('"Balanced"', $files['trial-balance/gala-guests.csv']);
        $this->assertStringNotContainsString('DOES NOT BALANCE', implode('', array_intersect_key($files, array_flip(preg_grep('#^trial-balance/#', $names)))));
        $this->assertStringContainsString('"S3b"', $files['journals/gala-guests.csv']);
        $this->assertStringContainsString('"'.$payout->ref.'"', $files['payout-proofs/payouts.csv']);
        $this->assertContains('%PDF-1.4 proof of transfer', array_intersect_key($files, array_flip(preg_grep('#^payout-proofs/'.$payout->ref.'_#', $names))));
        $this->assertCount(2, preg_grep('#^expense-attachments/.+supplier-invoice\.pdf$#', $names));
        $this->assertStringContainsString('"Office rent"', $files['expense-attachments/expenses.csv']);
        $this->assertStringContainsString('"'.$landlord->code.'","2026-10"', $files['statements/statements.csv']);
        $this->assertStringContainsString('"Serial audit","ok"', $files['reconciliation/latest-run.csv']);
        $this->assertStringContainsString('Files that should be here but could not be found:'."\r\n".'None.', $files['README.txt']);

        // The manifest lists every other file with its true hash.
        $manifest = array_map('str_getcsv', array_filter(explode("\r\n", substr($files['manifest.csv'], 3))));
        $this->assertSame(['File', 'Bytes', 'SHA-256'], array_shift($manifest));
        $this->assertEqualsCanonicalizing(array_values(array_diff($names, ['manifest.csv'])), array_column($manifest, 0));
        foreach ($manifest as [$file, $bytes, $hash]) {
            $this->assertSame([strlen($files[$file]), hash('sha256', $files[$file])], [(int) $bytes, $hash], $file);
        }

        // The download is in the audit log, and the pack is not left on the server's public side.
        $log = AuditLog::where('event', 'audit_pack.exported')->latest('id')->first();
        $this->assertSame(['2026-10-01', '2026-12-31', null], [$log->meta['from'], $log->meta['to'], $log->meta['landlord_id']]);
        $this->assertSame($this->accountant->id, $log->user_id);

        // One landlord's pack: that landlord's documents and books only, and none of Gala Guests' own VAT or expenses.
        $other = $two->property()->landlord;
        $files = $open($this->post(route('audit-pack.export'), ['from' => '2026-10-01', 'to' => '2026-12-31', 'landlord_id' => $landlord->id]));
        $names = array_keys($files);
        $mine = $issued->where('landlord_id', $landlord->id);
        $this->assertCount($mine->count(), preg_grep('#^documents/.+\.pdf$#', $names));
        $this->assertNotEmpty($mine);
        $this->assertArrayHasKey("journals/{$landlord->code}.csv", $files);
        $this->assertArrayNotHasKey("journals/{$other->code}.csv", $files);
        $this->assertSame([], preg_grep('#^(vat|expense-attachments)/#', $names));
        $this->assertArrayNotHasKey('trial-balance/gala-guests.csv', $files);
        $this->assertStringNotContainsString($other->code, $files['journals/gala-guests.csv']);

        // A missing file is named, not silently skipped.
        Storage::disk('documents')->delete($mine->first()->pdf_path);
        $files = $open($this->post(route('audit-pack.export'), ['from' => '2026-10-01', 'to' => '2026-12-31', 'landlord_id' => $landlord->id]));
        $this->assertStringContainsString("{$mine->first()->serial}: PDF file is missing", $files['README.txt']);

        $this->post(route('audit-pack.export'), ['from' => '2026-12-31', 'to' => '2026-10-01'])->assertSessionHasErrors('to');
    }
}
