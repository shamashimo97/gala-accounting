<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/** A landlord's owner statement for one calendar month: draft → final → locked. */
class Statement extends Model
{
    use Auditable;

    public const DRAFT = 'draft';

    public const FINAL = 'final';

    public const LOCKED = 'locked';

    protected $guarded = [];

    protected $auditRedacted = ['payload'];

    protected function casts(): array
    {
        return [
            'opening' => 'decimal:2', 'closing' => 'decimal:2', 'paid_out' => 'decimal:2',
            'finalised_at' => 'datetime', 'locked_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::deleting(function (self $statement) {
            if ($statement->status !== self::DRAFT) {
                throw new LogicException('A final statement cannot be deleted.');
            }
        });
    }

    /** The snapshot taken at finalisation. */
    public function data(): ?array
    {
        return $this->payload ? json_decode($this->payload, true) : null;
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
