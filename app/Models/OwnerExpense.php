<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** An expense or extra charged to an owner on their property statement. Statement only: never in the ledger. */
class OwnerExpense extends Model
{
    use Auditable;

    protected $guarded = [];

    protected $auditRedacted = ['payload'];

    protected function casts(): array
    {
        return ['expense_date' => 'date', 'amount' => 'decimal:2', 'hidden_in_hostaway' => 'boolean', 'excluded' => 'boolean', 'payload' => 'array', 'last_synced_at' => 'datetime'];
    }

    /** The property it belongs to: set by hand, else through the listing mapping. */
    public function resolvedProperty(): ?Property
    {
        return $this->property ?? $this->listing?->property;
    }

    /** Counts on a statement: not excluded here and not hidden in Hostaway. */
    public function scopeAllocated(Builder $query): void
    {
        $query->where('excluded', false)->where('hidden_in_hostaway', false);
    }

    /** On the property, directly or through one of its listings. */
    public function scopeForProperty(Builder $query, Property $property): void
    {
        $listings = $property->listings()->pluck('hostaway_listing_id')->all();
        $query->where(fn ($q) => $q->where('property_id', $property->id)
            ->orWhere(fn ($q) => $q->whereNull('property_id')->whereIn('hostaway_listing_id', $listings ?: [0])));
    }

    public function property(): BelongsTo
    {
        return $this->belongsTo(Property::class);
    }

    public function listing(): BelongsTo
    {
        return $this->belongsTo(HostawayListing::class, 'hostaway_listing_id', 'hostaway_listing_id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
