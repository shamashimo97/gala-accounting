<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** The stored answer to a write, so a retried call with the same idempotency_key never posts twice. */
class McpIdempotencyKey extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['response' => 'array', 'created_at' => 'datetime'];
    }
}
