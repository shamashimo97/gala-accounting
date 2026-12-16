<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** What the cleaning company charged (or was paid) for one clean, against the reservation it was for. */
class CleaningCharge extends Model
{
    use Auditable;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['amount' => 'decimal:2', 'service_date' => 'date', 'void' => 'boolean'];
    }

    public function reservation(): BelongsTo
    {
        return $this->belongsTo(Reservation::class);
    }

    public function property(): BelongsTo
    {
        return $this->belongsTo(Property::class);
    }
}
