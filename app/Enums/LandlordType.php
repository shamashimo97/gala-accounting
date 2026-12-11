<?php

namespace App\Enums;

enum LandlordType: string
{
    case Individual = 'individual';
    case Company = 'company';

    public function label(): string
    {
        return ucfirst(str_replace('_', ' ', $this->value));
    }
}
