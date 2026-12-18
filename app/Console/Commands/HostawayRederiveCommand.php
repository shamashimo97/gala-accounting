<?php

namespace App\Console\Commands;

use App\Models\Reservation;
use App\Services\Hostaway\ReservationImporter;
use Illuminate\Console\Command;

/**
 * Re-run the breakdown of stored reservations from their last Hostaway snapshot, without calling Hostaway.
 * Needed after a rule in the deriver changes (e.g. Expedia commission, Booking.com fee VAT, 18 Dec 2026):
 * an unchanged Hostaway payload is otherwise skipped by the sync. Pro formas follow in the 02:30 job;
 * issued invoices are never changed here.
 */
class HostawayRederiveCommand extends Command
{
    protected $signature = 'hostaway:rederive {--channel=* : Only reservations whose Hostaway channel name contains this (e.g. expedia, booking)}';

    protected $description = 'Re-derive reservation breakdowns from stored Hostaway snapshots';

    public function handle(ReservationImporter $importer): int
    {
        $channels = array_filter(array_map(fn ($c) => strtolower(trim($c)), (array) $this->option('channel')));
        $count = 0;

        Reservation::query()
            ->when($channels, fn ($query) => $query->where(function ($query) use ($channels) {
                foreach ($channels as $channel) {
                    $query->orWhere('hostaway_channel_name', 'like', '%'.$channel.'%');
                }
            }))
            ->each(function (Reservation $reservation) use ($importer, &$count) {
                $importer->rederive($reservation);
                $count++;
            });

        $this->info("Re-derived {$count} reservation(s).");

        return self::SUCCESS;
    }
}
