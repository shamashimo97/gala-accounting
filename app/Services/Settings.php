<?php

namespace App\Services;

use App\Models\Setting;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use InvalidArgumentException;

/**
 * Compliance switches and other configurable values. Definitions (type,
 * allowed values, default) live in config/gala.php; overrides live in the
 * settings table and every change is audited.
 */
class Settings
{
    /** @var array<string, mixed>|null */
    private ?array $stored = null;

    /** @return array<string, array<string, mixed>> */
    public function definitions(): array
    {
        return config('gala.settings');
    }

    public function get(string $key): mixed
    {
        $definition = $this->definition($key);
        $this->stored ??= Setting::query()->pluck('value', 'key')->all();

        return array_key_exists($key, $this->stored) ? $this->stored[$key] : $definition['default'];
    }

    /**
     * Save several settings at once, all or none, with the same checks as the Settings screen.
     *
     * @param  array<string, mixed>  $values
     * @return array<string, array{from: mixed, to: mixed}> what changed
     */
    public function saveMany(array $values): array
    {
        $rules = [];
        $labels = [];
        foreach ($values as $key => $value) {
            $definition = $this->definition($key);
            $rules["settings.{$key}"] = $definition['type'] === 'percent'
                ? ['required', 'numeric', 'min:0', 'max:99.99']
                : $this->rules($definition);
            $labels["settings.{$key}"] = $definition['label'];
        }

        $validated = Validator::make(['settings' => $values], $rules, [], $labels)->validate()['settings'] ?? [];
        $changes = [];

        DB::transaction(function () use ($validated, &$changes) {
            foreach ($validated as $key => $value) {
                $before = $this->get($key);
                $this->set($key, $value);
                if ($this->get($key) !== $before) {
                    $changes[$key] = ['from' => $before, 'to' => $this->get($key)];
                }
            }
        });

        return $changes;
    }

    /** Forget cached values, e.g. after a rolled-back preview. */
    public function flush(): void
    {
        $this->stored = null;
    }

    /** @return array<string, mixed> */
    public function all(): array
    {
        return collect($this->definitions())->map(fn ($definition, $key) => $this->get($key))->all();
    }

    public function set(string $key, mixed $value): void
    {
        $definition = $this->definition($key);
        $value = $this->normalise($definition, $value);

        Validator::make(['value' => $value], ['value' => $this->rules($definition)], [], ['value' => $definition['label']])->validate();

        if ($this->get($key) === $value) {
            return;
        }

        $setting = Setting::firstOrNew(['key' => $key]);
        $setting->value = $value;
        $setting->updated_by = auth()->id();
        $setting->save();

        $this->stored = null;
    }

    /** @return list<mixed> */
    public function rules(array $definition): array
    {
        return match ($definition['type']) {
            'enum' => ['required', 'string', 'in:'.implode(',', array_keys($definition['options']))],
            'int' => ['required', 'integer', 'min:'.($definition['min'] ?? 0), 'max:'.($definition['max'] ?? PHP_INT_MAX)],
            'percent' => ['required', 'string', 'regex:/^\d{1,2}\.\d{2}$/'],
            'money' => ['required', 'regex:/^\d{1,6}(\.\d{1,2})?$/'],
            'bool' => ['required', 'boolean'],
        };
    }

    private function normalise(array $definition, mixed $value): mixed
    {
        return match ($definition['type']) {
            'int' => is_numeric($value) && (string) (int) $value === (string) $value ? (int) $value : $value,
            'percent', 'money' => is_numeric($value) ? number_format((float) $value, 2, '.', '') : $value,
            'bool' => filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? $value,
            default => $value,
        };
    }

    /** @return array<string, mixed> */
    private function definition(string $key): array
    {
        return $this->definitions()[$key] ?? throw new InvalidArgumentException("Unknown setting [{$key}].");
    }
}
