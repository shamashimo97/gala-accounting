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

    /** value × basis points ÷ divisor, rounded half up (half away from zero). 5% of x = ratio(x, 500, 10000). */
    public static function ratio(int $fils, int $numerator, int $divisor): int
    {
        $product = abs($fils) * $numerator;
        $rounded = intdiv(2 * $product + $divisor, 2 * $divisor);

        return $fils < 0 ? -$rounded : $rounded;
    }

    /** "5.00" → 500 basis points. */
    public static function basisPoints(int|float|string $percent): int
    {
        return (int) round(((float) $percent) * 100);
    }

    /**
     * Split a total across signed weights so the parts add up to the total exactly (largest remainder).
     *
     * @param  array<int|string, int>  $weights
     * @return array<int|string, int>
     */
    public static function allocate(int $total, array $weights): array
    {
        $sum = array_sum($weights);

        if ($sum === 0 || $total === 0) {
            return array_map(fn () => 0, $weights);
        }

        $parts = [];
        $fractions = [];

        foreach ($weights as $key => $weight) {
            $exact = $total * $weight / $sum;
            $parts[$key] = (int) floor($exact);
            $fractions[$key] = $exact - floor($exact);
        }

        arsort($fractions);
        $left = $total - array_sum($parts);

        foreach (array_keys($fractions) as $key) {
            if ($left <= 0) {
                break;
            }
            $parts[$key]++;
            $left--;
        }

        return $parts;
    }

    public static function format(int|float|string|null $amount): string
    {
        return number_format((float) $amount, 2);
    }
}
