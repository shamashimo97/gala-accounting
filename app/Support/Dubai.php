<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use Closure;
use DateTimeInterface;

class Dubai
{
    /** Set only while the backfill replays a past day: the business date the books see. */
    private static ?CarbonImmutable $businessDay = null;

    /**
     * The current business time in Dubai. Accounting dates (issue dates, entry dates, "today") come from
     * here. Record timestamps (created_at, issued_at) keep using the real clock, so a backfilled record
     * still shows when it was really written.
     */
    public static function now(): CarbonImmutable
    {
        return static::$businessDay ?? CarbonImmutable::now(config('gala.timezone'));
    }

    /** Today's Dubai calendar date. */
    public static function today(): CarbonImmutable
    {
        return static::now()->startOfDay();
    }

    /** Run $work as if it were 03:00 Dubai time on $date (backfill only). */
    public static function replay(string $date, Closure $work): mixed
    {
        $previous = static::$businessDay;
        static::$businessDay = CarbonImmutable::parse($date.' 03:00', config('gala.timezone'));

        try {
            return $work();
        } finally {
            static::$businessDay = $previous;
        }
    }

    public static function isReplaying(): bool
    {
        return static::$businessDay !== null;
    }

    public static function format(?DateTimeInterface $timestamp, string $format = 'd M Y H:i'): string
    {
        return $timestamp ? CarbonImmutable::instance($timestamp)->setTimezone(config('gala.timezone'))->format($format) : '—';
    }
}
