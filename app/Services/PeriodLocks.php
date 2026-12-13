<?php

namespace App\Services;

use App\Exceptions\PeriodLockedException;
use App\Models\Discrepancy;
use App\Models\PeriodLock;
use App\Models\User;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PeriodLocks
{
    /**
     * The Dubai calendar month ("YYYY-MM") a date belongs to.
     *
     * A date string ("2026-10-31") is already a Dubai calendar date.
     * A timestamp is converted from its own timezone to Dubai first.
     */
    public function periodFor(DateTimeInterface|string $date): string
    {
        $tz = config('gala.timezone');

        if (is_string($date)) {
            return CarbonImmutable::parse($date, $tz)->format('Y-m');
        }

        return CarbonImmutable::instance($date)->setTimezone($tz)->format('Y-m');
    }

    public function isLocked(DateTimeInterface|string $date, string $entityType = PeriodLock::ENTITY_GALA, ?int $entityId = null): bool
    {
        return $this->isPeriodLocked($this->periodFor($date), $entityType, $entityId);
    }

    public function isPeriodLocked(string $period, string $entityType = PeriodLock::ENTITY_GALA, ?int $entityId = null): bool
    {
        return PeriodLock::query()->active()->where('period', $period)->forEntity($entityType, $entityId)->exists();
    }

    /** @throws PeriodLockedException */
    public function assertOpen(DateTimeInterface|string $date, string $entityType = PeriodLock::ENTITY_GALA, ?int $entityId = null): void
    {
        $period = $this->periodFor($date);

        if ($this->isPeriodLocked($period, $entityType, $entityId)) {
            throw new PeriodLockedException($period, $entityType, $entityId);
        }
    }

    public function lock(string $period, User $by, ?string $reason = null, string $entityType = PeriodLock::ENTITY_GALA, ?int $entityId = null): PeriodLock
    {
        $this->validate($period, $entityType, $entityId);

        return DB::transaction(function () use ($period, $by, $reason, $entityType, $entityId) {
            if ($this->isPeriodLocked($period, $entityType, $entityId)) {
                throw ValidationException::withMessages(['period' => "Period {$period} is already locked."]);
            }

            // [RULE] An open high-severity discrepancy blocks locking its period. One that belongs to no
            // particular month (a broken hash chain, a ledger that does not balance) blocks every period.
            $blocking = Discrepancy::active()->where('severity', Discrepancy::HIGH)
                ->where(fn ($q) => $q->where('period', $period)->orWhereNull('period'))
                ->when($entityType === PeriodLock::ENTITY_LANDLORD, fn ($q) => $q->where(fn ($w) => $w->where('landlord_id', $entityId)->orWhereNull('landlord_id')))
                ->count();

            if ($blocking > 0) {
                throw ValidationException::withMessages(['period' => $blocking === 1
                    ? "Period {$period} cannot be locked: 1 open high-severity discrepancy has to be resolved or accepted first."
                    : "Period {$period} cannot be locked: {$blocking} open high-severity discrepancies have to be resolved or accepted first."]);
            }

            // [RULE] A month is locked only when every statement cycle of every bank account in it is locked.
            $cycles = app(Bank\BankCycles::class)->monthBlockers($period);
            if ($cycles !== []) {
                throw ValidationException::withMessages(['period' => "Period {$period} cannot be locked: these bank cycles are not locked yet: ".implode(', ', $cycles).'.']);
            }

            return PeriodLock::create([
                'period' => $period,
                'entity_type' => $entityType,
                'entity_id' => $entityId,
                'reason' => $reason,
                'locked_by' => $by->id,
                'locked_at' => now(),
            ]);
        });
    }

    public function unlock(PeriodLock $lock, User $by, string $reason): PeriodLock
    {
        if (! $lock->isActive()) {
            throw ValidationException::withMessages(['period' => 'This lock has already been released.']);
        }

        if (trim($reason) === '') {
            throw ValidationException::withMessages(['unlock_reason' => 'A reason is required to unlock a period.']);
        }

        $lock->update([
            'unlocked_at' => now(),
            'unlocked_by' => $by->id,
            'unlock_reason' => $reason,
        ]);

        return $lock;
    }

    private function validate(string $period, string $entityType, ?int $entityId): void
    {
        if (! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $period)) {
            throw ValidationException::withMessages(['period' => 'Period must be a month in YYYY-MM format.']);
        }

        if (! in_array($entityType, [PeriodLock::ENTITY_GALA, PeriodLock::ENTITY_LANDLORD], true)
            || ($entityType === PeriodLock::ENTITY_LANDLORD) !== ($entityId !== null)) {
            throw ValidationException::withMessages(['entity_type' => 'Choose Gala Guests or a specific landlord.']);
        }

        $currentPeriod = CarbonImmutable::now(config('gala.timezone'))->format('Y-m');

        if ($period >= $currentPeriod) {
            throw ValidationException::withMessages(['period' => 'Only a month that has already ended (Dubai time) can be locked.']);
        }
    }
}
