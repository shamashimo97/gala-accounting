<?php

namespace App\Support;

/** Money is compared and summed in integer fils (AED × 100), never as floats. */
class Money
{
    public static function fils(int|float|string|null $amount): int
    {
        return (int) round(((float) $amount) * 100);
    }

    public static function decimal(int $fils): string
    {
        return number_format($fils / 100, 2, '.', '');
    }

    public static function format(int|float|string|null $amount): string
    {
        return number_format((float) $amount, 2);
    }
}
