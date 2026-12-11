<?php

namespace App\Jobs;

use App\Services\Hostaway\HostawaySync;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Re-fetch one reservation from Hostaway. Dispatched by the webhook; the webhook body itself is never trusted. */
class SyncHostawayReservation implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $backoff = 60;

    public function __construct(public int $hostawayReservationId, public string $source = 'webhook') {}

    public function handle(HostawaySync $sync): void
    {
        $sync->reservation($this->hostawayReservationId, $this->source);
    }
}
