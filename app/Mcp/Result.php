<?php

namespace App\Mcp;

/** What a tool hands back: structured data and a one-line human summary. */
final class Result
{
    public function __construct(public mixed $data, public string $summary) {}

    public static function ok(mixed $data, string $summary): self
    {
        return new self($data, $summary);
    }
}
