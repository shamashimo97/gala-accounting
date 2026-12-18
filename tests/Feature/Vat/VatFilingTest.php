<?php

namespace Tests\Feature\Vat;

use App\Enums\DocumentType;
use App\Enums\Role;
use App\Exceptions\PeriodLockedException;
use App\Mail\LandlordVatPackMail;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\Document;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\Landlord;
use App\Models\PeriodLock;
use App\Models\Reservation;
use App\Models\Supplier;
use App\Models\User;
use App\Models\VatReturn;
use App\Services\Documents\CreditNoteService;
use App\Services\Documents\ProFormaService;
use App\Services\Expenses\ExpenseService;
use App\Services\Expenses\SupplierService;
use App\Services\Ledger\JournalPairService;
use App\Services\Ledger\LedgerReports;
use App\Services\PeriodLocks;
use App\Services\Settings;
use App\Services\Vat\FafGenerator;
use App\Services\Vat\FafValidator;
use App\Services\Vat\LandlordVatPack;
use App\Services\Vat\VatAccountantReview;
use App\Services\Vat\VatFilingService;
use App\Services\Vat\VatMonitor;
use App\Services\Vat\VatReturnBuilder;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Documents\BuildsInvoicing;
use Tests\TestCase;
use ZipArchive;

/**
 * Spec 05 §10. The fixture quarter (2026-Q4):
 *   - 40 fee documents: 36 invoices, 2 credit notes and the 2 invoices re-issued after them;
 *   - 15 company expenses: 9 standard recoverable, 3 not recoverable, 2 reverse-charge foreign software, 1 zero-rated;
 *   - 1 stay of 28 Dec whose invoice is issued in January (crosses the quarter);
 *   - 1 VAT-registered landlord with 2 of the stays.
 *
 * By hand. A stay is 2,000 accommodation + 300 cleaning + 60 Tourism Dirham = 2,360, OTA commission 354, fee 20%
 * of revenue less OTA, cleaning and government fees, plus 5% VAT.
 *   Unregistered landlord: basis 2,360 − 354 − 300 − 60 = 1,646.00 → fee 329.20, VAT 16.46.
 *   Registered landlord: guest prices include VAT, so 2,300 / 1.05 = 2,190.48 net (1,904.77 + 285.71), VAT 109.52;
 *     basis 2,250.48 − 354 − 285.71 − 60 = 1,550.77 → fee 310.15, VAT 15.51.
 *   Box 1b: 34 × 329.20 + 2 × 310.15 = 11,813.10; VAT 34 × 16.46 + 2 × 15.51 = 590.66 (credit notes and re-issues cancel).
 *   Box 9: 9 × 1,000 + 3 × 400 = 10,200.00; recoverable VAT 9 × 50 = 450.00 (3 × 20 blocked).
 *   Boxes 3 and 10: 2 × 200 = 400.00; VAT 20.00 each.
 *   Box 12: 590.66 + 20.00 = 610.66. Box 13: 450.00 + 20.00 = 470.00. Box 14: 140.66.
 */
class VatFilingTest extends TestCase
{
    use BuildsInvoicing, RefreshDatabase;

    private User $accountant;

    private Landlord $owner;      // not VAT-registered, 34 stays

    private Landlord $registered; // VAT-registered, 2 stays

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

    /** The accountant confirms every box that carries a figure, then signs off. */
    private function signOff(VatReturn $return): VatReturn
    {
        $filing = app(VatFilingService::class);
        $review = app(VatAccountantReview::class);
        $figures = $filing->figures($return);
        $open = $review->outstanding($return, $figures);
        if ($open !== []) {
            $review->confirm($return, $figures, $open, [], $this->accountant);
        }

        return $filing->markReviewed($return, $this->accountant);
    }

    private function pdf(string $name = 'acknowledgment.pdf'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, '%PDF-1.4 '.$name.' '.uniqid());
    }

    private function stay($property, int $id, string $arrive): Reservation
    {
        $this->at($arrive.' 02:30');
        $reservation = $this->book($property, $id, ['arrivalDate' => $arrive, 'departureDate' => CarbonImmutable::parse($arrive)->addDay()->toDateString()]);
        app(ProFormaService::class)->sync($reservation);

        return $reservation->fresh();
    }

    private function fixtureQuarter(): void
    {
        $a = $this->unit();
        $b = $this->unit(registered: true);
        [$this->owner, $this->registered] = [$a->landlord, $b->landlord];

        $stays = [];
        for ($i = 0; $i < 34; $i++) {
            $stays[] = $this->stay($a, 7000 + $i, CarbonImmutable::parse('2026-10-01')->addDays($i)->toDateString());
        }
        $this->stay($b, 7100, '2026-10-10');
        $this->stay($b, 7101, '2026-10-20');

        $this->at('2026-11-20 03:00');
        $this->convert();

        // Two credit notes; the corrected invoices are re-issued by the next conversion run.
        $this->at('2026-11-22 10:00');
        app(CreditNoteService::class)->creditAndReissue($stays[0], 'Guest name corrected at the landlord\'s request');
        app(CreditNoteService::class)->creditAndReissue($stays[1], 'Guest name corrected at the landlord\'s request');
        $this->at('2026-11-23 03:00');
        $this->convert();

        // Fifteen company expenses.
        $this->at('2026-11-24 10:00');
        $suppliers = app(SupplierService::class);
        $local = $suppliers->save(['name' => 'Bay Square Offices LLC', 'country' => 'ae', 'emirate' => 'Dubai', 'trn' => '100 4000 5000 6003']);
        $foreign = $suppliers->save(['name' => 'Cloudware, Inc', 'country' => 'US']);
        $post = function (Supplier $supplier, array $line) {
            $service = app(ExpenseService::class);
            $service->post($service->saveDraft(['supplier_id' => $supplier->id, 'supplier_invoice_no' => 'INV-'.uniqid(), 'invoice_date' => '2026-11-10', 'lines' => [$line]],
                null, $this->pdf('supplier-invoice.pdf')));
        };
        for ($i = 0; $i < 9; $i++) {
            $post($local, ['description' => 'Office rent, part '.($i + 1), 'account' => '6030', 'vat_treatment' => 'standard_recoverable', 'net' => '1000.00', 'vat' => '50.00']);
        }
        for ($i = 0; $i < 3; $i++) {
            $post($local, ['description' => 'Client dinner '.($i + 1), 'account' => '6010', 'vat_treatment' => 'standard_non_recoverable', 'net' => '400.00', 'vat' => '20.00']);
        }
        for ($i = 0; $i < 2; $i++) {
            $post($foreign, ['description' => 'Software subscription '.($i + 1), 'account' => '6020', 'vat_treatment' => 'reverse_charge_import_services', 'net' => '200.00']);
        }
        $post($local, ['description' => 'International courier', 'account' => '6000', 'vat_treatment' => 'zero_rated', 'net' => '120.00']);

        // One stay at the very end of the quarter: invoiced in January.
        $this->stay($a, 7200, '2026-12-28');
        $this->at('2027-01-11 03:00');
        $this->convert();
    }

    private function gala(string $period = '2026-Q4'): VatReturn
    {
        return app(VatFilingService::class)->record($period);
    }

    private function assertRefused(callable $attempt, string $contains): void
    {
        try {
            $attempt();
            $this->fail("Allowed, expected a refusal containing: {$contains}");
        } catch (ValidationException $e) {
            $this->assertStringContainsString($contains, implode(' ', array_merge(...array_values($e->errors()))));
        }
    }

    // ---- Acceptance: the fixture quarter --------------------------------------------------------

    public function test_the_fixture_quarter_matches_hand_calculated_boxes_ties_out_and_feeds_a_valid_audit_file(): void
    {
        $this->fixtureQuarter();
        $r = app(VatReturnBuilder::class)->build('2026-Q4');

        $this->assertSame(40, Document::whereIn('type', [DocumentType::TaxInvoiceFee, DocumentType::CreditNoteFee])->whereBetween('issue_date', ['2026-10-01', '2026-12-31'])->count());
        $this->assertSame(2, Document::where('type', DocumentType::CreditNoteFee)->count());

        $box = fn (string $b) => [$r['boxes'][$b]['amount'], $r['boxes'][$b]['vat']];
        $this->assertSame(['11813.10', '590.66'], $box('1b'));
        $this->assertSame(['400.00', '20.00'], $box('3'));
        $this->assertSame(['10200.00', '450.00'], $box('9'));
        $this->assertSame(['400.00', '20.00'], $box('10'));
        $this->assertSame(['610.66', '470.00', '140.66'], [$r['totals']['12']['vat'], $r['totals']['13']['vat'], $r['totals']['14']['vat']]);
        $this->assertSame(['12213.10', '10600.00'], [$r['totals']['8']['amount'], $r['totals']['11']['amount']]);
        $this->assertSame(40, $r['boxes']['1b']['count']);

        $this->assertTrue($r['ok']);
        foreach ($r['tie_out'] as $tie) {
            $this->assertTrue($tie['ok'], $tie['label']);
        }
        $this->assertSame([7200], array_column($r['cross_quarter'], 'hostaway_reservation_id'));

        // The audit file validates, and its standard-rated totals are Boxes 1b and 9.
        $faf = app(FafGenerator::class)->generate('2026-10-01', '2026-12-31');
        $check = app(FafValidator::class)->validate($faf['content']);
        $this->assertSame([], $check['problems']);
        $this->assertTrue($check['ok']);
        $this->assertSame('FAF_GalaGuests_20261001_20261231.csv', $faf['name']);
        $this->assertSame(['value' => '11813.10', 'vat' => '590.66'], $check['totals']['Supply Listing']['by_code']['SR']);
        $this->assertSame('10200.00', $check['totals']['Purchase Listing']['by_code']['SR']['value']);
        $this->assertSame(['value' => '400.00', 'vat' => '20.00'], $check['totals']['Purchase Listing']['by_code']['RC']);
        $this->assertSame(['value' => '120.00', 'vat' => '0.00'], $check['totals']['Purchase Listing']['by_code']['ZR']);
        $this->assertSame([1, 15, 1, 40, 1, 1], array_values(array_slice($check['tables'], 0, 6, true)) === [] ? [] : [
            $check['tables']['Company Information'], $check['tables']['Purchase Listing'], $check['tables']['Purchase Listing Total'],
            $check['tables']['Supply Listing'], $check['tables']['Supply Listing Total'], $check['tables']['GL Total'],
        ]);
        $this->assertSame($check['totals']['General Ledger']['TotalDebit'], $check['totals']['General Ledger']['TotalCredit']);

        // Names and TRNs only: no landlord or guest contact details, and commas inside text are semicolons.
        foreach ($this->secrets as $secret) {
            $this->assertStringNotContainsString($secret, $faf['content']);
        }
        $this->assertStringContainsString('Cloudware; Inc,US,', $faf['content']);
        $this->assertStringContainsString($this->owner->legal_name, $faf['content']);

        // The registered landlord's return: his guest invoices as outputs, Gala's fee VAT as his input.
        $mine = app(VatReturnBuilder::class)->buildForLandlord($this->registered, '2026-Q4');
        $this->assertSame(['4380.96', '219.04'], [$mine['boxes']['1b']['amount'], $mine['boxes']['1b']['vat']]);
        $this->assertSame(['620.30', '31.02'], [$mine['boxes']['9']['amount'], $mine['boxes']['9']['vat']]);
        $this->assertSame(['219.04', '31.02', '188.02'], [$mine['totals']['12']['vat'], $mine['totals']['13']['vat'], $mine['totals']['14']['vat']]);
        $this->assertSame(['120.00'], [Money::decimal(array_sum(array_map(fn ($i) => Money::fils($i['amount']), $mine['not_reported'])))]); // Tourism Dirham, outside the scope of VAT
        $this->assertTrue($mine['ok'], json_encode($mine['tie_out']));

        // His VAT pack shows the same, with a copy of every invoice.
        $pack = app(LandlordVatPack::class)->build($this->registered, '2026-Q4');
        $zip = new ZipArchive;
        $this->assertTrue($zip->open(Storage::disk('local')->path($pack['path'])));
        $this->assertStringStartsWith('%PDF', $zip->getFromName('vat-summary-2026-Q4.pdf'));
        $this->assertStringContainsString('"1b","Standard rated supplies in Dubai","4380.96","219.04","0.00"', $zip->getFromName('vat-summary-2026-Q4.csv'));
        $this->assertStringContainsString('"9","Standard rated expenses","620.30","31.02","0.00"', $zip->getFromName('vat-summary-2026-Q4.csv'));
        $this->assertSame(2, substr_count($zip->getFromName('vat-lines-2026-Q4.csv'), '"P-SR"'));
        $zip->close();
        $this->assertCount(2, preg_grep('#^guest-invoices/.+\.pdf$#', $pack['files']));
        $this->assertCount(2, preg_grep('#^management-fee-invoices/.+\.pdf$#', $pack['files']));
        $this->assertSame([], $pack['missing']);

        // The landlord's own audit file validates too; an unregistered landlord has none.
        $landlordFaf = app(FafGenerator::class)->generate('2026-10-01', '2026-12-31', $this->registered);
        $landlordCheck = app(FafValidator::class)->validate($landlordFaf['content']);
        $this->assertSame([], $landlordCheck['problems']);
        $this->assertSame(['value' => '4380.96', 'vat' => '219.04'], $landlordCheck['totals']['Supply Listing']['by_code']['SR']);
        $this->assertSame(['value' => '620.30', 'vat' => '31.02'], $landlordCheck['totals']['Purchase Listing']['by_code']['SR']);
        $this->assertRefused(fn () => app(FafGenerator::class)->generate('2026-10-01', '2026-12-31', $this->owner), 'not VAT-registered');
        $this->assertRefused(fn () => app(LandlordVatPack::class)->build($this->owner, '2026-Q4'), 'not registered');
    }

    // ---- The filing workflow --------------------------------------------------------------------

    public function test_a_return_goes_from_draft_to_paid_and_filing_locks_the_quarter(): void
    {
        $this->fixtureQuarter();
        $filing = app(VatFilingService::class);
        $reports = app(LedgerReports::class);
        $return = $this->gala();
        $this->assertSame(['draft', '2026-10-01', '2026-12-31', '2027-01-28'], [$return->status, $return->from_date->format('Y-m-d'), $return->to_date->format('Y-m-d'), $return->due_date->format('Y-m-d')]);

        // Ready to file needs a review first.
        $this->at('2027-01-15 10:00');
        $this->assertRefused(fn () => $filing->markReady($return, $this->accountant), 'reviewed first');
        // The accountant signs off only once every box with a figure is confirmed, and with the declaration ticked.
        $this->post(route('vat.returns.advance', [$return, 'review']), ['declaration' => '1'])->assertSessionHasErrors(['confirm']);
        $this->post(route('vat.returns.confirm', $return), ['boxes' => ['1b', '3', '9', '10'], 'box_notes' => ['9' => 'Three blocked-VAT lines checked: entertainment.']])->assertSessionHasNoErrors();
        $this->post(route('vat.returns.advance', [$return, 'review']))->assertSessionHasErrors(['declaration']);
        $this->post(route('vat.returns.advance', [$return, 'review']), ['declaration' => '1', 'review_note' => 'Q4 checked line by line.'])->assertSessionHasNoErrors();
        $this->assertSame(['reviewed', $this->accountant->id, 'Q4 checked line by line.'], [$return->refresh()->status, $return->reviewed_by, $return->review_note]);

        // An adjustment needs a note and a supporting file, posts to the ledger, and sends the return back to draft.
        $adjustment = ['box' => '9', 'vat' => '-5.00', 'reason_type' => 'input_apportionment', 'correction_route' => 'not_a_correction', 'contra_account' => '6030',
            'note' => 'Annual wash-up of input tax on the office rent'];
        $this->assertRefused(fn () => $filing->addAdjustment($return, $adjustment, null, $this->accountant), 'Attach the document');
        $this->assertRefused(fn () => $filing->addAdjustment($return, ['note' => ''] + $adjustment, $this->pdf(), $this->accountant), 'Say what this adjustment is');
        $this->assertRefused(fn () => $filing->addAdjustment($return, ['box' => '4'] + $adjustment, $this->pdf(), $this->accountant), 'has an Adjustment column');
        $this->assertRefused(fn () => $filing->addAdjustment($return, ['contra_account' => '2300'] + $adjustment, $this->pdf(), $this->accountant), 'not a VAT account');
        $this->assertRefused(fn () => $filing->addAdjustment($return, ['reason_type' => 'prior_period_error'] + $adjustment, $this->pdf(), $this->accountant), 'names that period');

        $this->post(route('vat.adjustments.store', $return), $adjustment + ['file' => $this->pdf('wash-up.pdf')])->assertSessionHasNoErrors();
        $added = $return->adjustments()->sole();
        $this->assertSame(['VATA', '2027-01-15'], [$added->journalEntry->stage, $added->journalEntry->entry_date->format('Y-m-d')]);
        $this->assertSame(1, $added->attachments()->count());
        $this->assertSame('draft', $return->refresh()->status);

        $r = app(VatReturnBuilder::class)->build('2026-Q4');
        $this->assertSame(['450.00', '-5.00'], [$r['boxes']['9']['vat'], $r['boxes']['9']['adjustment']]);
        $this->assertSame(['465.00', '145.66'], [$r['totals']['13']['vat'], $r['totals']['14']['vat']]);
        $this->assertTrue($r['ok'], json_encode($r['tie_out']));
        $this->assertTrue(app(VatReturnBuilder::class)->build('2027-Q1')['ok']); // the adjustment's journal is dated in January but belongs to Q4

        $this->delete(route('vat.adjustments.destroy', $added), ['removal_reason' => 'Entered on the wrong box'])->assertSessionHasNoErrors();
        $r = app(VatReturnBuilder::class)->build('2026-Q4');
        $this->assertSame(['0.00', '140.66', true], [$r['boxes']['9']['adjustment'], $r['totals']['14']['vat'], $r['ok']]);
        $this->assertNotNull($added->journalEntry->fresh()->reversal);

        // Ready: reviewed, period ended, tie-out passes.
        $this->signOff($return);
        $this->post(route('vat.returns.advance', [$return, 'ready']))->assertSessionHasNoErrors();
        $this->assertSame('ready_to_file', $return->refresh()->status);
        $this->get(route('vat.gala.file', '2026-Q4'))->assertOk()->assertSee('You submit, and you pay')->assertSee('data-copy="11813.10"', false)->assertSee('data-copy="590.66"', false);

        // Something is posted in the quarter after "ready": filing is refused and the return is back in draft.
        $service = app(ExpenseService::class);
        $late = $service->post($service->saveDraft(['supplier_id' => Supplier::where('country', 'AE')->first()->id, 'supplier_invoice_no' => 'LATE-1', 'invoice_date' => '2026-12-30',
            'lines' => [['description' => 'Late invoice', 'account' => '6030', 'vat_treatment' => 'standard_recoverable', 'net' => '100.00', 'vat' => '5.00']]], null, $this->pdf('late.pdf')));
        $this->get(route('vat.gala', '2026-Q4'))->assertOk()->assertSee('The figures changed after this return was marked ready');
        $file = ['fta_reference' => 'FTA-230011445', 'filed_on' => '2027-01-20'];
        $this->at('2027-01-20 11:00');
        $this->assertRefused(fn () => $filing->recordFiling($return, $file, $this->pdf(), $this->accountant), 'figures changed');
        $this->assertSame('draft', $return->refresh()->status);
        $this->signOff($return);
        $filing->markReady($return, $this->accountant);

        // Filing needs the FTA reference and the acknowledgment.
        $this->assertRefused(fn () => $filing->recordFiling($return, $file, null, $this->accountant), 'Upload the FTA acknowledgment');
        $this->assertRefused(fn () => $filing->recordFiling($return, ['fta_reference' => ''] + $file, $this->pdf(), $this->accountant), 'FTA submission reference');
        $this->assertRefused(fn () => $filing->recordFiling($return, ['refund_requested' => '1'] + $file, $this->pdf(), $this->accountant), 'excess recoverable');
        $this->assertSame('ready_to_file', $return->refresh()->status);

        $this->post(route('vat.returns.advance', [$return, 'filed']), $file + ['acknowledgment' => $this->pdf()])->assertSessionHasNoErrors();
        $return->refresh();
        $this->assertSame(['filed', 'FTA-230011445', '2027-01-20', '135.66', $this->accountant->id], [$return->status, $return->fta_reference, $return->filed_on->format('Y-m-d'), $return->payable, $return->filed_by]);

        // The closing entry moves the quarter's output and input VAT into VAT Control.
        $closing = $return->closingEntry;
        $this->assertSame(['VATC', '2027-01-20'], [$closing->stage, $closing->entry_date->format('Y-m-d')]);
        $this->assertSame(['2200 Dr 590.66', '2210 Dr 20.00', '1300 Cr 455.00', '1310 Cr 20.00', '2300 Cr 135.66'],
            $closing->lines->map(fn (JournalLine $l) => $l->account->code.' '.((float) $l->debit > 0 ? 'Dr '.$l->debit : 'Cr '.$l->credit))->all());
        $this->assertSame(-13566, $reports->balance('gala', '2300'));
        $this->assertSame(-1646, $reports->balance('gala', '2200')); // only January's invoice is left in output VAT
        $this->assertSame([0, 0, 0], [$reports->balance('gala', '2210'), $reports->balance('gala', '1300'), $reports->balance('gala', '1310')]);

        // What was filed is frozen: vat201.json and the PDF, with their hashes.
        $payload = json_decode(Storage::disk('local')->get($return->payload_path), true);
        $this->assertSame(['gala.vat201.v1', '2026-Q4', '590.66', '135.66', 'FTA-230011445'],
            [$payload['schema'], $payload['period'], $payload['boxes']['1b']['vat'], $payload['totals']['14']['vat'], $payload['filing']['fta_reference']]);
        $this->assertSame(hash('sha256', Storage::disk('local')->get($return->payload_path)), $return->payload_sha256);
        $this->assertStringStartsWith('%PDF', Storage::disk('local')->get($return->pdf_path));
        $this->get(route('vat.returns.download', [$return, 'json']))->assertOk();
        $this->get(route('vat.returns.download', [$return, 'pdf']))->assertOk();
        $this->get(route('vat.returns.download', [$return, 'acknowledgment']))->assertOk();
        $this->assertSame(1, AuditLog::where('event', 'vat_return.filed')->count());

        // [RULE] Filing a quarter locks it.
        foreach (['2026-10', '2026-11', '2026-12'] as $month) {
            $this->assertTrue(app(PeriodLocks::class)->isPeriodLocked($month), $month);
        }
        $this->assertFalse(app(PeriodLocks::class)->isPeriodLocked('2027-01'));
        try {
            app(JournalPairService::class)->postGala('2026-12-15', 'EXP', 'Straight into a filed quarter', [
                JournalPairService::dr('6030', 10000), JournalPairService::cr('2400', 10000),
            ]);
            $this->fail('A journal was posted into a filed quarter.');
        } catch (PeriodLockedException $e) {
            $this->assertStringContainsString('locked', $e->getMessage());
        }

        // A supplier invoice dated in the filed quarter that turns up later is posted on the day it is entered:
        // it lands in the next return, and what was filed does not move.
        $after = $service->post($service->saveDraft(['supplier_id' => Supplier::where('country', 'AE')->first()->id, 'supplier_invoice_no' => 'LATE-2', 'invoice_date' => '2026-12-15',
            'lines' => [['description' => 'After filing', 'account' => '6030', 'vat_treatment' => 'standard_recoverable', 'net' => '100.00', 'vat' => '5.00']]], null, $this->pdf('late2.pdf')));
        $this->assertSame('2027-01-20', $after->fresh()->posted_on->format('Y-m-d'));
        $this->assertSame('135.66', app(VatReturnBuilder::class)->build('2026-Q4')['totals']['14']['vat']);
        $this->assertSame('5.00', app(VatReturnBuilder::class)->build('2027-Q1')['boxes']['9']['vat']);

        // A filed return is never reopened or adjusted, and both quarters still tie after the closing entry.
        $this->assertRefused(fn () => $filing->reopen($return), 'never reopened');
        $this->assertRefused(fn () => $filing->addAdjustment($return, $adjustment, $this->pdf(), $this->accountant), 'A filed return is not adjusted');
        $this->assertTrue(app(VatReturnBuilder::class)->build('2026-Q4')['ok']);
        $this->assertTrue(app(VatReturnBuilder::class)->build('2027-Q1')['ok']);
        $this->get(route('vat.gala', '2026-Q4'))->assertOk()->assertSee('FTA-230011445')->assertSee('The months of this period are locked')->assertDontSee('no longer equal what was filed');

        // Payment is recorded, never made: the amount is the payable tax, with a reference.
        $this->at('2027-01-25 09:00');
        $this->assertRefused(fn () => $filing->recordPayment($return, ['amount' => '100.00', 'paid_on' => '2027-01-25', 'payment_reference' => 'GIBAN-1'], null, $this->accountant), 'payable tax of this return');
        $this->assertRefused(fn () => $filing->recordPayment($return, ['amount' => '135.66', 'paid_on' => '2027-01-25'], null, $this->accountant), 'payment reference');
        $this->post(route('vat.returns.advance', [$return, 'paid']), ['amount' => '135.66', 'paid_on' => '2027-01-25', 'payment_reference' => 'GIBAN-778812', 'proof' => $this->pdf('payment.pdf')])->assertSessionHasNoErrors();
        $return->refresh();
        $this->assertSame(['paid', '135.66', 'GIBAN-778812', 'S12'], [$return->status, $return->paid_amount, $return->payment_reference, $return->paymentEntry->stage]);
        $this->assertSame(0, $reports->balance('gala', '2300'));
        $this->get(route('vat.index'))->assertOk()->assertSee('Filed returns')->assertSee('FTA-230011445');

        // The audit pack carries what was filed.
        $pack = $this->post(route('audit-pack.export'), ['from' => '2026-10-01', 'to' => '2026-12-31'])->assertOk();
        $zip = new ZipArchive;
        $zip->open($pack->getFile()->getPathname());
        $this->assertSame(Storage::disk('local')->get($return->payload_path), $zip->getFromName('vat/filed/vat201-2026-Q4.json'));
        $this->assertNotFalse($zip->getFromName('vat/filed/vat201-2026-Q4.pdf'));
        $zip->close();
    }

    public function test_a_return_that_does_not_tie_or_whose_period_is_open_cannot_become_ready_and_only_finance_roles_act(): void
    {
        $this->fixtureQuarter();
        $filing = app(VatFilingService::class);

        // The quarter has not ended.
        $this->at('2026-12-20 10:00');
        $current = $this->gala();
        $this->signOff($current);
        $this->assertRefused(fn () => $filing->markReady($current, $this->accountant), 'has not ended');

        // Output VAT posted straight into the database, with no invoice behind it.
        $this->at('2027-01-15 10:00');
        $entry = JournalEntry::where('book', 'gala')->posted()->whereDate('entry_date', '<=', '2026-12-31')->latest('id')->first();
        \DB::table('journal_lines')->insert([
            ['journal_entry_id' => $entry->id, 'account_id' => Account::of('gala', '1900')->id, 'landlord_id' => null, 'debit' => '25.00', 'credit' => '0.00'],
            ['journal_entry_id' => $entry->id, 'account_id' => Account::of('gala', '2200')->id, 'landlord_id' => null, 'debit' => '0.00', 'credit' => '25.00'],
        ]);
        $this->assertRefused(fn () => $filing->markReady($current, $this->accountant), 'Tie-out fails');
        $this->assertSame('reviewed', $current->refresh()->status);

        // Reading is for everyone; acting is for the super admin and the accountant.
        foreach ([Role::ReadOnly, Role::Operations] as $role) {
            $this->actingAs($this->userWithRole($role));
            $this->get(route('vat.index'))->assertOk()->assertDontSee('Generate audit file');
            $this->get(route('vat.gala', '2026-Q4'))->assertOk()->assertDontSee('Back to draft')->assertDontSee('>Add an adjustment</summary>', false);
            $this->get(route('vat.landlord', [$this->registered, '2026-Q4']))->assertOk()->assertDontSee('Email VAT pack');
            $this->post(route('vat.returns.advance', [$current, 'reopen']))->assertForbidden();
            $this->post(route('vat.returns.advance', [$current, 'filed']))->assertForbidden();
            $this->post(route('vat.adjustments.store', $current))->assertForbidden();
            $this->post(route('vat.faf'), ['from' => '2026-10-01', 'to' => '2026-12-31'])->assertForbidden();
            $this->get(route('vat.gala.file', '2026-Q4'))->assertForbidden();
            $this->get(route('vat.landlord.pack', [$this->registered, '2026-Q4']))->assertForbidden();
            $this->post(route('vat.landlord.pack.send', [$this->registered, '2026-Q4']))->assertForbidden();
        }
        $this->assertSame('reviewed', $current->refresh()->status);
    }

    // ---- Landlords ------------------------------------------------------------------------------

    public function test_landlord_returns_follow_the_landlords_own_periods_and_gala_files_only_when_appointed(): void
    {
        $this->fixtureQuarter();
        $this->at('2027-01-15 10:00');
        $filing = app(VatFilingService::class);
        $builder = app(VatReturnBuilder::class);

        // The screen, with drill-down, and the pack by download and by email to the address on file.
        $this->get(route('vat.landlord', [$this->registered, '2026-Q4']))->assertOk()
            ->assertSee($this->registered->trn)->assertSee('Gala Guests does not file this landlord')->assertSee('Download VAT pack')->assertSee('Every figure ties to the ledger');
        $this->get(route('vat.landlord.box', [$this->registered, '2026-Q4', '9']))->assertOk()->assertSee('Management fee');
        $this->get(route('vat.landlord.pack', [$this->registered, '2026-Q4']))->assertOk()->assertHeader('content-type', 'application/zip');

        Mail::fake();
        $this->post(route('vat.landlord.pack.send', [$this->registered, '2026-Q4']))->assertSessionHas('status');
        Mail::assertSent(LandlordVatPackMail::class, fn (LandlordVatPackMail $mail) => $mail->hasTo($this->registered->email) && count($mail->attachments()) === 1);
        $this->post(route('vat.landlord.pack.send', [$this->registered, '2026-Q4']), ['to' => 'accountant@example.test'])->assertSessionHas('status');
        Mail::assertSent(LandlordVatPackMail::class, fn (LandlordVatPackMail $mail) => $mail->hasTo('accountant@example.test'));
        Mail::assertSentCount(2);
        $this->registered->update(['email' => null]);
        $this->post(route('vat.landlord.pack.send', [$this->registered, '2026-Q4']))->assertSessionHasErrors('to');
        $this->assertSame(2, AuditLog::where('event', 'landlord_vat_pack.sent')->count());

        // Gala Guests does not file for a landlord unless appointed.
        $record = $filing->record('2026-Q4', $this->registered);
        $this->assertRefused(fn () => $filing->markReviewed($record, $this->accountant), 'does not file this landlord');
        $this->get(route('vat.landlord.file', [$this->registered, '2026-Q4']))->assertNotFound();

        $this->registered->update(['gala_files_return' => true]);
        $record->refresh();
        $this->signOff($record);
        $filing->markReady($record, $this->accountant);
        $this->get(route('vat.landlord.file', [$this->registered, '2026-Q4']))->assertOk()->assertSee('data-copy="4380.96"', false);
        $journals = JournalEntry::count();
        $filing->recordFiling($record, ['fta_reference' => 'FTA-LL-1', 'filed_on' => '2027-01-15'], $this->pdf(), $this->accountant);
        $this->assertSame(['filed', '188.02', null], [$record->refresh()->status, $record->payable, $record->closing_journal_entry_id]);
        $this->assertSame($journals, JournalEntry::count()); // the landlord pays the FTA from his own bank: nothing moves in Gala's books
        $this->assertTrue(app(PeriodLocks::class)->isPeriodLocked('2026-11', PeriodLock::ENTITY_LANDLORD, $this->registered->id));
        $this->assertFalse(app(PeriodLocks::class)->isPeriodLocked('2026-11')); // Gala's own months are untouched
        $this->assertFalse(app(PeriodLocks::class)->isPeriodLocked('2026-11', PeriodLock::ENTITY_LANDLORD, $this->owner->id));

        // A landlord's stagger and period type are his own.
        $this->registered->update(['vat_stagger' => 'feb_apr']);
        $q = $builder->period('2026-Q4', $this->registered->fresh());
        $this->assertSame(['2026-11-01', '2027-01-31', '2027-02-28'], [$q['from']->toDateString(), $q['to']->toDateString(), $q['due']->toDateString()]);
        $this->assertSame('2026-Q3', $builder->periodFor('2026-10-10', $this->registered->fresh()));

        $this->registered->update(['vat_period_type' => 'monthly']);
        $monthly = $this->registered->fresh();
        $this->assertSame('2026-11', $builder->periodFor('2026-11-20', $monthly));
        $november = $builder->buildForLandlord($monthly, '2026-11');
        $this->assertSame(['2026-11-01', '2026-11-30', '2026-12-28', '4380.96'], [$november['from'], $november['to'], $november['due'], $november['boxes']['1b']['amount']]);
        $this->assertSame('0.00', $builder->buildForLandlord($monthly, '2026-10')['boxes']['1b']['amount']);
        $this->assertRefused(fn () => $builder->buildForLandlord($monthly, '2026-Q4'), 'files monthly');
        $this->get(route('vat.landlord', [$monthly, '2026-11']))->assertOk();
    }

    public function test_the_registration_watch_alerts_at_80_and_100_percent_of_each_threshold(): void
    {
        $property = $this->unit();
        $registered = $this->unit(registered: true);
        $this->stay($property, 7300, '2026-10-05');
        $this->stay($property, 7301, '2026-10-06');
        $this->stay($registered, 7302, '2026-10-06');
        $this->at('2026-10-21 03:00');
        $this->convert();

        // Taxable supplies are accommodation and cleaning, 2,300 a stay; Tourism Dirham does not count.
        $monitor = app(VatMonitor::class);
        $settings = app(Settings::class);
        $row = fn () => collect($monitor->thresholds())->firstWhere('landlord_id', $property->landlord_id);
        $this->assertSame(['4600.00', 'ok', false], [$row()['rolling_12_months'], $row()['level'], $row()['alert']]);
        $this->assertNull(collect($monitor->thresholds())->firstWhere('landlord_id', $registered->landlord_id)); // already registered

        foreach ([['20000.00', '5750.00', 'voluntary_80'], ['20000.00', '4600.00', 'voluntary_100'], ['5750.00', '1000.00', 'mandatory_80'], ['4600.00', '1000.00', 'mandatory_100']] as [$mandatory, $voluntary, $level]) {
            $settings->set('vat_threshold_mandatory', $mandatory);
            $settings->set('vat_threshold_voluntary', $voluntary);
            $this->assertSame($level, $row()['level'], "{$mandatory} / {$voluntary}");
            $this->assertTrue($row()['alert']);
        }
        $this->assertSame(100.0, $row()['percent_of_mandatory']);
        $this->get(route('dashboard'))->assertOk()->assertSee('VAT today')->assertSee('Over the mandatory registration threshold');
        $this->get(route('vat.index'))->assertOk()->assertSee('Registration watch')->assertSee('The landlord has to register for VAT');

        // The forward-looking test: bookings that will be invoiced in the next 30 days, on their own.
        $settings->set('vat_threshold_mandatory', '5750.00');
        $settings->set('vat_threshold_voluntary', '5000.00');
        $this->at('2027-10-25 09:00'); // the two invoices are now more than 12 months old
        $this->assertSame(['0.00', 'ok'], [$row()['rolling_12_months'], $row()['level']]);
        $this->book($property, 7310, ['arrivalDate' => '2027-11-01', 'departureDate' => '2027-11-03']);
        $this->book($property, 7311, ['arrivalDate' => '2027-11-02', 'departureDate' => '2027-11-04']);
        $this->book($property, 7312, ['arrivalDate' => '2027-12-20', 'departureDate' => '2027-12-22']); // invoiced in January: outside the 30 days
        $this->assertSame(['0.00', '4600.00', 'mandatory_80'], [$row()['rolling_12_months'], $row()['next_30_days'], $row()['level']]);

        // A credit note comes off.
        $settings->set('vat_threshold_mandatory', '375000.00');
        $settings->set('vat_threshold_voluntary', '187500.00');
        $this->at('2026-10-22 10:00');
        app(CreditNoteService::class)->creditAndReissue(Reservation::where('hostaway_reservation_id', 7300)->sole(), 'Stay cancelled by the channel after check-in');
        $this->assertSame(['2300.00', 'ok'], [$row()['rolling_12_months'], $row()['level']]);
    }

    // ---- Deadlines ------------------------------------------------------------------------------

    public function test_deadline_reminders_fire_30_14_7_3_and_1_days_before_the_28th_and_stop_once_paid(): void
    {
        $property = $this->unit();
        $this->stay($property, 7400, '2026-10-05');
        $this->at('2026-10-20 03:00');
        $this->convert();
        $monitor = app(VatMonitor::class);
        $on = fn (string $date) => collect($monitor->reminders(CarbonImmutable::parse($date, 'Asia/Dubai')))->firstWhere('period', '2026-Q4');

        // Due 28 January 2027.
        $expected = [
            '2026-12-28' => null, '2026-12-29' => 30, '2026-12-30' => null, '2027-01-13' => null, '2027-01-14' => 14, '2027-01-15' => null,
            '2027-01-21' => 7, '2027-01-22' => null, '2027-01-25' => 3, '2027-01-26' => null, '2027-01-27' => 1, '2027-01-28' => 0, '2027-01-29' => -1, '2027-02-10' => -13,
        ];
        foreach ($expected as $date => $days) {
            $this->assertSame($days, $on($date)['days_left'] ?? null, $date);
        }
        $this->assertSame('VAT return 2026-Q4 and its payment are due in 14 days, on 28 Jan 2027.', $on('2027-01-14')['message']);
        $this->assertSame('VAT return 2026-Q4 and its payment are due today.', $on('2027-01-28')['message']);
        $this->assertSame(['VAT return 2026-Q4 was due on 28 Jan 2027 and is not filed.', true], [$on('2027-01-29')['message'], $on('2027-01-29')['overdue']]);
        $this->assertSame('2027-01-28', collect($monitor->deadlines(CarbonImmutable::parse('2026-11-01', 'Asia/Dubai')))->firstWhere('period', '2026-Q4')['due']);

        $this->at('2027-01-14 09:00');
        $this->get(route('dashboard'))->assertOk()->assertSee('VAT today')->assertSee('due in 14 days, on 28 Jan 2027');
        $this->get(route('vat.index'))->assertOk()->assertSee('14 days left');
        $this->at('2027-01-15 09:00');
        $this->get(route('dashboard'))->assertOk()->assertDontSee('VAT today');

        // Filed but not paid: the reminder is about the payment. Paid: nothing more.
        $filing = app(VatFilingService::class);
        $return = $this->gala();
        $this->at('2027-01-20 09:00');
        $this->signOff($return);
        $filing->markReady($return, $this->accountant);
        $filing->recordFiling($return, ['fta_reference' => 'FTA-1', 'filed_on' => '2027-01-20'], $this->pdf(), $this->accountant);
        $this->assertSame('VAT return 2026-Q4 is filed but 16.46 is not recorded as paid. Payment is due by 28 Jan 2027.', $on('2027-01-22')['message']);

        $filing->recordPayment($return, ['amount' => '16.46', 'paid_on' => '2027-01-20', 'payment_reference' => 'PAY-1'], null, $this->accountant);
        foreach (['2027-01-21', '2027-01-27', '2027-01-29'] as $date) {
            $this->assertNull($on($date), $date);
        }
    }

    public function test_an_invoice_issued_on_the_last_day_of_the_quarter_belongs_to_that_quarter(): void
    {
        // [RULE] A transaction falls in the period of its tax point, the last day included.
        $property = $this->unit(registered: true);
        $this->stay($property, 7600, '2026-12-10');
        $this->at('2026-12-31 03:00');
        $this->convert();
        $this->assertSame('2026-12-31', Document::where('type', DocumentType::TaxInvoiceFee)->sole()->issue_date->format('Y-m-d'));

        $builder = app(VatReturnBuilder::class);
        $q4 = $builder->build('2026-Q4');
        $this->assertSame(['310.15', '15.51', true], [$q4['boxes']['1b']['amount'], $q4['boxes']['1b']['vat'], $q4['ok']]);
        $q1 = $builder->build('2027-Q1');
        $this->assertSame(['0.00', '0.00', true], [$q1['boxes']['1b']['amount'], $q1['boxes']['1b']['vat'], $q1['ok']]);

        $mine = $builder->buildForLandlord($property->landlord, '2026-Q4');
        $this->assertSame(['2190.48', '109.52', '15.51', true], [$mine['boxes']['1b']['amount'], $mine['boxes']['1b']['vat'], $mine['boxes']['9']['vat'], $mine['ok']]);

        $check = app(FafValidator::class)->validate(app(FafGenerator::class)->generate('2026-10-01', '2026-12-31')['content']);
        $this->assertSame(['value' => '310.15', 'vat' => '15.51'], $check['totals']['Supply Listing']['by_code']['SR']);
        $this->assertTrue($check['ok']);
        $this->assertCount(1, preg_grep('#^management-fee-invoices/#', app(LandlordVatPack::class)->build($property->landlord, '2026-Q4')['files']));
    }

    // ---- The audit file validator ---------------------------------------------------------------

    public function test_the_audit_file_validator_catches_what_would_embarrass_us_in_front_of_the_fta(): void
    {
        $property = $this->unit();
        $this->stay($property, 7500, '2026-10-05');
        $this->at('2026-10-20 03:00');
        $this->convert();
        $this->at('2026-11-05 10:00');

        $content = app(FafGenerator::class)->generate('2026-10-01', '2026-12-31')['content'];
        $validator = app(FafValidator::class);
        $this->assertTrue($validator->validate($content)['ok']);
        $problems = fn (string $changed) => implode(' | ', $validator->validate($changed)['problems']);

        $this->assertStringContainsString('SupplyTotalAED is 999.99 but the lines add up to 329.20', $problems(str_replace("\r\n329.20,16.46,1\r\n", "\r\n999.99,16.46,1\r\n", $content)));
        $this->assertStringContainsString('"XX" is not a valid tax code', $problems(str_replace(',329.20,16.46,SR,AE', ',329.20,16.46,XX,AE', $content)));
        $this->assertStringContainsString('debits', $problems(str_replace(',345.66,0.00,', ',355.66,0.00,', $content)));
        $this->assertStringContainsString('email address', $problems(str_replace($property->landlord->legal_name, $property->landlord->legal_name.' '.$this->secrets['landlord_email'], $content)));
        $this->assertStringContainsString('phone number', $problems(str_replace($property->landlord->legal_name, $property->landlord->legal_name.' '.$this->secrets['landlord_phone'], $content)));
        $this->assertStringContainsString('"General Ledger" is missing', $problems(substr($content, 0, strpos($content, 'General Ledger'))));
        $this->assertStringContainsString('fields where', $problems(str_replace('Management fee', 'Management, fee', $content)));

        $property->landlord->update(['vat_registered' => true, 'trn' => '12345']);
        $this->assertStringContainsString('does not have 15 digits', $problems(app(FafGenerator::class)->generate('2026-10-01', '2026-12-31')['content']));
        $property->landlord->update(['trn' => '100377939185739']);

        // Through the screen: a valid file downloads and is logged; a file with a problem is not handed out.
        $response = $this->post(route('vat.faf'), ['from' => '2026-10-01', 'to' => '2026-12-31'])->assertOk();
        $this->assertStringContainsString('FAF_GalaGuests_20261001_20261231.csv', $response->headers->get('content-disposition'));
        $this->assertStringStartsWith("Company Information\r\nTaxablePersonNameEn,", $response->getContent());
        $this->assertSame(1, AuditLog::where('event', 'faf.generated')->count());

        $property->landlord->update(['trn' => '12345']);
        $this->post(route('vat.faf'), ['from' => '2026-10-01', 'to' => '2026-12-31'])->assertSessionHasErrors('faf');
        $this->assertSame(1, AuditLog::where('event', 'faf.generated')->count());
    }

    public function test_the_accountant_confirms_each_box_and_the_copy_sheet_mirrors_the_emaratax_form(): void
    {
        $this->fixtureQuarter();
        $filing = app(VatFilingService::class);
        $review = app(VatAccountantReview::class);
        $this->at('2027-01-15 10:00');
        $return = $this->gala();

        // Boxes with a figure must be confirmed; nil boxes need not be.
        $this->assertSame(['1b', '3', '9', '10'], $review->outstanding($return, $filing->figures($return)));
        $rows = $review->boxes($return, $filing->figures($return));
        $this->assertSame('nil', $rows['4']['state']);
        $this->assertSame(['tax_invoices' => 38, 'credit_notes' => 2, 'expenses' => 0, 'reversals' => 0], $rows['1b']['composition']);

        $this->signOff($return);
        $this->assertSame('reviewed', $return->refresh()->status);

        // An adjustment moves Box 9: its confirmation goes stale and the return cannot be marked ready.
        $filing->addAdjustment($return, ['box' => '9', 'vat' => '-5.00', 'reason_type' => 'input_apportionment', 'correction_route' => 'not_a_correction',
            'contra_account' => '6030', 'note' => 'Apportionment wash-up for the quarter.'], $this->pdf('workings.pdf'), $this->accountant);
        $this->assertSame('draft', $return->refresh()->status);
        $this->assertSame(['9'], $review->outstanding($return, $filing->figures($return)));
        $this->assertSame('changed', $review->boxes($return, $filing->figures($return))['9']['state']);
        $this->assertRefused(fn () => $filing->markReviewed($return, $this->accountant), 'Box 9');

        // Adjustments only where the form has an Adjustment column.
        $this->assertRefused(fn () => $filing->addAdjustment($return, ['box' => '10', 'vat' => '1.00', 'reason_type' => 'other', 'correction_route' => 'not_a_correction',
            'contra_account' => '6030', 'note' => 'Not a column on the form.'], $this->pdf(), $this->accountant), 'has an Adjustment column');

        // Notes are kept with the return.
        $this->post(route('vat.returns.notes', $return), ['box' => '9', 'body' => 'Apportionment per partial exemption workings.'])->assertSessionHasNoErrors();
        $this->post(route('vat.returns.notes', $return), ['body' => ''])->assertSessionHasErrors(['body']);

        // The return page shows the review, the sources and the open pro formas.
        $this->get(route('vat.gala', '2026-Q4'))->assertOk()->assertSee('Accountant review')->assertSee('38 tax invoices · 2 credit notes')
            ->assertSee('Changed since confirmed')->assertSee('Pro formas are not on the return')->assertSee('Apportionment per partial exemption workings.')->assertSee(route('accountant-questions.index'), false);

        // The copy sheet: the form's own section names and columns; no copy button where the form has no input.
        $this->signOff($return);
        $filing->markReady($return->refresh(), $this->accountant);
        $sheet = $this->get(route('vat.gala.file', '2026-Q4'))->assertOk()
            ->assertSeeInOrder(['VAT on Sales and All Other Outputs', 'Amount (AED)', 'VAT Amount (AED)', 'Adjustment (AED)', 'VAT on Expenses and All Other Inputs', 'Recoverable VAT Amount (AED)', 'Net VAT Due', 'Additional Reporting Requirements'])
            ->assertSee('id="box-1b-amount">11813.10', false)->assertSee('id="box-1b-vat">590.66', false)->assertSee('id="box-9-adjustment">-5.00', false)
            ->assertDontSee('id="box-4-vat"', false)->assertDontSee('id="box-3-adjustment"', false)->assertDontSee('id="box-10-adjustment"', false);
    }
}
