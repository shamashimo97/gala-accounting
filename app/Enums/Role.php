<?php

namespace App\Enums;

enum Role: string
{
    case SuperAdmin = 'super_admin';
    case Accountant = 'accountant';
    case Operations = 'operations';
    case ReadOnly = 'read_only';

    public function label(): string
    {
        return match ($this) {
            self::SuperAdmin => 'Super admin',
            self::Accountant => 'Accountant',
            self::Operations => 'Operations',
            self::ReadOnly => 'Read only',
        };
    }

    /** Anyone who can write must have 2FA enabled. */
    public function canWrite(): bool
    {
        return $this !== self::ReadOnly;
    }
}
