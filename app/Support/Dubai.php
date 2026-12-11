<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use DateTimeInterface;

class Dubai
{
    public static function now(): CarbonImmutable
    {
        return CarbonImmutable::now(config('gala.timezone'));
    }

    /** Today's Dubai calendar date. */
    public static function today(): CarbonImmutable
    {
        return static::now()->startOfDay();
    }

    public static function format(?DateTimeInterface $timestamp, string $format = 'd M Y H:i'): string
    {
        return $timestamp ? CarbonImmutable::instance($timestamp)->setTimezone(config('gala.timezone'))->format($format) : '—';
    }
}
