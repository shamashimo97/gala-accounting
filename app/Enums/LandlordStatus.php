<?php

namespace App\Enums;

enum LandlordStatus: string
{
    case Active = 'active';
    case Inactive = 'inactive';
    case Offboarded = 'offboarded';

    public function label(): string
    {
        return ucfirst(str_replace('_', ' ', $this->value));
    }
}
