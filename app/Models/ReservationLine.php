<?php

namespace App\Models;

use App\Enums\BreakdownCode;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One component of a reservation's money: our normalised code next to the channel's own label. */
class ReservationLine extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    public function reservation(): BelongsTo
    {
        return $this->belongsTo(Reservation::class);
    }

    protected function casts(): array
    {
        return ['code' => BreakdownCode::class, 'amount' => 'decimal:2'];
    }
}
