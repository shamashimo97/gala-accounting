<?php

namespace App\Enums;

enum VatMode: string
{
    case Exclusive = 'exclusive';
    case Inclusive = 'inclusive';

    public function label(): string
    {
        return ucfirst(str_replace('_', ' ', $this->value));
    }
}
