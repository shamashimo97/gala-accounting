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
        $isUi = app(AuditContext::class)->source() === AuditSource::Ui;

        return static::create([
            'user_id' => $userId ?? auth()->id(),
            'source' => app(AuditContext::class)->source(),
            'event' => $event,
            'auditable_type' => $subject?->getMorphClass(),
            'auditable_id' => $subject?->getKey(),
            'before' => $before ?: null,
            'after' => $after ?: null,
            'meta' => $meta ?: null,
            'ip_address' => $isUi ? $request?->ip() : null,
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
