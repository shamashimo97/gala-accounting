<?php

namespace App\Models;

use App\Enums\DiscrepancyStatus;
use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class Discrepancy extends Model
{
    use Auditable;

    public const HIGH = 'high';

    public const MEDIUM = 'medium';

    public const LOW = 'low';

    public const TYPES = [
        'breakdown_sum_mismatch' => 'Components do not add up to total guest paid',
        'payout_mismatch' => 'OTA deductions do not tie to the channel payout',
        'unclassified_finance_field' => 'Hostaway finance field not classified',
        'no_finance_breakdown' => 'No finance breakdown from Hostaway',
        'guest_vat_mismatch' => 'Guest VAT does not match the VAT rule',
        'changed_after_conversion' => 'Reservation changed after its tax invoice was issued',
    ];

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'status' => DiscrepancyStatus::class,
            'details' => 'array',
            'resolved_at' => 'datetime',
            'detected_at' => 'datetime',
            'last_detected_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::deleting(fn () => throw new LogicException('Discrepancies cannot be deleted. Resolve or accept them with a note.'));
    }

    public function scopeActive(Builder $query): void
    {
        $query->whereIn('status', [DiscrepancyStatus::Open, DiscrepancyStatus::Investigating]);
    }

    public function typeLabel(): string
    {
        return self::TYPES[$this->type] ?? $this->type;
    }

    public function reservation(): BelongsTo
    {
        return $this->belongsTo(Reservation::class);
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    public function resolvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by');
    }
}
