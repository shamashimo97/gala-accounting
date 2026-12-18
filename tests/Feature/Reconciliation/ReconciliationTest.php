<?php

namespace Tests\Feature\Reconciliation;

use App\Enums\Role;
use App\Models\BankLine;
use App\Models\Channel;
use App\Models\ChannelPayoutLine;
use App\Models\Discrepancy;
use App\Models\JournalEntry;
use App\Models\Landlord;
use App\Models\PeriodLock;
use App\Models\ReconciliationRun;
use App\Models\Reservation;
use App\Models\StatementImport;
use App\Models\User;
use App\Services\DiscrepancyService;
use App\Services\Documents\ProFormaService;
use App\Services\Ledger\LedgerReports;
use App\Services\Ledger\MoneyMovements;
use App\Services\PeriodLocks;
use App\Services\Reconciliation\ReconciliationRunner;
use App\Services\Reconciliation\PayoutComparison;
use App\Services\Reconciliation\StatementImporter;
use App\Services\Statements\PayoutService;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Documents\BuildsInvoicing;
use Tests\TestCase;

class ReconciliationTest extends TestCase
{
    use BuildsInvoicing, RefreshDatabase;

    private User $accountant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->at('2026-10-01 09:00');
        Storage::fake('local');
        $this->setUpInvoicing();
        // These scenarios were written for an Airbnb that pays within 5 days of check-in.
        Channel::where('code', 'airbnb')->update(['payout_days' => 5]);
        $this->accountant = $this->userWithRole(Role::Accountant);
        $this->actingAs($this->accountant);
    }

    private function at(string $dubaiTime): void
    {
        $this->travelTo(CarbonImmutable::parse($dubaiTime, 'Asia/Dubai'));
    }

    /** A stay that has reached its date of supply, for a landlord with payout bank details. Expected payout 2,006.00. */
    private function stay(int $id, ?Landlord $landlord = null, string $arrive = '2026-10-05', string $leave = '2026-10-09'): Reservation
    {
        $property = $this->unit(landlord: $landlord);
        $property->landlord->update(['bank_name' => 'Emirates NBD', 'bank_account_name' => $property->landlord->legal_name, 'bank_iban' => 'AE070331234567890123456']);

        $reservation = $this->book($property, $id, ['arrivalDate' => $arrive, 'departureDate' => $leave]);
        $this->at($arrive.' 02:30');
        app(ProFormaService::class)->sync($reservation);

        return $reservation->fresh();
    }

    private function file(string $name, string $content): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, $content);
    }

    private function check(): ReconciliationRun
    {
        return app(ReconciliationRunner::class)->run($this->accountant);
    }

    /** @return list<string> "type:hostaway id" of every open discrepancy, sorted */
    private function open(): array
    {
        return Discrepancy::active()->with('reservation')->get()
            ->map(fn (Discrepancy $d) => $d->type.':'.($d->reservation?->hostaway_reservation_id ?? '-'))->sort()->values()->all();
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

    // ---- The run ------------------------------------------------------------------------------

    public function test_all_eight_checks_run_and_books_that_tie_raise_nothing(): void
    {
        $reservation = $this->stay(5001);
        $this->at('2026-10-06 10:00');
        app(MoneyMovements::class)->channelPayoutReceived($reservation, 200600, '2026-10-06', 'ABNB-1');
        $this->at('2026-10-19 03:00');
        $this->convert();
        $this->at('2026-10-20 04:00');

        $run = $this->check();

        $this->assertSame(array_keys(ReconciliationRunner::CHECKS), array_keys($run->results));
        $this->assertCount(8, $run->results);
        foreach ($run->results as $check => $result) {
            $this->assertSame('ok', $result['status'], $check.': '.json_encode($result));
            $this->assertSame(0, $result['open'], $check);
        }
        foreach (['breakdown', 'hostaway', 'channel_payouts', 'serials', 'ledger', 'vat', 'statements'] as $check) {
            $this->assertGreaterThan(0, $run->results[$check]['checked'], $check);
        }
        $this->assertSame([0, 0, 0], [$run->raised, $run->cleared, $run->active_after]);
        $this->assertSame($this->accountant->id, $run->triggered_by);
        $this->assertSame(0, Discrepancy::count());

        // Nightly, after conversion (03:00) and the ledger check (03:30).
        $this->artisan('reconcile:run')->expectsOutputToContain('0 raised, 0 cleared, 0 open in total')->assertSuccessful();
        $event = collect(app(Schedule::class)->events())->first(fn ($e) => str_contains($e->command, 'reconcile:run'));
        $this->assertSame('0 4 * * *', $event->expression);
    }

    public function test_planted_errors_are_all_detected_and_high_ones_block_conversion_and_locking(): void
    {
        // Two stays for one landlord, so their invoices share a serial series.
        $a = $this->stay(5001);
        $landlord = $a->property()->landlord;
        $b = $this->stay(5002, $landlord, '2026-10-06', '2026-10-09');

        // Planted: a booking whose components do not add up, which someone then closed without fixing.
        $this->at('2026-10-07 09:00');
        $c = $this->book($a->property(), 5003, ['arrivalDate' => '2026-10-10', 'departureDate' => '2026-10-13', 'totalPrice' => 2400]);
        $first = Discrepancy::where('type', 'breakdown_sum_mismatch')->where('reservation_id', $c->id)->sole();
        app(DiscrepancyService::class)->update($first, ['status' => 'resolved', 'resolution_note' => 'Looked fine to me'], $this->accountant);

        // Planted: a serial gap. A number is burned between the two conversions.
        $this->at('2026-10-19 03:00');
        $this->convert();
        $invoiceA = $this->invoice($a);
        DB::table('serial_counters')->where('series', $invoiceA->series)->increment('last_number');
        $this->at('2026-10-20 03:00');
        $this->convert();
        $this->assertSame($invoiceA->number + 2, $this->invoice($b)->number);

        // Planted: a tampered PDF.
        $original = Storage::disk('documents')->get($invoiceA->pdf_path);
        Storage::disk('documents')->put($invoiceA->pdf_path, $original.'tampered');

        // Planted: a missing payout. Airbnb pays within 5 days of check-in; nothing has arrived for A or B.
        $this->at('2026-10-21 04:00');
        $run = $this->check();

        $summaries = Discrepancy::active()->pluck('summary')->implode(' | ');
        $this->assertContains('payout_missing:5001', $this->open());
        $this->assertContains('payout_missing:5002', $this->open());
        $this->assertContains('breakdown_sum_mismatch:5003', $this->open());
        $this->assertStringContainsString("{$invoiceA->series}: expected number ".($invoiceA->number + 1).', found '.($invoiceA->number + 2), $summaries);
        $this->assertStringContainsString("{$invoiceA->serial}: PDF file has changed since it was issued", $summaries);
        $this->assertSame(['problems', 'problems', 'problems', 'ok', 'ok', 'ok'],
            array_map(fn ($k) => $run->results[$k]['status'], ['breakdown', 'channel_payouts', 'serials', 'ledger', 'vat', 'statements']));
        $this->assertSame(2, Discrepancy::where('type', 'breakdown_sum_mismatch')->where('reservation_id', $c->id)->count()); // closed wrongly, raised again
        $this->assertSame('medium', Discrepancy::where('type', 'payout_missing')->first()->severity);

        // Running again changes nothing: discrepancies are refreshed, not duplicated.
        $count = Discrepancy::count();
        $this->assertSame(0, $this->check()->raised);
        $this->assertSame($count, Discrepancy::count());

        // [RULE] An open high-severity discrepancy blocks conversion of its reservation…
        $this->at('2026-10-24 03:00');
        $this->convert();
        $this->assertNull($this->invoice($c));

        // …and locking of its period, for Gala Guests and for the landlord.
        $this->at('2026-11-02 09:00');
        $admin = $this->userWithRole(Role::SuperAdmin);
        $this->assertRefused(fn () => app(PeriodLocks::class)->lock('2026-10', $admin, 'Month end'), 'cannot be locked');
        $this->assertRefused(fn () => app(PeriodLocks::class)->lock('2026-10', $admin, 'Month end', PeriodLock::ENTITY_LANDLORD, $landlord->id), 'cannot be locked');

        // Fixing the cause clears the discrepancy on the next run, with a note saying so.
        Storage::disk('documents')->put($invoiceA->pdf_path, $original);
        $this->assertSame(1, $this->check()->cleared);
        $cleared = Discrepancy::where('summary', 'like', '%PDF file has changed%')->sole();
        $this->assertSame('resolved', $cleared->status->value);
        $this->assertStringContainsString('Cleared automatically', $cleared->resolution_note);

        // What cannot be fixed is accepted by a person, with a note. It then stops blocking and is not raised again.
        foreach (Discrepancy::active()->where('severity', 'high')->get() as $discrepancy) {
            $this->assertRefused(fn () => app(DiscrepancyService::class)->update($discrepancy, ['status' => 'accepted'], $admin), 'resolution note is required');
            app(DiscrepancyService::class)->update($discrepancy, ['status' => 'accepted', 'resolution_note' => 'Reviewed with the tax agent on 2 Nov'], $admin);
        }
        $this->assertSame(0, $this->check()->raised);
        $this->assertSame(0, Discrepancy::active()->where('severity', 'high')->count());
        $this->assertSame('2026-10', app(PeriodLocks::class)->lock('2026-10', $admin, 'Month end')->period);
    }

    // ---- Channel payout statements ------------------------------------------------------------

    public function test_a_channel_statement_is_matched_recorded_and_flags_partial_duplicate_late_and_unknown_lines(): void
    {
        foreach ([5001, 5002, 5003, 5004] as $id) {
            $this->stay($id);
        }
        $airbnb = Channel::where('code', 'airbnb')->sole();
        $this->at('2026-10-26 10:00');

        $csv = implode("\r\n", [
            'Date,Type,Confirmation Code,Amount,Payout ID',
            '2026-10-08,Payout,,3906.00,P-1',              // a summary row: no booking, so not a line
            '2026-10-08,Reservation,HM5001,"2,006.00",P-1',
            '2026-10-08,Reservation,hm-5002,1900.00,P-1',  // short by 106.00; reference written differently
            '2026-10-08,Reservation,HM5003,2006.00,P-2',
            '2026-10-08,Reservation,HM5003,2006.00,P-2',   // the same payout twice
            '2026-10-25,Reservation,HM5004,2006.00,P-3',   // late: due by 10 Oct
            '2026-10-25,Reservation,ZZZ999,100.00,P-3',    // matches no reservation
        ]);

        $this->post(route('reconciliation.imports.channel'), ['channel_id' => $airbnb->id, 'file' => $this->file('airbnb-october.csv', $csv)])->assertSessionHas('status');
        $import = StatementImport::sole();
        $this->assertSame(['channel_payout', 6, '2026-10-08', '2026-10-25'], [$import->kind, $import->rows, $import->from_date->format('Y-m-d'), $import->to_date->format('Y-m-d')]);
        $this->assertSame(5, ChannelPayoutLine::whereNotNull('reservation_id')->count());
        Storage::disk('local')->assertExists($import->path);
        $this->get(route('reconciliation.imports.show', $import))->assertOk()->assertSee('No match')->assertSee('Record 4 payout(s) in the ledger');

        // The same file again is refused; so is a statement in another currency, or one whose columns cannot be found.
        $this->post(route('reconciliation.imports.channel'), ['channel_id' => $airbnb->id, 'file' => $this->file('again.csv', $csv)])->assertSessionHasErrors('file');
        $importer = app(StatementImporter::class);
        $this->assertRefused(fn () => $importer->importChannelPayouts($airbnb, $this->file('usd.csv', "Date,Confirmation Code,Amount,Currency\n2026-10-08,HM5001,546.00,USD\n")), 'Only AED');
        $this->assertRefused(fn () => $importer->importChannelPayouts($airbnb, $this->file('odd.csv', "When,Booking Ref,Net\n2026-10-08,HM5001,2006.00\n")), 'Could not find a column for: date, reference, amount');
        $this->assertSame(1, StatementImport::count());

        // Recording posts one channel receipt per reservation. The duplicated one is left for a person.
        $this->post(route('reconciliation.imports.record', $import))->assertSessionHas('status');
        $this->assertSame(3, JournalEntry::standing()->posted()->where('stage', 'S4')->count());
        $this->assertSame(3, ChannelPayoutLine::whereNotNull('journal_entry_id')->count());
        $reports = app(LedgerReports::class);
        $this->assertSame(200600 + 190000 + 200600, $reports->balance('gala', '1000'));
        $this->assertSame(10600, $reports->balance('gala', '6900')); // the shortfall sits in OTA variance
        $this->assertSame(200600, $reports->balance('gala', '1100')); // 5003 is still owed
        $this->post(route('reconciliation.imports.record', $import))->assertSessionHas('status');
        $this->assertSame(3, JournalEntry::standing()->posted()->where('stage', 'S4')->count());

        $this->check();
        $this->assertSame(['payout_duplicate:5003', 'payout_late:5004', 'payout_partial:5002', 'payout_unmatched_line:-'], $this->open());
        $this->assertSame(['low', 'medium'], Discrepancy::whereIn('type', ['payout_late', 'payout_partial'])->orderBy('type')->pluck('severity')->all());
        $this->assertStringContainsString('1900.00 received of 2006.00 expected (106.00 short)', Discrepancy::where('type', 'payout_partial')->sole()->summary);

        // Headings can be named when a file uses its own, and US-style dates can be said to be so.
        $named = $importer->importChannelPayouts($airbnb, $this->file('named.csv', "When,Booking Ref,Net\n10/27/2026,ZZZ999,-100.00\n"),
            ['columns' => ['date' => 'When', 'reference' => 'Booking Ref', 'amount' => 'Net'], 'date_format' => 'mdy']);
        $this->assertSame(['2026-10-27', '-100.00'], [$named->payoutLines[0]->payout_date->format('Y-m-d'), $named->payoutLines[0]->amount]);
    }

    // ---- Bank statements ----------------------------------------------------------------------

    public function test_the_channels_vat_on_its_fees_and_a_payout_a_few_days_late_are_not_discrepancies(): void
    {
        $stays = [];
        foreach ([5001, 5002, 5003] as $id) {
            $stays[$id] = $this->stay($id);
        }
        $booking = Channel::where('code', 'airbnb')->sole();
        $this->at('2026-10-26 10:00');
        $comparison = app(PayoutComparison::class);
        $vat = $comparison->channelVat($stays[5001]->load('lines'));
        $this->assertGreaterThan(0, $vat);

        $csv = implode("\r\n", [
            'Date,Type,Confirmation Code,Amount,Payout ID',
            '2026-10-08,Reservation,HM5001,'.number_format((200600 - $vat) / 100, 2, '.', '').',P-1', // 5% VAT on the channel's fees taken out
            '2026-10-13,Reservation,HM5002,2006.00,P-2',   // due by 10 Oct, paid three days later: inside the matching window
            '2026-10-08,Reservation,HM5003,1940.00,P-1',   // a real shortfall
        ]);
        $this->post(route('reconciliation.imports.channel'), ['channel_id' => $booking->id, 'file' => $this->file('payouts.csv', $csv)])->assertSessionHas('status');

        $this->check();
        $this->assertSame(['payout_partial:5003'], $this->open());

        $rows = $comparison->rows()->keyBy(fn ($r) => $r['reservation']->hostaway_reservation_id);
        $this->assertSame([PayoutComparison::CHANNEL_VAT, PayoutComparison::TIES, PayoutComparison::SHORT], [$rows['5001']['status'], $rows['5002']['status'], $rows['5003']['status']]);
        $this->get(route('reconciliation.payouts'))->assertOk()->assertSee('Payouts side by side')->assertSee('HM5003')->assertSee('-66.00');
        $this->get(route('reconciliation.payouts', ['status' => 'short']))->assertOk()->assertSee('HM5003')->assertDontSee('HM5001');
    }

    public function test_airbnb_codes_stored_in_hostaway_form_are_matched_and_unlinked_lines_are_relinked_later(): void
    {
        $stay = $this->stay(5001);
        $stay->update(['channel_confirmation_code' => '288324-guest-369486187-confirmation-HM3XPZB9TX']);
        $airbnb = Channel::where('code', 'airbnb')->sole();
        $importer = app(StatementImporter::class);

        $importer->importChannelPayouts($airbnb, $this->file('a.csv', "Payout date,Confirmation code,Payout ID,Amount\n2026-10-08,HM3XPZB9TX,PZ1,1494.28\n2026-10-08,HMNOTYET01,PZ1,100.00\n"));
        $this->assertSame($stay->id, ChannelPayoutLine::where('reference', 'HM3XPZB9TX')->value('reservation_id'));
        $this->assertNull(ChannelPayoutLine::where('reference', 'HMNOTYET01')->value('reservation_id'));

        // The second booking comes in from Hostaway afterwards: the next run links its line.
        $later = $this->stay(5002);
        $later->update(['channel_confirmation_code' => '1-guest-2-confirmation-HMNOTYET01']);
        $this->assertSame(1, $importer->relinkUnmatched());
        $this->assertSame($later->id, ChannelPayoutLine::where('reference', 'HMNOTYET01')->value('reservation_id'));
    }

    public function test_bank_movements_are_matched_and_what_is_missing_on_either_side_is_flagged(): void
    {
        $one = $this->stay(5001);
        $two = $this->stay(5002);
        [$landlordOne, $landlordTwo] = [$one->property()->landlord, $two->property()->landlord];
        $airbnb = Channel::where('code', 'airbnb')->sole();
        $importer = app(StatementImporter::class);

        $this->at('2026-10-09 10:00');
        $statement = $importer->importChannelPayouts($airbnb, $this->file('airbnb.csv', "Date,Confirmation Code,Amount,Payout ID\n2026-10-08,HM5001,2006.00,P-1\n2026-10-08,HM5002,1900.00,P-1\n"));
        $this->assertSame(2, $importer->recordInLedger($statement)['recorded']);

        $this->at('2026-10-19 03:00');
        $this->convert();
        $pay = fn (string $amount, string $on, string $ref) => app(PayoutService::class)->record($landlordOne,
            ['amount' => $amount, 'paid_on' => $on, 'bank_reference' => $ref], $this->file('proof.pdf', '%PDF-1.4 '.$ref));
        $this->at('2026-10-20 10:00');
        $paid = $pay('1000.00', '2026-10-20', 'TRF-1000');
        $this->at('2026-10-21 10:00');
        $notInBank = $pay('200.00', '2026-10-21', 'TRF-200');
        $this->at('2026-10-22 10:00');
        app(MoneyMovements::class)->govtFeesRemitted(12000, '2026-10-22', 'DTCM-1');

        $this->at('2026-10-31 10:00');
        $csv = implode("\n", [
            'Date,Description,Debit,Credit',
            '09/10/2026,AIRBNB PAYMENTS P-1,,"3,906.00"',   // the whole payout batch in one transfer
            '20/10/2026,TRF-1000 OWNER PAYOUT,"1,000.00",',
            '22/10/2026,DTCM TOURISM DIRHAM,120.00,',
            '23/10/2026,CARD PURCHASE CAFE,55.00,',          // nothing in the system explains this
            '30/10/2026,INTEREST,,0.10',
        ]);
        $this->post(route('reconciliation.imports.bank'), ['file' => $this->file('bank-october.csv', $csv)])->assertSessionHas('status');
        $bank = StatementImport::where('kind', 'bank')->sole();

        $this->assertSame(
            ['3906.00 channel_batch P-1', '-1000.00 landlord_payout '.$paid->ref, '-120.00 govt_fees', '-55.00 -', '0.10 -'],
            BankLine::orderBy('line_no')->get()->map(fn (BankLine $l) => trim($l->amount.' '.($l->match_type ?? '-').' '.($l->match_type === 'govt_fees' ? '' : $l->match_ref)))->all(),
        );
        $this->get(route('reconciliation.imports.show', $bank))->assertOk()->assertSee('Not matched')->assertSee('Payout to landlord '.$paid->ref);

        $this->check();
        $this->assertSame(['bank_unmatched:-', 'bank_unmatched:-', 'payout_not_in_bank:-', 'payout_partial:5002'], $this->open());
        $missing = Discrepancy::where('type', 'payout_not_in_bank')->sole();
        $this->assertSame(['high', $landlordOne->id, '2026-10'], [$missing->severity, $missing->landlord_id, $missing->period]);
        $this->assertStringContainsString($notInBank->ref, $missing->summary);

        // The payout that never reached the bank blocks that landlord's month, and only that landlord's.
        $this->at('2026-11-03 10:00');
        $admin = $this->userWithRole(Role::SuperAdmin);
        $this->assertRefused(fn () => app(PeriodLocks::class)->lock('2026-10', $admin, null, PeriodLock::ENTITY_LANDLORD, $landlordOne->id), 'cannot be locked');
        $this->assertSame('2026-10', app(PeriodLocks::class)->lock('2026-10', $admin, null, PeriodLock::ENTITY_LANDLORD, $landlordTwo->id)->period);

        // Reversing the payout that never happened clears it on the next run.
        app(PayoutService::class)->reverse($notInBank, 'Transfer was never made');
        $this->check();
        $this->assertNotContains('payout_not_in_bank:-', $this->open());

        // MT940 is read too, and a statement that overlaps an earlier one only adds what is new.
        $mt940 = implode("\r\n", [':20:STMT', ':25:AE000000', ':28C:1/1', ':60F:C261031AED1000,00', ':61:2611021102C2006,00NTRFNONREF//BANKREF1', ':86:AIRBNB PAYMENTS SINGLE', ':62F:C261102AED3006,00', '']);
        $swift = $importer->importBank($this->file('november.sta', $mt940));
        $this->assertSame(['mt940', 1], [$swift->format, $swift->rows]);
        $this->assertSame(['2026-11-02', '2006.00', 'AIRBNB PAYMENTS SINGLE'], [$swift->bankLines[0]->booked_on->format('Y-m-d'), $swift->bankLines[0]->amount, $swift->bankLines[0]->description]);

        $overlap = $importer->importBank($this->file('bank-october-full.csv', $csv."\n31/10/2026,BANK CHARGES,5.25,\n"));
        $this->assertSame(1, $overlap->rows);
        $this->assertSame(7, BankLine::count());
        $this->assertRefused(fn () => $importer->importBank($this->file('bank-october-again.csv', $csv."\n")), 'already imported');
    }

    // ---- Screens and roles --------------------------------------------------------------------

    public function test_reconciliation_screens_show_the_run_and_only_finance_roles_can_act(): void
    {
        $this->stay(5001);
        $this->at('2026-10-21 04:00');

        $this->get(route('reconciliation.index'))->assertOk()->assertSee('Not run yet')->assertSee('Run all checks now');
        $this->post(route('reconciliation.run'))->assertSessionHas('status');
        $this->get(route('reconciliation.index'))->assertOk()->assertSee('Channel payouts against expected')->assertSee('Needs attention')->assertSee('All ties');
        $this->get(route('discrepancies.index', ['check' => 'channel_payouts']))->assertOk()->assertSee('no payout from Airbnb');
        $this->get(route('discrepancies.index', ['check' => 'ledger']))->assertOk()->assertDontSee('no payout from Airbnb');

        // Payout timing is a per-channel setting: give Airbnb 30 days and the payout is no longer overdue.
        $airbnb = Channel::where('code', 'airbnb')->sole();
        $this->get(route('channels.index'))->assertOk()->assertSee('Payout timing and commission VAT')->assertSee('Not decided yet');
        $this->put(route('channels.update', $airbnb), ['payout_basis' => 'check_out', 'payout_days' => 30, 'commission_vat_treatment' => 'undecided'])->assertSessionHasNoErrors();
        $this->post(route('reconciliation.run'));
        $this->assertSame([], $this->open());

        foreach ([Role::ReadOnly, Role::Operations] as $role) {
            $this->actingAs($this->userWithRole($role));
            $this->get(route('reconciliation.index'))->assertOk()->assertDontSee('Run all checks now')->assertDontSee('Import a bank statement');
            $this->post(route('reconciliation.run'))->assertForbidden();
            $this->post(route('reconciliation.imports.bank'), [])->assertForbidden();
            $this->post(route('reconciliation.imports.channel'), [])->assertForbidden();
            $this->put(route('channels.update', $airbnb), ['payout_basis' => 'check_in', 'payout_days' => 1, 'commission_vat_treatment' => 'none'])->assertForbidden();
            $this->get(route('audit-pack.form'))->assertForbidden();
            $this->post(route('audit-pack.export'), ['from' => '2026-10-01', 'to' => '2026-10-31'])->assertForbidden();
        }
        $this->assertSame(30, $airbnb->fresh()->payout_days);
    }
}
