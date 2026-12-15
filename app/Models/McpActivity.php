<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/** One MCP request: who, which tool, what was asked (secrets redacted), the outcome. Append-only. */
class McpActivity extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'mcp_activity';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['request' => 'array', 'response' => 'array', 'created_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('MCP activity is append-only.'));
        static::deleting(fn () => throw new LogicException('MCP activity is append-only.'));
    }

    public function token(): BelongsTo
    {
        return $this->belongsTo(ApiToken::class, 'api_token_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
