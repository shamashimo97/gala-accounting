<?php

namespace App\Services\Hostaway;

use App\Enums\AuditSource;
use App\Models\AuditLog;
use App\Models\HostawayListing;
use App\Models\Reservation;
use App\Models\SyncRun;
use App\Services\MasterData\ListingMappingService;
use App\Support\AuditContext;
use App\Support\Dubai;
use Throwable;

/**
 * Runs a sync and records it. Safe to re-run: an unchanged reservation is left alone.
 * The daily window sync is the source of truth; webhooks only make changes arrive sooner.
 */
class HostawaySync
{
    public function __construct(
        private HostawayClient $client,
        private ReservationImporter $importer,
        private ListingMappingService $listings,
        private AuditContext $audit,
    ) {}

    /** Listings, then every reservation with check-in in the window (Dubai dates, inclusive). */
    public function window(?string $from = null, ?string $to = null, string $source = 'sync', ?int $userId = null): SyncRun
    {
        $from ??= Dubai::today()->subDays((int) config('hostaway.sync_days_back'))->toDateString();
        $to ??= Dubai::today()->addDays((int) config('hostaway.sync_days_forward'))->toDateString();

        return $this->run('window', ['from' => $from, 'to' => $to], $source, $userId, function (SyncRun $run, array &$counts) use ($from, $to, $source) {
            $this->syncListings($counts);

            foreach ($this->client->reservationsByArrival($from, $to) as $payload) {
                $counts['fetched']++;
                $counts[$this->importer->import($payload, $source, $run)]++;
            }
        });
    }

    public function listingsOnly(string $source = 'sync', ?int $userId = null): SyncRun
    {
        return $this->run('listings', [], $source, $userId, fn (SyncRun $run, array &$counts) => $this->syncListings($counts));
    }

    /** One reservation, fetched fresh from Hostaway (webhooks and the "sync this reservation" button). */
    public function reservation(int $hostawayReservationId, string $source = 'sync', ?int $userId = null): SyncRun
    {
        return $this->run('reservation', ['id' => $hostawayReservationId], $source, $userId, function (SyncRun $run, array &$counts) use ($hostawayReservationId, $source) {
            $payload = $this->client->reservation($hostawayReservationId);

            if ($payload === null) {
                $counts['not_found'] = 1;

                return;
            }

            $counts['fetched']++;
            $counts[$this->importer->import($payload, $source, $run)]++;
        });
    }

    /**
     * Re-pull every reservation on the given listings whose stay touches the window, then fetch fresh any
     * reservation we hold for those listings in the window that Hostaway did not list (moved or removed).
     * Returns the run; $seen receives the Hostaway ids returned, $missing those Hostaway no longer knows.
     */
    public function listingsWindow(array $listingIds, string $from, string $to, string $source = 'sync', ?int $userId = null, array &$seen = [], array &$missing = []): SyncRun
    {
        return $this->run('statement', ['listings' => $listingIds, 'from' => $from, 'to' => $to], $source, $userId, function (SyncRun $run, array &$counts) use ($listingIds, $from, $to, $source, &$seen, &$missing) {
            foreach ($listingIds as $listingId) {
                foreach ($this->client->reservationsForListing((int) $listingId, $from, $to) as $payload) {
                    $counts['fetched']++;
                    $seen[] = (int) ($payload['id'] ?? $payload['hostawayReservationId'] ?? 0);
                    $counts[$this->importer->import($payload, $source, $run)]++;
                }
            }

            $held = Reservation::whereIn('hostaway_listing_id', $listingIds)
                ->where('check_in', '<=', $to)->where('check_out', '>=', $from)
                ->whereNotIn('hostaway_reservation_id', $seen ?: [0])->pluck('hostaway_reservation_id');

            foreach ($held as $id) {
                $payload = $this->client->reservation((int) $id);
                if ($payload === null) {
                    $missing[] = (int) $id;

                    continue;
                }
                $counts['fetched']++;
                $seen[] = (int) $id;
                $counts[$this->importer->import($payload, $source, $run)]++;
            }
        });
    }

    private function syncListings(array &$counts): void
    {
        foreach ($this->client->listings() as $listing) {
            if (empty($listing['id'])) {
                continue;
            }

            $name = $listing['internalListingName'] ?? null ?: ($listing['name'] ?? null ?: "Listing {$listing['id']}");
            $this->listings->register((int) $listing['id'], mb_substr($name, 0, 255))->update(['last_seen_at' => now()]);
            $counts['listings']++;
        }
    }

    private function run(string $scope, array $params, string $source, ?int $userId, callable $work): SyncRun
    {
        $run = SyncRun::create(['scope' => $scope, 'source' => $source, 'params' => $params, 'status' => 'running', 'started_by' => $userId, 'started_at' => now()]);
        $counts = ['listings' => 0, 'fetched' => 0, 'created' => 0, 'updated' => 0, 'unchanged' => 0, 'skipped_internal' => 0];

        try {
            $this->audit->runAs($source === 'scheduler' ? AuditSource::Scheduler : AuditSource::Sync, function () use ($work, $run, &$counts) {
                $work($run, $counts);
            });

            $counts['flagged_total'] = Reservation::where('breakdown_status', Reservation::BREAKDOWN_FLAGGED)->count();
            $counts['unmapped_listings'] = HostawayListing::unmapped()->count();
            $run->update(['status' => 'completed', 'counts' => $counts, 'finished_at' => now()]);
        } catch (Throwable $e) {
            $run->update(['status' => 'failed', 'counts' => $counts, 'error' => mb_substr($e->getMessage(), 0, 2000), 'finished_at' => now()]);
            AuditLog::record('hostaway.sync_failed', meta: ['sync_run_id' => $run->id, 'error' => mb_substr($e->getMessage(), 0, 500)], userId: $userId);

            throw $e;
        }

        return $run;
    }
}
