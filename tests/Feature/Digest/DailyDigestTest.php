<?php

namespace Tests\Feature\Digest;

use App\Enums\Role;
use App\Mail\DailyDigestMail;
use App\Models\AuditLog;
use App\Services\Digest\DailyDigest;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\Bank\BuildsBank;
use Tests\Feature\Mcp\CallsMcp;
use Tests\TestCase;

/** Phase 10: the morning digest and the nightly schedule. */
class DailyDigestTest extends TestCase
{
    use BuildsBank;
    use CallsMcp;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpBank();
    }

    public function test_the_digest_says_what_happened_overnight_and_what_needs_a_person(): void
    {
        $this->stay(9001);
        $this->at('2026-10-19 03:00');
        $this->convert();

        $this->at('2026-10-19 07:00');
        $digest = app(DailyDigest::class)->build();

        $this->assertSame('2026-10-19', $digest['date']);
        $titles = array_column($digest['sections'], 'title');
        $this->assertContains('Overnight', $titles);
        $this->assertContains('Bank', $titles); // the first October cycles ended without a statement
        $overnight = $digest['sections'][array_search('Overnight', $titles, true)]['items'];
        $this->assertStringContainsString('1 booking(s) converted', $overnight[0]);

        $text = json_encode($digest);
        $this->assertStringNotContainsString('Amira Guest', $text, 'No guest data in the digest.');
        $this->assertStringNotContainsString('AE07', $text, 'No account numbers in the digest.');
        $this->assertStringNotContainsStringIgnoringCase('commission', $text);
    }

    public function test_it_is_emailed_to_the_owner_and_the_accountants_only(): void
    {
        Mail::fake();
        $operations = $this->userWithRole(Role::Operations);

        $this->artisan('digest:send --scheduled')->assertSuccessful();

        Mail::assertSent(DailyDigestMail::class, function (DailyDigestMail $mail) use ($operations) {
            return $mail->hasTo($this->owner->email) && $mail->hasTo($this->accountant->email) && ! $mail->hasTo($operations->email);
        });
        $this->assertSame(1, AuditLog::where('event', 'digest.sent')->count());

        $html = (new DailyDigestMail(app(DailyDigest::class)->build()))->render();
        $this->assertStringContainsString('Good morning', $html);
    }

    public function test_the_subject_says_whether_and_why_to_open_it(): void
    {
        $clear = ['date' => '2026-12-16', 'attention' => 0, 'sections' => [['title' => 'Overnight', 'items' => [], 'url' => null]]];
        $this->assertSame('✅ Gala Accounting: all clear · Wed 16 Dec', DailyDigestMail::subjectFor($clear));

        $busy = ['date' => '2026-12-16', 'attention' => 2, 'sections' => [
            ['title' => 'Overnight', 'items' => [], 'url' => null],
            ['title' => 'Blocked', 'items' => [], 'url' => null],
            ['title' => 'Bank', 'items' => [], 'url' => null],
            ['title' => 'AI assistant (MCP)', 'items' => [], 'url' => null],
        ]];
        $this->assertSame('⚠️ Gala Accounting: 2 things need you today (Blocked, Bank) · Wed 16 Dec', DailyDigestMail::subjectFor($busy));
    }

    public function test_the_digest_is_readable_through_the_mcp(): void
    {
        $this->mcpTokenFor($this->accountant, ['read']);
        $result = $this->toolOk('daily_digest');
        $this->assertArrayHasKey('sections', $result['data']);
    }

    public function test_the_nightly_schedule_runs_every_job_in_order(): void
    {
        $jobs = collect(app(Schedule::class)->events())->mapWithKeys(fn ($e) => [trim(preg_replace('/^.*artisan[\'"]?\s+/', '', $e->command)) => $e->expression]);

        $this->assertSame([
            'hostaway:sync --scheduled' => '0 2 * * *',
            'documents:proformas --scheduled' => '30 2 * * *',
            'documents:convert --scheduled' => '0 3 * * *',
            'ledger:verify' => '30 3 * * *',
            'documents:verify' => '45 3 * * *',
            'reconcile:run --scheduled' => '0 4 * * *',
            'statements:properties --scheduled' => '0 5 1 * *',
            'expenses:recurring --scheduled' => '0 6 * * *',
            'payables:monthly --scheduled' => '15 6 1 * *',
            'digest:send --scheduled' => '0 7 * * *',
            'bank:remind --scheduled' => '0 8 * * *',
        ], $jobs->sortBy(fn ($cron) => sprintf('%02d%02d', (int) explode(' ', $cron)[1], (int) explode(' ', $cron)[0]))->all());
    }
}
