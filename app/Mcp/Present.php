<?php

namespace App\Mcp;

use BackedEnum;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use DateTimeInterface;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Pagination\AbstractPaginator;
use Illuminate\Support\Collection;
use UnitEnum;

/**
 * Turns models and service results into plain JSON: dates as YYYY-MM-DD, timestamps as ISO 8601 in
 * Dubai time, enums as their value. Identity documents are never returned and IBANs only by their
 * last four characters.
 */
final class Present
{
    private const REDACT = ['id_document_ref', 'token_hash', 'password', 'two_factor_secret', 'two_factor_recovery_codes', 'remember_token', 'payload'];

    private const MASK = ['bank_iban', 'iban'];

    public static function value(mixed $value, int $depth = 0): mixed
    {
        if ($depth > 8) {
            return null;
        }

        return match (true) {
            $value instanceof Model => self::model($value, depth: $depth),
            $value instanceof AbstractPaginator => ['items' => self::value($value->getCollection(), $depth + 1), 'total' => method_exists($value, 'total') ? $value->total() : null],
            $value instanceof Collection => $value->map(fn ($v) => self::value($v, $depth + 1))->all(),
            $value instanceof CarbonInterface => self::date($value),
            $value instanceof DateTimeInterface => self::date(CarbonImmutable::instance($value)),
            $value instanceof BackedEnum => $value->value,
            $value instanceof UnitEnum => $value->name,
            $value instanceof Arrayable => self::value($value->toArray(), $depth + 1),
            is_array($value) => self::array($value, $depth),
            is_object($value) => self::value((array) $value, $depth + 1),
            default => $value,
        };
    }

    /** @param  list<string>|null  $only */
    public static function model(Model $model, ?array $only = null, int $depth = 0): array
    {
        $out = [];
        $hidden = $model->getHidden();
        $keys = $only ?? array_keys($model->getAttributes());

        foreach ($keys as $key) {
            if (in_array($key, $hidden, true) && ! in_array($key, self::MASK, true)) {
                continue;
            }
            if (in_array($key, self::REDACT, true)) {
                continue;
            }
            $raw = in_array($key, self::MASK, true) ? $model->getAttributes()[$key] ?? null : $model->getAttribute($key);
            $out[$key] = in_array($key, self::MASK, true) ? self::mask($raw) : self::value($raw, $depth + 1);
        }

        foreach ($model->getRelations() as $name => $relation) {
            $out[$name] = self::value($relation, $depth + 1);
        }

        return $out;
    }

    /** A bank account, IBAN masked. */
    public static function bank(Model $account): array
    {
        return self::model($account);
    }

    public static function mask(?string $value): ?string
    {
        if ($value === null || $value === '') {
            return $value;
        }

        return str_repeat('•', max(0, mb_strlen($value) - 4)).mb_substr($value, -4);
    }

    private static function array(array $value, int $depth): array
    {
        $out = [];
        foreach ($value as $key => $item) {
            if (is_string($key) && in_array($key, self::REDACT, true) && $key !== 'payload') {
                continue;
            }
            $out[$key] = is_string($key) && in_array($key, self::MASK, true) && is_string($item) ? self::mask($item) : self::value($item, $depth + 1);
        }

        return $out;
    }

    private static function date(CarbonInterface $date): string
    {
        // A date with no time of day is a business date; anything else is a moment, shown in Dubai time.
        return $date->format('H:i:s') === '00:00:00' && $date->getTimezone()->getName() !== config('gala.timezone') && $date->utcOffset() === 0
            ? $date->format('Y-m-d')
            : $date->copy()->setTimezone(config('gala.timezone'))->toIso8601String();
    }
}
