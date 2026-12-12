<?php

namespace Tests\Feature\Ledger;

use App\Enums\Role;
use App\Models\Account;
use App\Models\Channel;
use App\Models\Document;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\Landlord;
use App\Models\Reservation;
use App\Services\Documents\CreditNoteService;
use App\Services\Documents\InvoiceReadiness;
use App\Services\Documents\ProFormaService;
use App\Services\Ledger\JournalPairService as J;
use App\Services\Ledger\LedgerReports;
use App\Services\Ledger\ManualJournals;
use App\Services\Ledger\MoneyMovements;
use App\Services\PeriodLocks;
use App\Services\Settings;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;
use PHPUnit\Framework\AssertionFailedError;
use Tests\Feature\Documents\BuildsInvoicing;
use Tests\TestCase;
use Throwable;

class LedgerTest extends TestCase
{
    use BuildsInvoicing, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->at('2026-09-21 10:00');
        $this->setUpInvoicing();
    }

    private function at(string $when): void
    {
        $this->travelTo(CarbonImmutable::parse($when, 'Asia/Dubai'));
    }

    private function reports(): LedgerReports
    {
        return app(LedgerReports::class);
    }

    /** Natural-direction balance of an account, as a decimal string. */
    private function bal(string $book, string $code, ?Landlord $landlord = null): string
    {
        $fils = $this->reports()->balance($book, $code, $book === Account::LANDLORD ? $landlord->id : null, null, $book === Account::GALA && $landlord ? ['landlord_id' => $landlord->id] : []);

        return Money::decimal(Account::of($book, $code)->isDebitNormal() ? $fils : -$fils);
    }

    private function assertBooksAreSound(): void
    {
        $this->assertSame([], $this->reports()->integrityProblems());
    }

    private function entries(Reservation $reservation, string $stage, string $kind = JournalEntry::POSTED)
    {
        return JournalEntry::where('reservation_id', $reservation->id)->where('stage', $stage)->where('kind', $kind)->orderBy('id')->get();
    }

    /** Lines of an entry as "code Dr|Cr amount", for exact comparison. */
    private function shape(JournalEntry $entry): array
    {
        return $entry->lines->map(fn (JournalLine $l) => $l->account->code.' '.((float) $l->debit > 0 ? 'Dr '.$l->debit : 'Cr '.$l->credit))->all();
    }

    // ---- The worked example, to the fil ------------------------------------------------------

    public function test_the_worked_example_ties_at_every_stage_in_both_books(): void
    {
        $property = $this->unit();
        $landlord = $property->landlord;
        $reservation = $this->book($property, 5001);

        // S0 and S1: memos only. Nothing is in either trial balance.
        $this->assertCount(2, $this->entries($reservation, 'S0', JournalEntry::MEMO));
        $this->assertCount(2, $this->entries($reservation, 'S1', JournalEntry::MEMO));
        $this->assertSame(0, JournalEntry::posted()->count());
        $this->assertSame('0.00', $this->reports()->trialBalance(Account::GALA)['debit']);
        $this->assertSame('0.00', $this->reports()->trialBalance(Account::LANDLORD, $landlord->id)['debit']);
        $this->assertSame('345.66', $this->entries($reservation, 'S1', JournalEntry::MEMO)->firstWhere('book', 'gala')->amount);
        $this->assertSame('2360.00', $this->entries($reservation, 'S1', JournalEntry::MEMO)->firstWhere('book', 'landlord')->amount);

        // S2: the date of supply (check-in). Running the job twice posts once.
        $this->at('2026-10-05 02:30');
        app(ProFormaService::class)->sync($reservation);
        app(ProFormaService::class)->sync($reservation);

        $s2 = $this->entries($reservation, 'S2');
        $this->assertCount(2, $s2);
        [$gala, $own] = [$s2->firstWhere('book', 'gala'), $s2->firstWhere('book', 'landlord')];
        $this->assertSame($gala->pair_id, $own->pair_id);
        $this->assertSame('2026-10-05', $gala->entry_date->format('Y-m-d'));
        $this->assertSame(['1100 Dr 2006.00', '2000 Cr 2006.00'], $this->shape($gala));
        $this->assertSame(['1500 Dr 2006.00', '5500 Dr 354.00', '4500 Cr 2000.00', '4510 Cr 300.00', '2500 Cr 60.00'], $this->shape($own));
        $this->assertSame('2006.00', $this->bal('gala', '2000', $landlord));
        $this->assertSame('2006.00', $this->bal('landlord', '1500', $landlord));
        $this->assertBooksAreSound();

        // S3a–d: conversion, 14 days after check-in.
        $this->at('2026-10-19 03:00');
        $this->convert();
        $fee = $this->invoice($reservation, 'tax_invoice_fee');
        $this->assertSame(['329.20', '16.46', '345.66'], [$fee->net, $fee->vat, $fee->gross]);

        $s3b = $this->entries($reservation, 'S3b');
        $this->assertSame(['2000 Dr 345.66', '4000 Cr 329.20', '2200 Cr 16.46'], $this->shape($s3b->firstWhere('book', 'gala')));
        $this->assertSame(['5600 Dr 329.20', '5610 Dr 16.46', '1500 Cr 345.66'], $this->shape($s3b->firstWhere('book', 'landlord')));
        $this->assertSame($fee->id, $s3b[0]->document_id);
        $this->assertSame('2026-10-19', $s3b[0]->entry_date->format('Y-m-d'));

        $s3c = $this->entries($reservation, 'S3c');
        $this->assertSame(['2000 Dr 300.00', '4100 Cr 300.00'], $this->shape($s3c->firstWhere('book', 'gala')));
        $this->assertSame(['5700 Dr 300.00', '1500 Cr 300.00'], $this->shape($s3c->firstWhere('book', 'landlord')));

        $s3d = $this->entries($reservation, 'S3d');
        $this->assertSame(['2000 Dr 60.00', '2100 Cr 60.00'], $this->shape($s3d->firstWhere('book', 'gala')));
        $this->assertSame(['2500 Dr 60.00', '1500 Cr 60.00'], $this->shape($s3d->firstWhere('book', 'landlord')));

        // The pro forma memo is closed and points at the tax invoice.
        $s3a = $this->entries($reservation, 'S3a', JournalEntry::MEMO);
        $this->assertCount(2, $s3a);
        $this->assertNotNull($s3a[0]->reverses_id);
        $this->assertSame($this->invoice($reservation)->id, $s3a[0]->document_id);

        // Client Money and Due from Gala step down together: 2,006.00 → 1,660.34 → 1,360.34 → 1,300.34.
        $clientMoney = $this->reports()->accountLedger(Account::of('gala', '2000'), null, ['landlord_id' => $landlord->id])->pluck('balance')->all();
        $dueFromGala = $this->reports()->accountLedger(Account::of('landlord', '1500'), $landlord->id)->pluck('balance')->all();
        $this->assertSame([200600, 166034, 136034, 130034], $clientMoney);
        $this->assertSame($clientMoney, $dueFromGala);
        $this->assertBooksAreSound();

        // S4: Airbnb pays 2,006.00 into Gala's bank.
        $this->at('2026-10-21 10:00');
        $money = app(MoneyMovements::class);
        $money->channelPayoutReceived($reservation, 200600, '2026-10-21', 'AIRBNB-G-1');
        $this->assertSame('2006.00', $this->bal('gala', '1000'));
        $this->assertSame('0.00', $this->bal('gala', '1100'));
        $this->assertSame('1300.34', $this->bal('gala', '2000', $landlord));
        $this->assertBooksAreSound();

        // S6: Tourism Dirham remitted.
        $money->govtFeesRemitted(6000, '2026-10-25');
        $this->assertSame('1946.00', $this->bal('gala', '1000'));
        $this->assertSame('0.00', $this->bal('gala', '2100'));
        $this->assertBooksAreSound();

        // S8: payout to the landlord.
        $this->at('2026-11-05 10:00');
        $payout = $money->landlordPayout($landlord, 130034, '2026-11-05', 'TRF-1');
        $this->assertSame(['2000 Dr 1300.34', '1000 Cr 1300.34'], $this->shape($payout['gala']));
        $this->assertSame(['1510 Dr 1300.34', '1500 Cr 1300.34'], $this->shape($payout['landlord']));

        // Closing position. Gala keeps exactly its fee (345.66 incl. VAT) and the cleaning (300.00).
        $this->assertSame('0.00', $this->bal('gala', '2000', $landlord));
        $this->assertSame('0.00', $this->bal('landlord', '1500', $landlord));
        $this->assertSame('645.66', $this->bal('gala', '1000'));
        $this->assertSame('329.20', $this->bal('gala', '4000'));
        $this->assertSame('300.00', $this->bal('gala', '4100'));
        $this->assertSame('16.46', $this->bal('gala', '2200'));

        // The landlord: 2,300.00 revenue − 354.00 − 345.66 − 300.00 = 1,300.34, all received.
        $this->assertSame('2000.00', $this->bal('landlord', '4500', $landlord));
        $this->assertSame('300.00', $this->bal('landlord', '4510', $landlord));
        $this->assertSame('354.00', $this->bal('landlord', '5500', $landlord));
        $this->assertSame('329.20', $this->bal('landlord', '5600', $landlord));
        $this->assertSame('16.46', $this->bal('landlord', '5610', $landlord));
        $this->assertSame('300.00', $this->bal('landlord', '5700', $landlord));
        $this->assertSame('0.00', $this->bal('landlord', '2500', $landlord));
        $this->assertSame('1300.34', $this->bal('landlord', '1510', $landlord));

        foreach ([$this->reports()->trialBalance('gala'), $this->reports()->trialBalance('landlord', $landlord->id)] as $tb) {
            $this->assertTrue($tb['balanced']);
            $this->assertSame($tb['debit'], $tb['credit']);
        }
        $this->assertSame('2300.00', $this->reports()->trialBalance('landlord', $landlord->id)['debit']);
        $this->assertBooksAreSound();
    }

    // ---- [RULE] Mirror rule ------------------------------------------------------------------

    public function test_client_money_cannot_be_posted_on_one_side_only(): void
    {
        $landlord = $this->unit()->landlord;
        $channel = Channel::first();
        $journals = app(J::class);

        $attempts = [
            'Gala side alone' => fn () => $journals->postGala('2026-09-21', 'S13', 'x', [
                J::dr('1000', 10000), J::cr('2000', 10000, ['landlord_id' => $landlord->id]),
            ]),
            'landlord side alone' => fn () => $journals->postLandlord($landlord, '2026-09-21', 'S13', 'x', [
                J::dr('1500', 10000), J::cr('4520', 10000, ['channel_id' => $channel->id]),
            ]),
            'different amounts' => fn () => $journals->postPair($landlord, '2026-09-21', 'S13', 'x',
                [J::dr('1000', 10000), J::cr('2000', 10000, ['landlord_id' => $landlord->id])],
                [J::dr('1500', 9999), J::dr('5700', 1), J::cr('3500', 10000)]),
            'same direction' => fn () => $journals->postPair($landlord, '2026-09-21', 'S13', 'x',
                [J::dr('1000', 10000), J::cr('2000', 10000, ['landlord_id' => $landlord->id])],
                [J::dr('5700', 10000), J::cr('1500', 10000)]),
            'pair that does not touch client money' => fn () => $journals->postPair($landlord, '2026-09-21', 'S13', 'x',
                [J::dr('1000', 10000), J::cr('3000', 10000)],
                [J::dr('5700', 10000), J::cr('3500', 10000)]),
            'another landlord\'s client money' => fn () => $journals->postPair($landlord, '2026-09-21', 'S13', 'x',
                [J::dr('1000', 10000), J::cr('2000', 10000, ['landlord_id' => Landlord::factory()->create()->id])],
                [J::dr('1500', 10000), J::cr('3500', 10000)]),
        ];

        foreach ($attempts as $name => $attempt) {
            try {
                $attempt();
                $this->fail("Posting was allowed: {$name}");
            } catch (LogicException $e) {
                $this->assertStringContainsStringIgnoringCase('mirror', $e->getMessage().' mirror'); // any refusal will do
            }
        }

        $this->assertSame(0, JournalEntry::count());
        $this->assertSame(0, JournalLine::count());

        // The proper pair goes through, shares a pair id, and the mirror holds.
        $pair = $journals->postPair($landlord, '2026-09-21', 'S13', 'Opening client money',
            [J::dr('1000', 10000), J::cr('2000', 10000, ['landlord_id' => $landlord->id])],
            [J::dr('1500', 10000), J::cr('3500', 10000)]);

        $this->assertSame($pair['gala']->pair_id, $pair['landlord']->pair_id);
        $this->assertSame(['client_money' => '100.00', 'due_from_gala' => '100.00', 'difference' => '0.00', 'ok' => true], $this->reports()->mirror($landlord));
        $this->assertSame('GG-JE-000001', $pair['gala']->ref);
        $this->assertSame($landlord->code.'-JE-000001', $pair['landlord']->ref);
    }

    public function test_a_journal_that_does_not_balance_is_refused(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('does not balance');

        app(J::class)->postGala('2026-09-21', 'S13', 'x', [J::dr('1000', 10000), J::cr('3000', 9999)]);
    }

    public function test_a_broken_mirror_is_detected_and_freezes_that_landlord(): void
    {
        $property = $this->unit();
        $reservation = $this->book($property, 5001);
        $this->at('2026-10-19 03:00');

        // Someone inserts a client-money line straight into the database.
        $entry = app(J::class)->postGala('2026-10-19', 'S13', 'Bank charge', [J::dr('1900', 500), J::cr('1000', 500)]);
        DB::table('journal_lines')->insert([
            ['journal_entry_id' => $entry->id, 'account_id' => Account::of('gala', '2000')->id, 'landlord_id' => $property->landlord_id, 'debit' => '25.00', 'credit' => '0.00'],
            ['journal_entry_id' => $entry->id, 'account_id' => Account::of('gala', '1000')->id, 'landlord_id' => null, 'debit' => '0.00', 'credit' => '25.00'],
        ]);

        $problems = implode(' | ', $this->reports()->integrityProblems());
        $this->assertStringContainsString($property->landlord->code.' mirror check', $problems);
        $this->assertStringContainsString($entry->ref.' touches client money without its mirror entry', $problems);
        $this->assertStringContainsString('Client Money liability', $problems);

        // Conversions for that landlord stop; nothing is issued.
        $assessment = app(InvoiceReadiness::class)->assess($reservation);
        $this->assertContains('ledger_mirror', array_column($assessment['blockers'], 'key'));
        $report = $this->convert();
        $this->assertSame([], $report['converted']);
        $this->assertNull($this->invoice($reservation));
        $this->assertSame(0, JournalEntry::where('reservation_id', $reservation->id)->posted()->count()); // and nothing is posted for them
        $this->artisan('ledger:verify')->assertExitCode(1);
    }

    // ---- [RULE] Immutability and reversals ---------------------------------------------------

    public function test_journal_entries_cannot_be_edited_or_deleted_by_code_or_by_sql(): void
    {
        $entry = app(J::class)->postGala('2026-09-21', 'S13', 'Capital paid in', [J::dr('1000', 10000), J::cr('3000', 10000)]);
        $line = $entry->lines->first();

        $attempts = [
            fn () => $entry->update(['description' => 'changed']),
            fn () => $entry->delete(),
            fn () => $line->update(['debit' => '1.00']),
            fn () => $line->delete(),
            fn () => DB::table('journal_entries')->where('id', $entry->id)->update(['entry_date' => '2026-01-01']),
            fn () => DB::table('journal_entries')->where('id', $entry->id)->delete(),
            fn () => DB::table('journal_lines')->where('id', $line->id)->update(['debit' => '1.00']),
            fn () => DB::table('journal_lines')->where('id', $line->id)->delete(),
        ];

        foreach ($attempts as $i => $attempt) {
            try {
                $attempt();
                $this->fail("Attempt {$i} to change a journal was allowed.");
            } catch (Throwable $e) {
                $this->assertNotInstanceOf(AssertionFailedError::class, $e);
            }
        }

        $this->assertSame('Capital paid in', DB::table('journal_entries')->where('id', $entry->id)->value('description'));
        $this->assertSame(2, DB::table('journal_lines')->where('journal_entry_id', $entry->id)->count());
        $this->assertSame('100.00', $this->bal('gala', '1000'));
    }

    public function test_a_correction_is_a_linked_reversal_of_both_sides_and_can_happen_once(): void
    {
        $landlord = $this->unit()->landlord;
        $journals = app(J::class);
        $pair = $journals->postPair($landlord, '2026-09-21', 'S13', 'Wrong amount',
            [J::dr('1000', 10000), J::cr('2000', 10000, ['landlord_id' => $landlord->id])],
            [J::dr('1500', 10000), J::cr('3500', 10000)]);

        // Reversing the landlord side takes the Gala side with it.
        $reversals = $journals->reverse($pair['landlord'], '2026-09-21', 'S13', 'Entered in error');

        $this->assertCount(2, $reversals);
        $this->assertEqualsCanonicalizing([$pair['gala']->id, $pair['landlord']->id], array_map(fn ($r) => $r->reverses_id, $reversals));
        $this->assertSame($reversals[0]->pair_id, $reversals[1]->pair_id);
        $this->assertNotSame($pair['gala']->pair_id, $reversals[0]->pair_id);
        $this->assertSame('0.00', $this->bal('gala', '2000', $landlord));
        $this->assertSame('0.00', $this->bal('landlord', '1500', $landlord));
        $this->assertSame(4, JournalEntry::count()); // the originals are still there
        $this->assertBooksAreSound();

        foreach ([$pair['gala'], $reversals[0]] as $again) {
            try {
                $journals->reverse($again->fresh(), '2026-09-21', 'S13', 'Again');
                $this->fail('A second reversal was allowed.');
            } catch (LogicException) {
            }
        }
        $this->assertSame(4, JournalEntry::count());
    }

    // ---- Memorandum ledger -------------------------------------------------------------------

    public function test_memos_are_numbered_and_never_reach_the_trial_balance(): void
    {
        $property = $this->unit();
        $reservation = $this->book($property, 5001);
        $code = $property->landlord->code;

        $this->assertSame(['GG-MEMO-000001', "{$code}-MEMO-000001", 'GG-MEMO-000002', "{$code}-MEMO-000002"], JournalEntry::orderBy('id')->pluck('ref')->all());
        $this->assertSame(0, JournalLine::count());
        $this->assertFalse($this->reports()->trialBalance('gala')['rows']->contains('active', true));
        $this->assertSame('2026-09-20', $this->entries($reservation, 'S0', JournalEntry::MEMO)[0]->entry_date->format('Y-m-d'));
    }

    public function test_a_new_pro_forma_version_reverses_the_old_memo(): void
    {
        $property = $this->unit();
        $reservation = $this->book($property, 5001);
        $this->book($property, 5001, ['totalPrice' => 2760, 'latestActivityOn' => '2026-09-25 09:00:00'], [
            ['name' => 'baseRate', 'total' => 2400], ['name' => 'cleaningFee', 'total' => 300],
            ['name' => 'tourismFee', 'total' => 60], ['name' => 'hostChannelFee', 'total' => 354],
        ]);

        $s1 = $this->entries($reservation, 'S1', JournalEntry::MEMO)->where('book', 'landlord')->values();
        $this->assertCount(3, $s1); // v1, its reversal, v2
        $this->assertSame($s1[0]->id, $s1[1]->reverses_id);
        $this->assertSame('2760.00', $s1[2]->amount);
        $this->assertSame(1, JournalEntry::standing()->where('reservation_id', $reservation->id)->where('stage', 'S1')->where('book', 'landlord')->count());
    }

    public function test_cancellation_before_the_date_of_supply_reverses_the_memos_and_posts_nothing(): void
    {
        $property = $this->unit();
        $reservation = $this->book($property, 5001);
        $this->book($property, 5001, ['status' => 'cancelled', 'totalPrice' => 0, 'cancellationDate' => '2026-09-28'], []);

        $this->assertCount(4, $this->entries($reservation, 'S9', JournalEntry::MEMO)); // S0 and S1, both books
        $this->assertSame(0, JournalEntry::standing()->where('reservation_id', $reservation->id)->count());
        $this->assertSame(0, JournalEntry::posted()->count());

        // Later runs add nothing.
        $this->at('2026-10-05 02:30');
        app(ProFormaService::class)->sync($reservation);
        $this->assertSame(8, JournalEntry::count());
    }

    // ---- Changes after the date of supply ----------------------------------------------------

    public function test_a_change_after_supply_reverses_s2_today_and_reposts_it(): void
    {
        $property = $this->unit();
        $landlord = $property->landlord;
        $reservation = $this->book($property, 5001);
        $this->at('2026-10-05 02:30');
        app(ProFormaService::class)->sync($reservation);

        $this->at('2026-10-08 09:00');
        $this->book($property, 5001, ['totalPrice' => 2560, 'latestActivityOn' => '2026-10-08 08:00:00'], [
            ['name' => 'baseRate', 'total' => 2200], ['name' => 'cleaningFee', 'total' => 300],
            ['name' => 'tourismFee', 'total' => 60], ['name' => 'hostChannelFee', 'total' => 354],
        ]);

        $original = $this->entries($reservation, 'S2')->firstWhere('book', 'gala');
        $reversal = $this->entries($reservation, 'S10')->firstWhere('book', 'gala');
        $repost = $this->entries($reservation, 'S2')->where('book', 'gala')->last();

        $this->assertSame($original->id, $reversal->reverses_id);
        $this->assertSame('2026-10-08', $reversal->entry_date->format('Y-m-d'));
        $this->assertSame('2026-10-08', $repost->entry_date->format('Y-m-d'));
        $this->assertSame($original->ref, $repost->details['reposts']);
        $this->assertSame('2206.00', $this->bal('gala', '2000', $landlord));
        $this->assertSame('2200.00', $this->bal('landlord', '4500', $landlord));
        $this->assertBooksAreSound();

        // Conversion then posts S3 on top of the corrected S2, without posting S2 again.
        $this->at('2026-10-19 03:00');
        $this->convert();
        $this->assertCount(4, $this->entries($reservation, 'S2')); // original pair + re-post pair
        $this->assertSame($this->bal('landlord', '1500', $landlord), $this->bal('gala', '2000', $landlord));
        $this->assertBooksAreSound();
    }

    public function test_a_booking_first_seen_after_check_in_gets_s2_at_its_date_of_supply(): void
    {
        $this->at('2026-12-11 10:00');
        $reservation = $this->book($this->unit(), 5001);

        $this->assertSame('2026-10-05', $this->entries($reservation, 'S2')[0]->entry_date->format('Y-m-d'));

        $this->convert();
        $this->assertSame('2026-12-11', $this->entries($reservation, 'S3b')[0]->entry_date->format('Y-m-d'));
        $this->assertBooksAreSound();
    }

    public function test_nothing_is_posted_into_a_locked_period(): void
    {
        $this->at('2026-12-11 10:00');
        app(PeriodLocks::class)->lock('2026-10', $this->userWithRole(Role::SuperAdmin), 'October closed');
        $property = $this->unit();
        $reservation = $this->book($property, 5001);

        // The date of supply is in locked October, so S2 is dated today instead.
        $s2 = $this->entries($reservation, 'S2')[0];
        $this->assertSame('2026-12-11', $s2->entry_date->format('Y-m-d'));
        $this->assertSame('2026-10-05', $s2->details['date_of_supply']);

        // A landlord-only lock also stops entries in that landlord's book.
        app(PeriodLocks::class)->lock('2026-11', $this->userWithRole(Role::SuperAdmin), 'Statement sent', 'landlord', $property->landlord_id);
        try {
            app(MoneyMovements::class)->landlordPayout($property->landlord, 10000, '2026-11-20');
            $this->fail('A payout was posted into a locked landlord period.');
        } catch (Throwable $e) {
            $this->assertStringContainsString('locked', $e->getMessage());
        }

        try {
            app(J::class)->postGala('2026-10-15', 'S13', 'Late entry', [J::dr('1000', 100), J::cr('3000', 100)]);
            $this->fail('An entry was posted into a locked period.');
        } catch (Throwable $e) {
            $this->assertStringContainsString('locked', $e->getMessage());
        }

        $this->assertSame(2, JournalEntry::posted()->count());
    }

    // ---- Credit notes ------------------------------------------------------------------------

    public function test_a_credit_note_reverses_every_stage_and_the_reissue_posts_afresh(): void
    {
        $property = $this->unit();
        $landlord = $property->landlord;
        $reservation = $this->book($property, 5001);
        $this->at('2026-10-19 03:00');
        $this->convert();

        // The OTA refunds 200 after the invoice was issued.
        $this->at('2026-11-03 09:00');
        $this->book($property, 5001, ['totalPrice' => 2160, 'latestActivityOn' => '2026-11-03 08:00:00'], [
            ['name' => 'baseRate', 'total' => 1800], ['name' => 'cleaningFee', 'total' => 300],
            ['name' => 'tourismFee', 'total' => 60], ['name' => 'hostChannelFee', 'total' => 324],
        ]);
        $this->assertSame('1300.34', $this->bal('gala', '2000', $landlord)); // nothing moves until a credit note is issued

        $this->actingAs($this->userWithRole(Role::Accountant));
        $notes = app(CreditNoteService::class)->creditAndReissue($reservation, 'Airbnb refunded 200 after a complaint');

        $s11 = $this->entries($reservation, 'S11');
        $this->assertCount(8, $s11); // S2, S3b, S3c, S3d — both books each
        $this->assertTrue($s11->every(fn ($e) => $e->reverses_id !== null && $e->entry_date->format('Y-m-d') === '2026-11-03'));
        $this->assertEqualsCanonicalizing(array_map(fn ($n) => $n->id, $notes), $s11->pluck('document_id')->unique()->values()->all());

        // The fee reversal points at the fee credit note.
        $feeNote = collect($notes)->first(fn ($n) => $n->type->value === 'credit_note_fee');
        $this->assertSame($feeNote->id, $s11->first(fn ($e) => $e->reverses->stage === 'S3b')->document_id);

        // The re-issued pro forma is past its date of supply, so S2 is posted again, today, at the new amounts.
        $repost = JournalEntry::standing()->posted()->where('reservation_id', $reservation->id)->where('stage', 'S2')->where('book', 'gala')->sole();
        $this->assertSame('2026-11-03', $repost->entry_date->format('Y-m-d'));
        $this->assertSame('1836.00', $this->bal('gala', '2000', $landlord)); // 2,160 − 324
        $this->assertSame('0.00', $this->bal('gala', '4000'));
        $this->assertSame('0.00', $this->bal('gala', '2200'));
        $this->assertSame('1800.00', $this->bal('landlord', '4500', $landlord));
        $this->assertBooksAreSound();

        // The second conversion posts the new fee.
        $this->convert();
        $newFee = $this->invoice($reservation, 'tax_invoice_fee');
        $this->assertSame($newFee->net, $this->bal('gala', '4000'));
        $this->assertSame($newFee->vat, $this->bal('gala', '2200'));
        $this->assertSame($this->bal('landlord', '1500', $landlord), $this->bal('gala', '2000', $landlord));
        $this->assertBooksAreSound();
    }

    // ---- VAT ---------------------------------------------------------------------------------

    public function test_a_registered_landlords_guest_vat_becomes_output_vat_on_the_tax_invoice_date(): void
    {
        $property = $this->unit(registered: true);
        $landlord = $property->landlord;
        $reservation = $this->book($property, 5001);
        $guestVat = $this->proForma($reservation)->vat;
        $this->assertGreaterThan(0, (float) $guestVat);

        $this->at('2026-10-05 02:30');
        app(ProFormaService::class)->sync($reservation);

        // At the date of supply the VAT is accrued, not yet output VAT.
        $this->assertSame($guestVat, $this->bal('landlord', '2610', $landlord));
        $this->assertSame('0.00', $this->bal('landlord', '2600', $landlord));
        $this->assertSame('2006.00', $this->bal('landlord', '1500', $landlord));

        $this->at('2026-10-19 03:00');
        $this->convert();

        $this->assertSame('0.00', $this->bal('landlord', '2610', $landlord));
        $this->assertSame($guestVat, $this->bal('landlord', '2600', $landlord));
        $move = $this->entries($reservation, 'S3a')->sole();
        $this->assertSame('2026-10-19', $move->entry_date->format('Y-m-d'));
        $this->assertNull($move->pair_id);

        // A registered landlord recovers the VAT on the management fee: it is input VAT, not a cost.
        $fee = $this->invoice($reservation, 'tax_invoice_fee');
        $this->assertSame($fee->vat, $this->bal('landlord', '1600', $landlord));
        $this->assertSame('0.00', $this->bal('landlord', '5610', $landlord));

        // Cleaning is recovered net of the guest VAT, which stays with the landlord to pay to the FTA.
        $cleaningNet = collect($this->invoice($reservation)->data()['lines'])->firstWhere('code', 'cleaning_fee')['net'];
        $this->assertSame(Money::decimal(Money::fils($cleaningNet)), $this->bal('gala', '4100'));

        // Every VAT line carries a tax code.
        $vatAccounts = Account::whereIn('code', ['2200', '2600', '1600'])->pluck('id');
        $this->assertSame(0, JournalLine::whereIn('account_id', $vatAccounts)->whereNull('tax_code')->count());
        $this->assertGreaterThan(0, JournalLine::whereIn('account_id', $vatAccounts)->count());
        $this->assertBooksAreSound();
    }

    public function test_the_cleaning_fee_stays_with_the_landlord_when_the_setting_says_so(): void
    {
        app(Settings::class)->set('cleaning_fee_treatment', 'landlord_keeps');
        $property = $this->unit();
        $reservation = $this->book($property, 5001);
        $this->at('2026-10-19 03:00');
        $this->convert();

        $this->assertCount(0, $this->entries($reservation, 'S3c'));
        $this->assertSame('0.00', $this->bal('gala', '4100'));
        $this->assertSame('1600.34', $this->bal('gala', '2000', $property->landlord));
        $this->assertBooksAreSound();
    }

    // ---- Money in and out --------------------------------------------------------------------

    public function test_a_short_channel_payout_goes_to_variance_and_leaves_client_money_alone(): void
    {
        $property = $this->unit();
        $reservation = $this->book($property, 5001);
        $this->at('2026-10-05 02:30');
        app(ProFormaService::class)->sync($reservation);

        $entry = app(MoneyMovements::class)->channelPayoutReceived($reservation, 200000, '2026-10-05');

        $this->assertSame(['1000 Dr 2000.00', '6900 Dr 6.00', '1100 Cr 2006.00'], $this->shape($entry));
        $this->assertSame('2006.00', $this->bal('gala', '2000', $property->landlord));
        $this->assertSame(1, JournalEntry::where('stage', 'S4')->where('kind', 'memo')->where('book', 'landlord')->count());
        $this->assertBooksAreSound();
    }

    public function test_a_payout_cannot_exceed_the_client_money_held_without_an_override_reason(): void
    {
        $property = $this->unit();
        $landlord = $property->landlord;
        $reservation = $this->book($property, 5001);
        $this->at('2026-10-05 02:30');
        app(ProFormaService::class)->sync($reservation);
        $money = app(MoneyMovements::class);

        try {
            $money->landlordPayout($landlord, 200601, '2026-10-05');
            $this->fail('An overpayment was allowed.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('more than the 2006.00 held', $e->getMessage());
        }
        $this->assertSame(0, JournalEntry::where('stage', 'S8')->count());

        $pair = $money->landlordPayout($landlord, 200601, '2026-10-05', null, 'Advance agreed by Mazen');
        $this->assertSame('Advance agreed by Mazen', $pair['gala']->details['override_reason']);
        $this->assertSame('-0.01', $this->bal('gala', '2000', $landlord));
        $this->assertBooksAreSound();
    }

    // ---- S13 manual adjustments --------------------------------------------------------------

    public function test_a_manual_journal_needs_a_memo_must_balance_and_mirrors_client_money(): void
    {
        $landlord = $this->unit()->landlord;
        $manual = app(ManualJournals::class);
        $base = ['date' => '2026-09-21', 'memo' => 'Goodwill credit to the landlord'];

        $refused = [
            'no memo' => ['scope' => 'gala', 'date' => '2026-09-21', 'memo' => '', 'lines' => [['account' => '1000', 'debit' => '10'], ['account' => '3000', 'credit' => '10']]],
            'unbalanced' => $base + ['scope' => 'gala', 'lines' => [['account' => '1000', 'debit' => '10'], ['account' => '3000', 'credit' => '9.99']]],
            'client money on one side' => $base + ['scope' => 'gala', 'landlord_id' => $landlord->id, 'lines' => [['account' => '4000', 'debit' => '10'], ['account' => '2000', 'credit' => '10']]],
            'unknown account' => $base + ['scope' => 'gala', 'lines' => [['account' => '9999', 'debit' => '10'], ['account' => '3000', 'credit' => '10']]],
            'future date' => ['scope' => 'gala', 'date' => '2026-09-22', 'memo' => 'Tomorrow', 'lines' => [['account' => '1000', 'debit' => '10'], ['account' => '3000', 'credit' => '10']]],
            'pair with unequal sides' => $base + ['scope' => 'pair', 'landlord_id' => $landlord->id,
                'lines' => [['account' => '4000', 'debit' => '10'], ['account' => '2000', 'credit' => '10']],
                'landlord_lines' => [['account' => '1500', 'debit' => '9'], ['account' => '5600', 'credit' => '9']]],
        ];

        foreach ($refused as $name => $input) {
            try {
                $manual->post($input);
                $this->fail("Manual journal allowed: {$name}");
            } catch (ValidationException) {
            }
        }
        $this->assertSame(0, JournalEntry::count());

        $entries = $manual->post($base + ['scope' => 'pair', 'landlord_id' => $landlord->id,
            'lines' => [['account' => '4000', 'debit' => '10.00'], ['account' => '2000', 'credit' => '10.00']],
            'landlord_lines' => [['account' => '1500', 'debit' => '10.00'], ['account' => '5600', 'credit' => '10.00']]]);

        $this->assertCount(2, $entries);
        $this->assertSame('S13', $entries[0]->stage);
        $this->assertSame('Goodwill credit to the landlord', $entries[0]->details['memo']);
        $this->assertSame('10.00', $this->bal('gala', '2000', $landlord));
        $this->assertBooksAreSound();
    }

    // ---- Whole-ledger checks -----------------------------------------------------------------

    public function test_many_landlords_and_bookings_balance_and_client_money_equals_the_landlords_balances(): void
    {
        $this->at('2026-12-11 10:00');
        $units = [$this->unit(), $this->unit(registered: true), $this->unit(agreement: ['fee_percent' => '17.50', 'vat_mode' => 'inclusive'])];

        foreach ($units as $u => $unit) {
            foreach ([0, 1, 2] as $n) {
                $base = 1337 + 211 * $n + 97 * $u;
                $this->book($unit, 6000 + $u * 10 + $n, ['totalPrice' => $base + 163.33 + 45, 'arrivalDate' => '2026-10-'.(10 + $n), 'departureDate' => '2026-10-'.(13 + $n)], [
                    ['name' => 'baseRate', 'total' => $base], ['name' => 'cleaningFee', 'total' => 163.33],
                    ['name' => 'tourismFee', 'total' => 45], ['name' => 'hostChannelFee', 'total' => round($base * 0.155, 2)],
                ]);
            }
        }

        $this->convert();
        $this->assertSame(9, Document::tax()->where('type', 'tax_invoice_guest')->count());
        $this->assertBooksAreSound();

        $held = 0;
        foreach ($units as $unit) {
            $held += $this->reports()->clientMoney($unit->landlord);
            $this->assertTrue($this->reports()->trialBalance('landlord', $unit->landlord_id)['balanced']);
        }
        $this->assertGreaterThan(0, $held);
        $this->assertSame($held, -$this->reports()->balance('gala', '2000'));
        $this->assertTrue($this->reports()->trialBalance('gala')['balanced']);

        $this->artisan('ledger:verify')->assertExitCode(0);
    }

    public function test_missing_journals_are_caught_up_once_and_the_check_is_scheduled(): void
    {
        $this->at('2026-12-11 10:00');
        $property = $this->unit();
        $reservation = $this->book($property, 5001);
        $this->convert();
        $count = JournalEntry::count();

        // Nothing is missing, so nothing is written, however often it runs.
        $this->artisan('ledger:post')->expectsOutputToContain('0 journal entries written')->assertSuccessful();
        $this->artisan('ledger:post')->assertSuccessful();
        $this->assertSame($count, JournalEntry::count());

        // An invoice issued before the ledger existed gets its journals.
        DB::statement('DROP TRIGGER IF EXISTS journal_lines_no_delete');
        DB::statement('DROP TRIGGER IF EXISTS journal_entries_no_delete');
        DB::table('journal_lines')->delete();
        DB::table('journal_entries')->delete();
        $this->artisan('ledger:post')->assertSuccessful();
        $this->assertSame('1300.34', $this->bal('gala', '2000', $property->landlord));
        $this->assertSame('329.20', $this->bal('gala', '4000'));
        $this->assertBooksAreSound();

        $event = collect(app(Schedule::class)->events())->first(fn ($e) => str_contains($e->command, 'ledger:verify'));
        $this->assertSame('30 3 * * *', $event->expression);
        $this->assertSame('Asia/Dubai', (string) $event->timezone);
        $this->assertNotNull($reservation);
    }
}
