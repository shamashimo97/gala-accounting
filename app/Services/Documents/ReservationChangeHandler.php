<?php

namespace App\Services\Documents;

use App\Events\ReservationImported;
use App\Models\Discrepancy;
use App\Models\Document;
use App\Services\DiscrepancyService;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Keeps documents in step with synced reservation data.
 *
 * Before conversion: the pro forma is regenerated (or voided, for a cancellation with no revenue).
 * [RULE] After conversion nothing is changed: a high-severity discrepancy is raised, and a person
 * decides whether to credit and re-issue.
 *
 * Runs after the sync's own transaction commits, and a failure here never undoes the sync: the
 * 02:30 pro forma job picks up anything that was missed.
 */
class ReservationChangeHandler
{
    public function __construct(private ProFormaService $proFormas, private DiscrepancyService $discrepancies) {}

    public function handle(ReservationImported $event): void
    {
        DB::afterCommit(function () use ($event) {
            try {
                $this->apply($event);
            } catch (Throwable $e) {
                report($e);
            }
        });
    }

    private function apply(ReservationImported $event): void
    {
        $reservation = $event->reservation;
        $invoices = Document::where('reservation_id', $reservation->id)->liveInvoices()->pluck('serial');

        if ($invoices->isEmpty()) {
            $this->proFormas->sync($reservation);

            return;
        }

        if ($event->material) {
            $this->discrepancies->raise(
                'changed_after_conversion', Discrepancy::HIGH, $reservation,
                'The reservation changed in Hostaway after '.$invoices->implode(', ').' was issued. Review, then credit and re-issue if the invoice is now wrong.',
                ['invoices' => $invoices->all(), 'snapshot_id' => $reservation->latest_snapshot_id],
            );
        }
    }
}
