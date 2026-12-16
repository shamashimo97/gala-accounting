<?php

namespace App\Services\Hostaway;

use App\Enums\BreakdownCode;
use App\Enums\ReservationStatus;
use App\Events\ReservationImported;
use App\Events\ReservationMateriallyChanged;
use App\Exceptions\HostawayException;
use App\Models\Channel;
use App\Models\Discrepancy;
use App\Models\HostawayListing;
use App\Models\Reservation;
use App\Models\ReservationSnapshot;
use App\Models\SyncRun;
use App\Services\DiscrepancyService;
use App\Services\MasterData\ChannelResolver;
use App\Services\MasterData\ListingMappingService;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Takes one raw Hostaway reservation and brings our copy up to date.
 *
 * [RULE] Every fetch is checked against the last snapshot. If anything changed, the full raw JSON is
 * stored as a new append-only snapshot with a diff, the breakdown is re-derived and its checks re-run.
 * An identical fetch only moves last_synced_at (see DECISIONS, phase 3).
 */
class ReservationImporter
{
    public const CREATED = 'created';

    public const UPDATED = 'updated';

    public const UNCHANGED = 'unchanged';

    public const SKIPPED_INTERNAL = 'skipped_internal';

    /** The discrepancy types this importer raises and clears. */
    public const BREAKDOWN_CHECKS = ['breakdown_sum_mismatch', 'payout_mismatch', 'unclassified_finance_field', 'no_finance_breakdown'];

    public function __construct(
        private BreakdownDeriver $deriver,
        private DiscrepancyService $discrepancies,
        private ChannelResolver $channels,
        private ListingMappingService $listings,
    ) {}

    /** @param  array<string, mixed>  $payload */
    public function import(array $payload, string $source, ?SyncRun $run = null): string
    {
        $id = (int) ($payload['id'] ?? $payload['hostawayReservationId'] ?? 0);
        $listingId = (int) ($payload['listingMapId'] ?? 0);

        if ($id === 0 || $listingId === 0 || blank($payload['arrivalDate'] ?? null) || blank($payload['departureDate'] ?? null)) {
            throw new HostawayException('Hostaway returned a reservation without an id, listing or dates.');
        }

        $listing = HostawayListing::where('hostaway_listing_id', $listingId)->first()
            ?? $this->listings->register($listingId, $payload['listingName'] ?? "Listing {$listingId}");

        // Internal logs are not real stays: nothing is stored for them.
        if ($listing->internal_only) {
            return self::SKIPPED_INTERNAL;
        }

        return DB::transaction(function () use ($payload, $id, $listingId, $source, $run) {
            $reservation = Reservation::where('hostaway_reservation_id', $id)->lockForUpdate()->first();
            $previous = $reservation?->latestSnapshot;
            $hash = $this->hash($payload);

            if ($previous && $previous->sha256 === $hash) {
                $reservation->update(['last_synced_at' => now()]);

                return self::UNCHANGED;
            }

            $changes = $previous ? $this->diff($previous->data(), $payload) : null;
            $material = $changes !== null && collect($changes)->contains(fn ($c) => $c['material']);

            $reservation ??= new Reservation(['hostaway_reservation_id' => $id, 'first_seen_at' => now()]);
            $this->fill($reservation, $payload, $listingId);
            $reservation->save();

            $snapshot = ReservationSnapshot::create([
                'reservation_id' => $reservation->id,
                'payload' => json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'sha256' => $hash,
                'source' => $source,
                'sync_run_id' => $run?->id,
                'changes' => $changes,
                'material' => $material,
                'fetched_at' => now(),
            ]);

            $reservation->update(['latest_snapshot_id' => $snapshot->id]);
            $this->applyBreakdown($reservation, $snapshot, $payload);

            if ($material) {
                ReservationMateriallyChanged::dispatch($reservation, $snapshot);
            }

            ReservationImported::dispatch($reservation, $material);

            return $previous ? self::UPDATED : self::CREATED;
        });
    }

    /** Re-run the breakdown from the stored snapshot (after a finance field mapping changes). */
    public function rederive(Reservation $reservation): void
    {
        $snapshot = $reservation->latestSnapshot;

        if ($snapshot) {
            DB::transaction(fn () => $this->applyBreakdown($reservation, $snapshot, $snapshot->data()));
        }
    }

    private function applyBreakdown(Reservation $reservation, ReservationSnapshot $snapshot, array $payload): void
    {
        $result = $this->deriver->derive($payload);
        $result['lines'] = [...$result['lines'], ...$this->agentLines($reservation, $result['total'], count($result['lines']))];

        $reservation->lines()->delete();
        $reservation->lines()->createMany(array_map(fn ($line) => [
            ...$line,
            'reservation_snapshot_id' => $snapshot->id,
            'amount' => Money::decimal($line['amount']),
        ], $result['lines']));

        $checked = $reservation->status->isChecked();

        $reservation->update([
            'total_guest_paid' => Money::decimal($result['total']),
            'expected_payout' => Money::decimal($result['expected_payout']),
            'expected_payout_source' => $result['payout_source'],
            'breakdown_status' => ! $checked ? Reservation::BREAKDOWN_NOT_APPLICABLE
                : ($result['issues'] === [] ? Reservation::BREAKDOWN_TIES : Reservation::BREAKDOWN_FLAGGED),
        ]);

        foreach (self::BREAKDOWN_CHECKS as $type) {
            if (isset($result['issues'][$type])) {
                $this->discrepancies->raise($type, Discrepancy::HIGH, $reservation, $this->summary($type, $result['issues'][$type]), $result['issues'][$type] + ['snapshot_id' => $snapshot->id]);
            } else {
                $this->discrepancies->clear($type, $reservation, "Cleared automatically: the check passes on snapshot {$snapshot->id}.");
            }
        }
    }

    /**
     * A booking agent's cut, as a channel charge: their percentage of everything the guest paid. The guest
     * pays Gala Guests in full, so it does not reduce what is expected on the bank; Gala pays it to the agent.
     *
     * @return list<array<string, mixed>>
     */
    private function agentLines(Reservation $reservation, int $total, int $sort): array
    {
        $channel = Channel::find($reservation->channel_id);

        if (! $channel?->isAgent() || $channel->agent_percent === null || $total <= 0) {
            return [];
        }

        $amount = Money::ratio($total, Money::basisPoints((string) $channel->agent_percent), 10000);

        return $amount === 0 ? [] : [[
            'code' => BreakdownCode::AgentCommission, 'channel_label' => "{$channel->name} commission ({$channel->agent_percent}%)",
            'source_name' => 'derived:agent_commission', 'source_type' => 'derived', 'amount' => -$amount, 'sort' => $sort,
        ]];
    }

    public function summary(string $type, array $details): string
    {
        return match ($type) {
            'breakdown_sum_mismatch' => "Components add up to {$details['components_sum']} but total guest paid is {$details['total_guest_paid']} (difference {$details['difference']}).",
            'payout_mismatch' => "Total less OTA deductions is {$details['computed_payout']} but the channel payout is {$details['channel_payout']} (difference {$details['difference']}).",
            'unclassified_finance_field' => 'Finance field(s) not classified: '.implode(', ', array_column($details['fields'], 'name')).'.',
            'no_finance_breakdown' => "Hostaway returned no finance breakdown for a total of {$details['total_guest_paid']}.",
        };
    }

    private function fill(Reservation $reservation, array $payload, int $listingId): void
    {
        $checkIn = CarbonImmutable::parse($payload['arrivalDate'])->startOfDay();
        $checkOut = CarbonImmutable::parse($payload['departureDate'])->startOfDay();
        $channelId = isset($payload['channelId']) ? (int) $payload['channelId'] : null;

        $reservation->fill([
            'hostaway_listing_id' => $listingId,
            // A booking put under an agent by hand keeps that channel when Hostaway syncs it again.
            'channel_id' => $reservation->channel_assigned_at !== null && $reservation->channel_id !== null
                ? $reservation->channel_id
                : $this->channels->resolve($channelId, $payload['channelName'] ?? null)->id,
            'hostaway_channel_id' => $channelId,
            'hostaway_channel_name' => $payload['channelName'] ?? null,
            'channel_confirmation_code' => $payload['channelReservationId'] ?? $payload['reservationId'] ?? $payload['confirmationCode'] ?? null,
            'hostaway_status' => $payload['status'] ?? null,
            'status' => ReservationStatus::fromHostaway($payload['status'] ?? null),
            'guest_name' => filled($payload['guestName'] ?? null) ? mb_substr(trim($payload['guestName']), 0, 255) : null,
            'guests' => isset($payload['numberOfGuests']) ? (int) $payload['numberOfGuests'] : null,
            // Hostaway timestamps are UTC.
            'booked_at' => filled($payload['reservationDate'] ?? null) ? CarbonImmutable::parse($payload['reservationDate'], 'UTC') : null,
            'cancelled_on' => filled($payload['cancellationDate'] ?? null) ? CarbonImmutable::parse($payload['cancellationDate'])->toDateString() : null,
            'check_in' => $checkIn->toDateString(),
            'check_out' => $checkOut->toDateString(),
            'nights' => (int) ($payload['nights'] ?? $checkIn->diffInDays($checkOut)),
            'currency' => strtoupper(substr((string) ($payload['currency'] ?? 'AED'), 0, 3)) ?: 'AED',
            'last_synced_at' => now(),
        ]);
    }

    /** SHA-256 of the payload with keys sorted and the noise fields left out. */
    public function hash(array $payload): string
    {
        $payload = array_diff_key($payload, array_flip(config('hostaway.volatile_fields')));
        $this->sortKeys($payload);

        return hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    private function sortKeys(array &$value): void
    {
        if (! array_is_list($value)) {
            ksort($value);
        }

        foreach ($value as &$item) {
            if (is_array($item)) {
                $this->sortKeys($item);
            }
        }
    }

    /**
     * What changed between two snapshots: top-level values plus each finance field by name.
     *
     * @return list<array{field: string, old: mixed, new: mixed, material: bool}>
     */
    private function diff(array $old, array $new): array
    {
        $flatten = function (array $payload): array {
            $flat = [];

            foreach (array_diff_key($payload, array_flip(config('hostaway.volatile_fields'))) as $key => $value) {
                if (! is_array($value)) {
                    $flat[$key] = $value;
                }
            }

            foreach ((array) ($payload['financeField'] ?? []) as $field) {
                if (is_array($field) && empty($field['isDeleted'])) {
                    $name = 'financeField.'.($field['name'] ?? '?');
                    $flat[$name] = Money::decimal(Money::fils($flat[$name] ?? 0) + Money::fils($field['total'] ?? $field['value'] ?? 0));
                }
            }

            return $flat;
        };

        [$before, $after] = [$flatten($old), $flatten($new)];
        $material = config('hostaway.material_fields');
        $changes = [];

        foreach (array_unique([...array_keys($before), ...array_keys($after)]) as $field) {
            $was = $before[$field] ?? null;
            $is = $after[$field] ?? null;

            if ((string) json_encode($was) !== (string) json_encode($is)) {
                $changes[] = ['field' => $field, 'old' => $was, 'new' => $is, 'material' => in_array($field, $material, true) || str_starts_with($field, 'financeField.')];
            }
        }

        return $changes;
    }

    /** Codes shown on screen as the guest-side and channel-side subtotals. */
    public static function subtotals(Reservation $reservation): array
    {
        $sum = fn (callable $filter) => $reservation->lines->filter(fn ($l) => $filter($l->code))->sum(fn ($l) => Money::fils($l->amount));

        return [
            'components' => $sum(fn (BreakdownCode $c) => $c->isGuestComponent()),
            'deductions' => $sum(fn (BreakdownCode $c) => $c->isOtaDeduction()),
        ];
    }
}
