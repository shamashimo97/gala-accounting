<?php

namespace App\Models;

use App\Enums\BreakdownCode;
use Illuminate\Database\Eloquent\Model;

/** One component of a reservation's money: our normalised code next to the channel's own label. */
class ReservationLine extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['code' => BreakdownCode::class, 'amount' => 'decimal:2'];
    }
}
