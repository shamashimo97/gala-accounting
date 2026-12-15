<?php

namespace App\Mcp;

/**
 * JSON Schema snippets for tool arguments. A key ending in "!" is required:
 * ['landlord_id!' => S::int('Landlord id'), 'note' => S::string()].
 */
final class S
{
    public static function string(string $description = '', ?int $max = null): array
    {
        return array_filter(['type' => 'string', 'description' => $description, 'maxLength' => $max], fn ($v) => $v !== null && $v !== '');
    }

    public static function text(string $description = ''): array
    {
        return self::string($description, 5000);
    }

    public static function int(string $description = ''): array
    {
        return array_filter(['type' => 'integer', 'description' => $description]);
    }

    public static function bool(string $description = ''): array
    {
        return array_filter(['type' => 'boolean', 'description' => $description]);
    }

    public static function number(string $description = ''): array
    {
        return array_filter(['type' => 'number', 'description' => $description]);
    }

    /** Money as a decimal string in AED, two places at most ("1234.50"). */
    public static function money(string $description = 'Amount in AED, as a decimal string such as "1234.50"'): array
    {
        return ['type' => 'string', 'pattern' => '^-?\d{1,11}(\.\d{1,2})?$', 'description' => $description];
    }

    public static function date(string $description = 'Date, YYYY-MM-DD (Dubai)'): array
    {
        return ['type' => 'string', 'pattern' => '^\d{4}-\d{2}-\d{2}$', 'description' => $description];
    }

    public static function month(string $description = 'Month, YYYY-MM'): array
    {
        return ['type' => 'string', 'pattern' => '^\d{4}-(0[1-9]|1[0-2])$', 'description' => $description];
    }

    /** @param  list<string>  $values */
    public static function enum(array $values, string $description = ''): array
    {
        return array_filter(['type' => 'string', 'enum' => array_values($values), 'description' => $description]);
    }

    public static function list(array $items, string $description = ''): array
    {
        return array_filter(['type' => 'array', 'items' => $items, 'description' => $description]);
    }

    public static function object(array $properties = [], string $description = '', bool $open = false): array
    {
        [$props, $required] = self::split($properties);

        return array_filter([
            'type' => 'object',
            'description' => $description,
            'properties' => $props ?: null,
            'required' => $required ?: null,
            'additionalProperties' => $open,
        ], fn ($v) => $v !== null && $v !== '');
    }

    /** @return array{0: array<string, array>, 1: list<string>} */
    public static function split(array $properties): array
    {
        $props = [];
        $required = [];

        foreach ($properties as $key => $schema) {
            if (str_ends_with($key, '!')) {
                $key = substr($key, 0, -1);
                $required[] = $key;
            }
            $props[$key] = $schema;
        }

        return [$props, $required];
    }
}
