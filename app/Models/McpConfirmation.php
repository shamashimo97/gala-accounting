<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A preview handed out by a financial tool. Committing needs its token within 15 minutes, once, with the same arguments. */
class McpConfirmation extends Model
{
    public const UPDATED_AT = null;

    public const MINUTES = 15;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['preview' => 'array', 'expires_at' => 'datetime', 'used_at' => 'datetime', 'created_at' => 'datetime'];
    }
}
