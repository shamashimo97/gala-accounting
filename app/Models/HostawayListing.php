<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class HostawayListing extends Model
{
    use Auditable;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'internal_only' => 'boolean',
            'mapped_at' => 'datetime',
            'last_seen_at' => 'datetime',
        ];
    }

    /** Listings that still block invoicing: not mapped and not flagged internal-only. */
    public function scopeUnmapped(Builder $query): void
    {
        $query->whereNull('property_id')->where('internal_only', false);
    }

    public function property(): BelongsTo
    {
        return $this->belongsTo(Property::class);
    }
}
