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

    /** Roles that can write (and must set up 2FA when gala.require_two_factor is on). */
    public function canWrite(): bool
    {
        return $this !== self::ReadOnly;
    }
}
