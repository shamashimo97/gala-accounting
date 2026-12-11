<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Exceptions\PeriodLockedException;
use App\Models\AuditLog;
use App\Models\PeriodLock;
use App\Services\PeriodLocks;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class PeriodLockTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-11 10:00', 'Asia/Dubai'));
    }

    public function test_locking_a_month_blocks_dates_in_it(): void
    {
        $locks = app(PeriodLocks::class);
        $locks->lock('2026-10', $this->userWithRole(Role::Accountant), 'VAT return filed');

        $this->assertTrue($locks->isLocked('2026-10-01'));
        $this->assertTrue($locks->isLocked('2026-10-31'));
        $this->assertFalse($locks->isLocked('2026-09-30'));
        $this->assertFalse($locks->isLocked('2026-11-01'));

        $locks->assertOpen('2026-11-01');

        $this->expectException(PeriodLockedException::class);
        $locks->assertOpen('2026-10-15');
    }

    public function test_month_boundaries_follow_dubai_time_not_utc(): void
    {
        $locks = app(PeriodLocks::class);
        $locks->lock('2026-10', $this->userWithRole(Role::Accountant));

        // 31 Oct 21:00 UTC is already 1 Nov 01:00 in Dubai: open.
        $this->assertFalse($locks->isLocked(CarbonImmutable::parse('2026-10-31 21:00', 'UTC')));
        // 30 Sep 21:00 UTC is 1 Oct 01:00 in Dubai: locked.
        $this->assertTrue($locks->isLocked(CarbonImmutable::parse('2026-09-30 21:00', 'UTC')));
        $this->assertSame('2026-11', $locks->periodFor(CarbonImmutable::parse('2026-10-31 20:00', 'UTC')));
    }

    public function test_gala_and_landlord_locks_are_independent(): void
    {
        $locks = app(PeriodLocks::class);
        $user = $this->userWithRole(Role::Accountant);

        $locks->lock('2026-10', $user, null, PeriodLock::ENTITY_LANDLORD, 7);

        $this->assertTrue($locks->isLocked('2026-10-10', PeriodLock::ENTITY_LANDLORD, 7));
        $this->assertFalse($locks->isLocked('2026-10-10', PeriodLock::ENTITY_LANDLORD, 8));
        $this->assertFalse($locks->isLocked('2026-10-10'));
    }

    public function test_cannot_lock_the_current_or_a_future_month_or_lock_twice(): void
    {
        $locks = app(PeriodLocks::class);
        $user = $this->userWithRole(Role::Accountant);

        foreach (['2026-12', '2027-01', '2026-13', 'october'] as $period) {
            try {
                $locks->lock($period, $user);
                $this->fail("Locked {$period}");
            } catch (ValidationException) {
            }
        }

        $locks->lock('2026-11', $user);

        $this->expectException(ValidationException::class);
        $locks->lock('2026-11', $user);
    }

    public function test_accountant_can_lock_but_only_super_admin_can_unlock_with_a_reason(): void
    {
        $accountant = $this->userWithRole(Role::Accountant);
        $admin = $this->userWithRole(Role::SuperAdmin);

        $this->actingAs($this->userWithRole(Role::Operations))->post('/period-locks', ['period' => '2026-10'])->assertForbidden();
        $this->actingAs($this->userWithRole(Role::ReadOnly))->post('/period-locks', ['period' => '2026-10'])->assertForbidden();

        $this->actingAs($accountant)->post('/period-locks', ['period' => '2026-10', 'reason' => 'Q3 VAT return filed'])->assertSessionHasNoErrors();
        $lock = PeriodLock::sole();
        $this->assertTrue($lock->isActive());
        $this->assertSame($accountant->id, $lock->locked_by);

        $this->actingAs($accountant)->post("/period-locks/{$lock->id}/unlock", ['unlock_reason' => 'Because I want to'])->assertForbidden();
        $this->actingAs($admin)->post("/period-locks/{$lock->id}/unlock", ['unlock_reason' => ''])->assertSessionHasErrors('unlock_reason');
        $this->assertTrue(app(PeriodLocks::class)->isLocked('2026-10-05'));

        $this->actingAs($admin)->post("/period-locks/{$lock->id}/unlock", ['unlock_reason' => 'Tax agent requested a correction'])->assertSessionHasNoErrors();
        $this->assertFalse(app(PeriodLocks::class)->isLocked('2026-10-05'));

        // History is kept and both actions are audited.
        $lock->refresh();
        $this->assertSame($admin->id, $lock->unlocked_by);
        $this->assertSame('Tax agent requested a correction', $lock->unlock_reason);
        $this->assertSame(['created', 'updated'], AuditLog::where('auditable_type', PeriodLock::class)->orderBy('id')->pluck('event')->all());

        // The month can be locked again afterwards.
        $this->actingAs($accountant)->post('/period-locks', ['period' => '2026-10'])->assertSessionHasNoErrors();
        $this->assertSame(2, PeriodLock::count());
    }
}
