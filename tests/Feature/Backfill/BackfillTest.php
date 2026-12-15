<?php

namespace Tests\Feature\Backfill;

use App\Enums\DocumentType;
use App\Enums\Role;
use App\Events\ReservationImported;
use App\Models\BackfillRun;
use App\Models\Document;
use App\Models\JournalEntry;
use App\Models\Landlord;
use App\Models\Reservation;
use App\Models\User;
use App\Services\Backfill\Backfill;
use App\Services\Documents\ProFormaService;
use App\Services\Ledger\LedgerReports;
use App\Support\Dubai;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Documents\BuildsInvoicing;
use Tests\Feature\Mcp\CallsMcp;
use Tests\TestCase;

/** Phase 9: replaying the books from 2026-10-01 as if the system had been live. */
class BackfillTest extends TestCase
{
    use BuildsInvoicing;
    use CallsMcp;
    use RefreshDatabase;

    private User $owner;

    /** @var list<Reservation> */
    private array $stays;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-15 10:00', 'Asia/Dubai'));
        $this->setUpInvoicing();
        $this->owner = $this->userWithRole(Role::SuperAdmin);
        $this->actingAs($this->owner);

        // Bookings synced from Hostaway before the system went live: nothing was issued for them yet.
        Event::fake([ReservationImported::class]);
        $landlord = $this->unit()->landlord;
        $this->stays = [
            $this->book($this->unit(landlord: $landlord), 7001, ['arrivalDate' => '2026-10-05', 'departureDate' => '2026-10-09']),
            $this->book($this->unit(landlord: $landlord), 7002, ['arrivalDate' => '2026-11-10', 'departureDate' => '2026-11-14', 'reservationDate' => '2026-10-20 12:00:00']),
            $this->book($this->unit(), 7003, ['arrivalDate' => '2026-12-01', 'departureDate' => '2026-12-04', 'reservationDate' => '2026-11-15 09:00:00']),
        ];
        $this->assertSame(0, Document::count());
    }

    private function backfill(): Backfill
    {
        return app(Backfill::class);
    }

    public function test_a_dry_run_reports_everything_and_keeps_nothing_but_its_report(): void
    {
        $readiness = $this->backfill()->readiness();
        $this->assertTrue($readiness['ok'], json_encode($readiness['blockers']));
        $this->assertSame('2026-10-01', $readiness['resume_from']);

        $run = $this->backfill()->dryRun(by: $this->owner);

        $this->assertTrue($run->passed(), json_encode($run->report));
        $this->assertSame(76, $run->report['days']); // 1 Oct to 15 Dec
        $this->assertSame(3, $run->report['documents'][DocumentType::TaxInvoiceGuest->value]);
        $this->assertSame(3, $run->report['documents'][DocumentType::TaxInvoiceFee->value]);
        $this->assertSame([], $run->report['mirror_failures']);
        $this->assertSame(0, $run->report['out_of_date_entries']);
        $this->assertArrayHasKey('S2', $run->report['journals_by_stage']);

        // Nothing but the report was kept.
        $this->assertSame(0, Document::count());
        $this->assertSame(0, JournalEntry::count());
        $this->assertFalse(Dubai::isReplaying());
        $this->assertSame('2026-12-15', Dubai::today()->toDateString());
    }

    public function test_a_commit_needs_a_clean_dry_run_of_the_same_range(): void
    {
        try {
            $this->backfill()->commit();
            $this->fail('Committed without a dry run.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('dry run', $e->getMessage());
        }

        $this->backfill()->dryRun(to: '2026-11-30');
        $this->expectException(ValidationException::class);
        $this->backfill()->commit(); // different range
    }

    public function test_the_committed_books_look_as_if_the_system_had_been_live(): void
    {
        $this->backfill()->dryRun();
        $run = $this->backfill()->commit(by: $this->owner);

        $this->assertTrue($run->passed(), json_encode($run->report));
        $this->assertSame('2026-12-15', $run->last_day->toDateString());

        // Every tax invoice is dated on its conversion day, and serials follow dates without gaps.
        $guest = Document::where('type', DocumentType::TaxInvoiceGuest)->orderBy('id')->get();
        $this->assertCount(3, $guest);
        foreach ($guest as $invoice) {
            $proForma = Document::where('reservation_id', $invoice->reservation_id)->where('type', DocumentType::ProFormaGuest)->orderByDesc('version')->first();
            $this->assertSame($proForma->conversion_due_date->toDateString(), $invoice->issue_date->toDateString());
            $this->assertLessThanOrEqual($proForma->date_of_supply->toDateString(), $proForma->issue_date->toDateString());
            // The record still shows when it was really written.
            $this->assertSame('2026-12-15', Dubai::format($invoice->created_at, 'Y-m-d'));
        }
        $this->assertSame($guest->sortBy('issue_date')->pluck('id')->all(), $guest->sortBy('id')->pluck('id')->all());

        // Each stage on its own date: S2 at the date of supply, S3 at the conversion date.
        foreach ($this->stays as $stay) {
            $s2 = JournalEntry::where('reservation_id', $stay->id)->where('stage', 'S2')->where('book', 'gala')->sole();
            $invoice = $guest->firstWhere('reservation_id', $stay->id);
            $this->assertSame($invoice->date_of_supply->toDateString(), $s2->entry_date->toDateString());
            $s3 = JournalEntry::where('reservation_id', $stay->id)->whereIn('stage', ['S3b', 'S3c'])->get();
            $this->assertNotEmpty($s3);
            $s3->each(fn (JournalEntry $e) => $this->assertSame($invoice->issue_date->toDateString(), $e->entry_date->toDateString()));
        }

        foreach (Landlord::all() as $landlord) {
            $this->assertTrue(app(LedgerReports::class)->mirror($landlord)['ok']);
        }

        // Done: nothing left to replay, and running it again changes nothing.
        $this->assertSame('2026-12-16', $this->backfill()->resumeFrom());
        $count = Document::count();
        $this->travelTo(CarbonImmutable::parse('2026-12-16 10:00', 'Asia/Dubai'));
        $again = $this->backfill()->dryRun(to: '2026-12-16');
        $this->assertTrue($again->passed(), json_encode($again->report));
        $this->assertSame(1, $again->report['days']);
        $this->assertSame($count, Document::count());
    }

    public function test_it_refuses_once_live_invoicing_has_started(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-10-20 03:00', 'Asia/Dubai'));
        $this->convert(); // the live job ran on 20 Oct, but bookings have no pro forma: nothing issued
        $this->assertTrue($this->backfill()->readiness()['ok']);

        app(ProFormaService::class)->sync($this->stays[0]);
        $this->convert();
        $this->travelTo(CarbonImmutable::parse('2026-12-15 10:00', 'Asia/Dubai'));
        $this->assertNotEmpty(Document::tax()->count());

        $readiness = $this->backfill()->readiness();
        $this->assertFalse($readiness['ok']);
        $this->assertStringContainsString('already issued', implode(' ', $readiness['blockers']));
        $this->assertSame('refused', $this->backfill()->dryRun()->status);
    }

    public function test_through_the_mcp_with_preview_and_confirm(): void
    {
        $this->mcpTokenFor($this->owner, ['admin']);

        $ready = $this->toolOk('backfill_readiness');
        $this->assertTrue($ready['data']['ok']);

        $preview = $this->toolOk('backfill_commit');
        $this->assertTrue($preview['preview']);
        $this->assertTrue($preview['data']['ok']);
        $this->assertSame(0, Document::count());

        $done = $this->toolOk('backfill_commit', ['confirm_token' => $preview['confirm_token']]);
        $this->assertTrue($done['data']['ok'], json_encode($done));
        $this->assertSame(3, Document::where('type', DocumentType::TaxInvoiceGuest)->count());
        $this->assertSame(2, BackfillRun::count());
    }

    public function test_the_backfill_screen(): void
    {
        $this->get(route('backfill.index'))->assertOk()->assertSee('Readiness')->assertSee('2026-10-01');
        $this->post(route('backfill.dry-run'))->assertRedirect();
        $run = BackfillRun::sole();
        $this->get(route('backfill.show', $run))->assertOk()->assertSee('Passed every day');
        $this->post(route('backfill.commit'))->assertRedirect(route('backfill.show', BackfillRun::latest('id')->first()));
        $this->assertSame(3, Document::where('type', DocumentType::TaxInvoiceGuest)->count());

        $this->actingAs($this->userWithRole(Role::Accountant))->get(route('backfill.index'))->assertForbidden();
    }
}
