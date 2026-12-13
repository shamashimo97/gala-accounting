<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use LogicException;

/** Gapless running numbers for journals, expenses and payouts. Must be called inside a transaction. */
class Sequence
{
    public static function next(string $series): int
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Running numbers can only be taken inside a database transaction.');
        }

        DB::table('journal_counters')->insertOrIgnore(['series' => $series, 'last_number' => 0]);
        DB::table('journal_counters')->where('series', $series)->update(['last_number' => DB::raw('last_number + 1')]);

        return (int) DB::table('journal_counters')->where('series', $series)->value('last_number');
    }
}
