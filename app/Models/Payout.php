<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use LogicException;

/** A bank transfer of client money to a landlord, with its reference and proof. */
class Payout extends Model
{
    use Auditable;

    public const RECORDED = 'recorded';

    public const REVERSED = 'reversed';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['amount' => 'decimal:2', 'payable_before' => 'decimal:2', 'paid_on' => 'date'];
    }

    protected static function booted(): void
    {
        static::deleting(fn () => throw new LogicException('A payout is never deleted. Reverse it instead.'));
    }

    public function landlord(): BelongsTo
    {
        return $this->belongsTo(Landlord::class);
    }

    public function recordedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }

    public function attachments(): MorphMany
    {
        return $this->morphMany(Attachment::class, 'attachable');
    }
}
