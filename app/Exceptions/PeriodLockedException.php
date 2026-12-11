<?php

namespace App\Exceptions;

use RuntimeException;

class PeriodLockedException extends RuntimeException
{
    public function __construct(public readonly string $period, public readonly string $entityType, public readonly ?int $entityId = null)
    {
        $entity = $entityId === null ? $entityType : "{$entityType} #{$entityId}";

        parent::__construct("Period {$period} is locked for {$entity}. Post a dated adjustment in an open period instead.");
    }
}
