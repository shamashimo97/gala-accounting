<?php

namespace App\Models;

use App\Enums\AuditSource;
use App\Support\AuditContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use LogicException;

/**
 * Append-only. Rows can be inserted but never updated or deleted
 * (enforced here and by database triggers).
 */
class AuditLog extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'source' => AuditSource::class,
            'before' => 'array',
            'after' => 'array',
            'meta' => 'array',
            'created_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Audit log entries are immutable.'));
        static::deleting(fn () => throw new LogicException('Audit log entries cannot be deleted.'));
    }

    /**
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     * @param  array<string, mixed>  $meta
     */
    public static function record(
        string $event,
        ?Model $subject = null,
        array $before = [],
        array $after = [],
        array $meta = [],
        ?int $userId = null,
    ): self {
        $request = app()->bound('request') ? request() : null;
        $context = app(AuditContext::class);
        $isUi = $context->source() === AuditSource::Ui;

        // Every row written by an MCP call names the token that made it.
        if ($context->source() === AuditSource::Mcp && $context->token() !== null) {
            $meta = ['mcp_token' => $context->token()] + $meta;
        }

        // While a super admin views as someone, anything logged is theirs, noting whose view it was.
        $viewer = \App\Support\ViewAs::realUser();
        if ($viewer !== null && $userId === null) {
            $meta = $meta + ['viewing_as' => auth()->id()];
            $userId = $viewer->id;
        }

        return static::create([
            'user_id' => $userId ?? auth()->id(),
            'source' => $context->source(),
            'event' => $event,
            'auditable_type' => $subject?->getMorphClass(),
            'auditable_id' => $subject?->getKey(),
            'before' => $before ?: null,
            'after' => $after ?: null,
            'meta' => $meta ?: null,
            'ip_address' => $isUi || $context->source() === AuditSource::Mcp ? $request?->ip() : null,
            'user_agent' => $isUi ? mb_substr((string) $request?->userAgent(), 0, 255) ?: null : null,
        ]);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function auditable(): MorphTo
    {
        return $this->morphTo();
    }
}
