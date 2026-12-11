<?php

namespace App\Services\Documents;

use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Hands out the next number of a series.
 *
 * [RULE] No gaps, no reuse, no reordering. The number is taken by incrementing the series' counter row
 * inside the caller's database transaction: the write locks the row until the transaction ends, and a
 * rollback gives the number back. The unique index on documents (series, number, version) is the backstop.
 */
class SerialAllocator
{
    private const LOCK = '_issuing_lock';

    /** Take the global issuing lock: one document-issuing transaction at a time, so order is preserved. */
    public function lock(): void
    {
        $this->assertInTransaction();
        $this->ensure(self::LOCK);
        DB::table('serial_counters')->where('series', self::LOCK)->update(['updated_at' => now()]);
    }

    public function next(string $series): int
    {
        $this->assertInTransaction();
        $this->ensure($series);
        DB::table('serial_counters')->where('series', $series)->update(['last_number' => DB::raw('last_number + 1'), 'updated_at' => now()]);

        return (int) DB::table('serial_counters')->where('series', $series)->value('last_number');
    }

    private function ensure(string $series): void
    {
        DB::table('serial_counters')->insertOrIgnore(['series' => $series, 'last_number' => 0, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function assertInTransaction(): void
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Serial numbers can only be taken inside a database transaction.');
        }
    }
}
