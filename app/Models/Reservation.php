<?php

namespace App\Models;

use App\Enums\DiscrepancyStatus;
use App\Enums\ReservationStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

/**
 * A Hostaway reservation as last synced. The raw truth is in its snapshots; this row and its
 * breakdown lines are derived from the latest one and are rewritten on every change.
 */
class Reservation extends Model
{
    public const BREAKDOWN_TIES = 'ties';

    public const BREAKDOWN_FLAGGED = 'flagged';

    public const BREAKDOWN_NOT_APPLICABLE = 'not_applicable';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'status' => ReservationStatus::class,
            'total_guest_paid' => 'decimal:2',
            'expected_payout' => 'decimal:2',
            'booked_at' => 'datetime',
            'cancelled_on' => 'date',
            'check_in' => 'date',
            'check_out' => 'date',
            'first_seen_at' => 'datetime',
            'last_synced_at' => 'datetime',
            'channel_assigned_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::deleting(fn () => throw new LogicException('Reservations cannot be deleted.'));
    }

    public function listing(): BelongsTo
    {
        return $this->belongsTo(HostawayListing::class, 'hostaway_listing_id', 'hostaway_listing_id');
    }

    /** Leaves out bookings on listings flagged internal-only (test or log listings): they are never invoiced. */
    public function scopeInvoiceable($query)
    {
        return $query->whereNotIn('hostaway_listing_id', HostawayListing::where('internal_only', true)->select('hostaway_listing_id'));
    }

    /** The property is resolved through the listing mapping, so mapping a listing later fixes its reservations. */
    public function property(): ?Property
    {
        return $this->listing?->property;
    }

    public function channel(): BelongsTo
    {
        return $this->belongsTo(Channel::class);
    }

    public function documents(): HasMany
    {
        return $this->hasMany(Document::class);
    }

    /** Who put this booking under a booking agent by hand, if anyone. */
    public function channelAssignedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'channel_assigned_by');
    }

    public function lines(): HasMany
    {
        return $this->hasMany(ReservationLine::class)->orderBy('sort');
    }

    public function snapshots(): HasMany
    {
        return $this->hasMany(ReservationSnapshot::class)->orderByDesc('id');
    }

    public function latestSnapshot(): BelongsTo
    {
        return $this->belongsTo(ReservationSnapshot::class, 'latest_snapshot_id');
    }

    public function discrepancies(): HasMany
    {
        return $this->hasMany(Discrepancy::class)->orderByDesc('id');
    }

    /** [RULE] An open high-severity discrepancy blocks conversion for the reservation (enforced in phase 4). */
    public function hasBlockingDiscrepancy(): bool
    {
        return $this->discrepancies()
            ->where('severity', Discrepancy::HIGH)
            ->whereIn('status', [DiscrepancyStatus::Open, DiscrepancyStatus::Investigating])
            ->exists();
    }
}
