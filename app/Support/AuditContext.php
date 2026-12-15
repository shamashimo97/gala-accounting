<?php

namespace App\Support;

use App\Enums\AuditSource;

/**
 * Holds where the current unit of work came from, so every audit row
 * can record its source (ui / mcp / sync / scheduler / console).
 */
class AuditContext
{
    private AuditSource $source = AuditSource::Console;

    /** For MCP calls: the API token's name and id, written into every audit row's meta. */
    private ?array $token = null;

    public function source(): AuditSource
    {
        return $this->source;
    }

    public function setSource(AuditSource $source): void
    {
        $this->source = $source;
    }

    public function setToken(?int $id, ?string $name): void
    {
        $this->token = $id === null ? null : ['id' => $id, 'name' => $name];
    }

    /** @return array{id: int, name: ?string}|null */
    public function token(): ?array
    {
        return $this->token;
    }

    /**
     * Run a callback with a different source, then restore the previous one.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public function runAs(AuditSource $source, callable $callback): mixed
    {
        $previous = $this->source;
        $this->source = $source;

        try {
            return $callback();
        } finally {
            $this->source = $previous;
        }
    }
}
