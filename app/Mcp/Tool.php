<?php

namespace App\Mcp;

use Closure;

/**
 * One MCP tool: a thin wrapper over the same service the screen uses.
 *
 *   Tool::make('upsert_supplier', 'Create or update a supplier')
 *       ->scope('write:masterdata')->can('manage-expenses')
 *       ->args(['name!' => S::string('Legal name')])
 *       ->covers('SupplierController@store', 'SupplierController@update')
 *       ->handle(fn (array $a, Call $call) => Result::ok(...));
 */
final class Tool
{
    public string $scope = 'read';

    public ?string $ability = null;

    /** @var array<string, array> */
    public array $properties = [];

    /** @var list<string> */
    public array $required = [];

    /** @var list<string> controller actions this tool stands in for (parity test) */
    public array $covers = [];

    /** true, false, or fn(array $args): bool — whether the call needs a preview, then a confirm_token. */
    public bool|Closure $confirm = false;

    /** Builds the preview. Default: run the handler in a sandbox and roll everything back. */
    public ?Closure $preview = null;

    public Closure $handler;

    public bool $destructive = false;

    /** Whether the commit runs in one database transaction (off for long jobs that manage their own). */
    public bool $transactional = true;

    private function __construct(public string $name, public string $description) {}

    public static function make(string $name, string $description): self
    {
        return new self($name, $description);
    }

    public function scope(string $scope): self
    {
        $this->scope = $scope;

        return $this;
    }

    public function can(string $ability): self
    {
        $this->ability = $ability;

        return $this;
    }

    public function args(array $properties): self
    {
        [$this->properties, $this->required] = S::split($properties);

        return $this;
    }

    public function covers(string ...$actions): self
    {
        $this->covers = array_merge($this->covers, $actions);

        return $this;
    }

    public function confirm(bool|Closure $when = true): self
    {
        $this->confirm = $when;

        return $this;
    }

    public function preview(Closure $preview): self
    {
        $this->preview = $preview;

        return $this;
    }

    public function destructive(): self
    {
        $this->destructive = true;

        return $this;
    }

    public function ownTransactions(): self
    {
        $this->transactional = false;

        return $this;
    }

    public function handle(Closure $handler): self
    {
        $this->handler = $handler;

        return $this;
    }

    public function isWrite(): bool
    {
        return $this->scope !== 'read';
    }

    public function needsConfirmation(array $args): bool
    {
        return $this->confirm instanceof Closure ? (bool) ($this->confirm)($args) : $this->confirm;
    }

    public function mayConfirm(): bool
    {
        return $this->confirm !== false;
    }

    /** The tool as tools/list describes it, with the control arguments every write accepts. */
    public function definition(): array
    {
        $properties = $this->properties;

        if ($this->isWrite()) {
            $properties['idempotency_key'] = S::string('Optional. A retried call with the same key returns the first answer instead of acting twice.', 120);
        }

        if ($this->mayConfirm()) {
            $properties['dry_run'] = S::bool('Default true: return a preview and a confirm_token, change nothing.');
            $properties['confirm_token'] = S::string('From the preview (valid 15 minutes). Send it with the same arguments to commit.', 40);
        }

        $description = $this->description;
        if ($this->mayConfirm()) {
            $description .= ' Two-step: the first call returns a preview and a confirm_token; call again with the same arguments plus confirm_token to commit.';
        }

        return [
            'name' => $this->name,
            'description' => $description,
            'inputSchema' => array_filter([
                'type' => 'object',
                'properties' => (object) $properties,
                'required' => $this->required ?: null,
                'additionalProperties' => false,
            ], fn ($v) => $v !== null),
            'annotations' => [
                'readOnlyHint' => ! $this->isWrite(),
                'destructiveHint' => $this->destructive,
                'idempotentHint' => ! $this->isWrite(),
                'openWorldHint' => false,
            ],
        ];
    }
}
