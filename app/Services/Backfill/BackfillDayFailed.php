<?php

namespace App\Services\Backfill;

use RuntimeException;

/** Thrown inside a committed day's transaction when the mirror check fails, so that day is rolled back. */
class BackfillDayFailed extends RuntimeException
{
    public function __construct(public array $result)
    {
        parent::__construct('Mirror check failed for: '.implode(', ', $result[2]));
    }
}
