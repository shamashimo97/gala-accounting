<?php

namespace App\Mcp;

/** Checks call arguments against a tool's JSON schema (types, required, enums, patterns, unknown keys). */
final class ArgumentValidator
{
    /** @return list<string> problems, empty when the arguments are fine */
    public function validate(array $schema, mixed $value, string $path = 'arguments'): array
    {
        $type = $schema['type'] ?? null;
        $types = is_array($type) ? $type : ($type === null ? [] : [$type]);

        if ($value === null) {
            return $types === [] || in_array('null', $types, true) ? [] : ["{$path} must not be null."];
        }

        if ($types !== [] && ! $this->matchesAny($types, $value)) {
            return ["{$path} must be ".implode(' or ', $types).'.'];
        }

        $problems = [];

        if (isset($schema['enum']) && ! in_array($value, $schema['enum'], true)) {
            $problems[] = "{$path} must be one of: ".implode(', ', $schema['enum']).'.';
        }

        if (is_string($value)) {
            if (isset($schema['pattern']) && ! preg_match('/'.str_replace('/', '\/', $schema['pattern']).'/u', $value)) {
                $problems[] = "{$path} is not in the expected format".(isset($schema['description']) ? " ({$schema['description']})" : '').'.';
            }
            if (isset($schema['maxLength']) && mb_strlen($value) > $schema['maxLength']) {
                $problems[] = "{$path} is longer than {$schema['maxLength']} characters.";
            }
        }

        if (is_array($value) && array_is_list($value) && in_array('array', $types, true)) {
            foreach ($value as $i => $item) {
                $problems = array_merge($problems, $this->validate($schema['items'] ?? [], $item, "{$path}[{$i}]"));
            }
        } elseif (is_array($value) && in_array('object', $types, true)) {
            $properties = (array) ($schema['properties'] ?? []);
            foreach ($schema['required'] ?? [] as $key) {
                if (! array_key_exists($key, $value) || $value[$key] === null || $value[$key] === '') {
                    $problems[] = "{$path}.{$key} is required.";
                }
            }
            foreach ($value as $key => $item) {
                if (isset($properties[$key])) {
                    $problems = array_merge($problems, $this->validate($properties[$key], $item, "{$path}.{$key}"));
                } elseif (($schema['additionalProperties'] ?? true) === false) {
                    $problems[] = "{$path}.{$key} is not a known argument.";
                }
            }
        }

        return $problems;
    }

    private function matchesAny(array $types, mixed $value): bool
    {
        foreach ($types as $type) {
            $ok = match ($type) {
                'string' => is_string($value),
                'integer' => is_int($value) || (is_float($value) && floor($value) === $value),
                'number' => is_int($value) || is_float($value),
                'boolean' => is_bool($value),
                'array' => is_array($value) && array_is_list($value),
                'object' => is_array($value) && ($value === [] || ! array_is_list($value)),
                'null' => $value === null,
                default => true,
            };
            if ($ok) {
                return true;
            }
        }

        return false;
    }
}
