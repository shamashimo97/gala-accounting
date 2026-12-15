<?php

namespace App\Mcp;

use RuntimeException;

/** A protocol-level error (unknown method, unknown tool, bad request), answered as a JSON-RPC error. */
class JsonRpcError extends RuntimeException
{
    public function __construct(int $code, string $message)
    {
        parent::__construct($message, $code);
    }
}
