<?php

namespace Tests\Feature\Money;

use App\Enums\Role;
use App\Models\DtcmRemittance;
use App\Models\JournalEntry;
use App\Services\Ledger\LedgerReports;
use App\Services\Reconciliation\TourismDirhamReconciliation;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** DTCM monthly upload: waived months with their notice, and payments made by card (Owner, 2026-12-19). */
class DtcmMonthlyUploadTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-19 10:00', 'Asia/Dubai'));
        Storage::fake('local');
        $this->actingAs($this->userWithRole(Role::SuperAdmin));
    }

    private function pdf(): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('dtcm.pdf', '%PDF-1.4 '.uniqid());
    }

    public function test_a_waived_month_is_recorded_with_its_notice_and_shows_as_waived(): void
    {
        $td = app(TourismDirhamReconciliation::class);
        foreach (['2026-08', '2026-09', '2026-10', '2026-11'] as $month) {
            $td->record(['kind' => 'waiver', 'period' => $month, 'paid_on' => '2026-12-01'], $this->pdf());
        }

        $report = $td->report('2026-08', '2026-12');
        $this->assertSame(['waived', 'waived', 'waived', 'waived', 'balanced'], array_column($report['periods'], 'status'));
        $this->assertSame([], $report['unbanked'], 'a waiver expects no bank payment');
        $this->assertSame(0, JournalEntry::count());

        $this->expectException(ValidationException::class);
        $td->record(['kind' => 'waiver', 'period' => '2026-08', 'paid_on' => '2026-12-01'], $this->pdf());
    }

    public function test_a_payment_on_the_owners_card_is_posted_without_waiting_for_a_bank_line_and_reverses_cleanly(): void
    {
        $td = app(TourismDirhamReconciliation::class);
        $r = $td->record(['kind' => 'payment', 'method' => 'owner', 'period' => '2026-12', 'amount' => '480.00', 'paid_on' => '2026-12-18', 'reference' => 'DTCM-DEC'], $this->pdf());

        $this->assertNotNull($r->journal_entry_id);
        $this->assertSame('-480.00', Money::decimal(app(LedgerReports::class)->balance('gala', '3000')));
        $this->assertSame('480.00', Money::decimal(app(LedgerReports::class)->balance('gala', '2100')));
        $report = $td->report('2026-12', '2026-12');
        $this->assertSame([], $report['unbanked']);
        $this->assertSame([], $report['unproven']);
        $this->assertSame(48000, $report['periods'][0]['remitted']);

        $td->reverse($r, 'Wrong month');
        $this->assertSame('0.00', Money::decimal(app(LedgerReports::class)->balance('gala', '2100')));
        $this->assertSame(DtcmRemittance::REVERSED, $r->fresh()->status);
    }

    public function test_a_company_card_payment_needs_a_card_account(): void
    {
        $this->expectException(ValidationException::class);
        app(TourismDirhamReconciliation::class)->record(['kind' => 'payment', 'method' => 'card', 'period' => '2026-12', 'amount' => '10.00', 'paid_on' => '2026-12-18', 'reference' => 'X'], $this->pdf());
    }

    public function test_the_screen_shows_the_monthly_upload(): void
    {
        $this->get(route('reconcile.tourism-dirham'))->assertOk()->assertSee('Monthly DTCM upload')->assertSee('Month waived by DTCM');
    }
}
