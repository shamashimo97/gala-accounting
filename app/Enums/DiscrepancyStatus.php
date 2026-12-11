<?php

namespace App\Enums;

enum DiscrepancyStatus: string
{
    case Open = 'open';
    case Investigating = 'investigating';
    case Resolved = 'resolved';
    case Accepted = 'accepted';

    public function label(): string
    {
        return ucfirst($this->value);
    }

    /** Open and investigating discrepancies still block. */
    public function isActive(): bool
    {
        return $this === self::Open || $this === self::Investigating;
    }
}
