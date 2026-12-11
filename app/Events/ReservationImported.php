<?php

namespace App\Events;

use App\Models\Reservation;
use Illuminate\Foundation\Events\Dispatchable;

/** A reservation was created or updated by a sync. $material: something the documents show has changed. */
class ReservationImported
{
    use Dispatchable;

    public function __construct(public Reservation $reservation, public bool $material) {}
}
