<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A locked month for one entity: Gala Guests' own ledger ("gala") or one
 * landlord sub-ledger ("landlord" + entity_id). Rows are kept after an
 * unlock so the lock history is never lost.
 */
class PeriodLock extends Model
{
    use Auditable;

    public const ENTITY_GALA = 'gala';

    public const ENTITY_LANDLORD = 'landlord';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'locked_at' => 'datetime',
            'unlocked_at' => 'datetime',
        ];
    }

    public function scopeActive(Builder $query): void
    {
        $query->whereNull('unlocked_at');
    }

    public function scopeForEntity(Builder $query, string $entityType, ?int $entityId): void
    {
        $query->where('entity_type', $entityType)
            ->when($entityId === null, fn ($q) => $q->whereNull('entity_id'), fn ($q) => $q->where('entity_id', $entityId));
    }

    public function isActive(): bool
    {
        return $this->unlocked_at === null;
    }

    public function lockedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'locked_by');
    }

    public function unlockedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'unlocked_by');
    }
}
