<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/** A property's owner statement for one calendar month: draft (live) → final (frozen, PDF). */
class PropertyStatement extends Model
{
    use Auditable;

    public const DRAFT = 'draft';

    public const FINAL = 'final';

    protected $guarded = [];

    protected $auditRedacted = ['payload'];

    protected function casts(): array
    {
        return [
            'owner_share' => 'decimal:2', 'future_owner_share' => 'decimal:2',
            'reconciliation' => 'array', 'reconciled_at' => 'datetime', 'finalised_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::deleting(function (self $statement) {
            if ($statement->status !== self::DRAFT) {
                throw new LogicException('A final property statement cannot be deleted.');
            }
        });
    }

    public static function numberFor(Property $property, string $period): string
    {
        return sprintf('PS-P%04d-%s', $property->id, $period);
    }

    /** The snapshot taken at finalisation. */
    public function data(): ?array
    {
        return $this->payload ? json_decode($this->payload, true) : null;
    }

    public function property(): BelongsTo
    {
        return $this->belongsTo(Property::class);
    }

    public function landlord(): BelongsTo
    {
        return $this->belongsTo(Landlord::class);
    }

    public function finalisedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'finalised_by');
    }
}
