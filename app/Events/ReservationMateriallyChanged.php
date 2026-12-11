<?php

namespace App\Events;

use App\Models\Reservation;
use App\Models\ReservationSnapshot;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A new snapshot changed something that matters to the documents (dates, amounts, status, channel…).
 * Phase 4 listens: regenerate the pro forma before conversion, raise a discrepancy after it.
 */
class ReservationMateriallyChanged
{
    use Dispatchable;

    public function __construct(public Reservation $reservation, public ReservationSnapshot $snapshot) {}
}
