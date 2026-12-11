<?php

namespace App\Enums;

enum PropertyStatus: string
{
    case Active = 'active';
    case Inactive = 'inactive';
    case Onboarding = 'onboarding';
    case Offboarded = 'offboarded';

    public function label(): string
    {
        return ucfirst(str_replace('_', ' ', $this->value));
    }
}
