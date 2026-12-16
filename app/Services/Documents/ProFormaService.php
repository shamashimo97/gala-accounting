<?php

namespace App\Services\Documents;

use App\Enums\DocumentType;
use App\Models\Discrepancy;
use App\Models\Document;
use App\Models\Reservation;
use App\Services\DiscrepancyService;
use App\Services\Ledger\ReservationLedger;
use App\Support\Dubai;
use Illuminate\Support\Facades\DB;

/**
 * Keeps a reservation's two pro formas (guest, management fee) in step with its data.
 *
 * [RULE] A pro forma is not a tax document and carries no tax serial (PF-… numbers only).
 * [RULE] When anything it shows changes before conversion, a new version is issued under the same
 * PF number and the old one is superseded; only the latest version can convert.
 * A cancellation with no revenue voids the pro formas; no tax serial was ever used.
 */
class ProFormaService
{
    public const CREATED = 'created';

    public const REGENERATED = 'regenerated';

    public const UNCHANGED = 'unchanged';

    public const VOIDED = 'voided';

    public const BLOCKED = 'blocked';

    public const INVOICED = 'invoiced';

    public const NOT_APPLICABLE = 'not_applicable';

    public function __construct(
        private InvoiceReadiness $readiness,
        private DocumentDataFactory $data,
        private DocumentIssuer $issuer,
        private SerialAllocator $serials,
        private DiscrepancyService $discrepancies,
        private ReservationLedger $ledger,
    ) {}

    public function sync(Reservation $reservation): string
    {
        return DB::transaction(function () use ($reservation) {
            $this->serials->lock();
            $reservation->refresh();

            $outcome = $this->syncDocuments($reservation);

            // The journals follow the documents (S0, S1, S2, S9, S10). A blocked booking is left alone:
            // its amounts are not trusted yet, and conversion catches up once it is unblocked.
            if ($outcome !== self::BLOCKED) {
                $this->ledger->sync($reservation);
            }

            return $outcome;
        });
    }

    private function syncDocuments(Reservation $reservation): string
    {

        if (Document::where('reservation_id', $reservation->id)->liveInvoices()->exists()) {
            return self::INVOICED;
        }

        $assessment = $this->readiness->assess($reservation);
        $current = Document::where('reservation_id', $reservation->id)->currentProForma()->get()->keyBy(fn (Document $d) => $d->type->value);

        if (! $assessment['invoiceable']) {
            return $this->void($current, 'Reservation is no longer an invoiceable booking ('.$reservation->status->label().')') ? self::VOIDED : self::NOT_APPLICABLE;
        }

        $this->trackVatMismatch($reservation, $assessment);

        if (collect($assessment['blockers'])->contains(fn ($b) => $b['stage'] === 'proforma')) {
            // Whatever exists is stale but stays visible; it cannot convert while the blocker stands.
            return self::BLOCKED;
        }

        [$property, $landlord] = [$assessment['property'], $assessment['landlord']];
        $supply = $assessment['date_of_supply']->toDateString();

        $payloads = [DocumentType::ProFormaGuest->value => $this->data->guest($reservation, $property, $landlord, $assessment['guest'], $supply)];

        if ($assessment['fee']['fils']['gross'] > 0) {
            $payloads[DocumentType::ProFormaFee->value] = $this->data->fee($reservation, $property, $landlord, $assessment['fee'], $supply);
        }

        $outcome = self::UNCHANGED;

        foreach ([DocumentType::ProFormaGuest, DocumentType::ProFormaFee] as $type) {
            $existing = $current->get($type->value);
            $payload = $payloads[$type->value] ?? null;

            if ($payload === null) {
                $existing && $this->void(collect([$existing]), 'No management fee is due');

                continue;
            }

            $basis = hash('sha256', $this->issuer->canonical($payload).'|'.$assessment['conversion_due']->toDateString());

            if ($existing && $existing->basis_hash === $basis) {
                continue;
            }

            $latest = Document::where('reservation_id', $reservation->id)->where('type', $type)->orderByDesc('version')->first();
            $series = ($type === DocumentType::ProFormaGuest ? 'PF-' : 'PF-GG-').$landlord->code;
            $number = $latest?->number ?? $this->serials->next($series);

            $existing?->update(['status' => Document::SUPERSEDED, 'reason' => 'Superseded by a newer version']);

            $this->issuer->issue($type, $payload, [
                'series' => $series,
                'number' => $number,
                'version' => ($latest?->version ?? 0) + 1,
                'serial' => sprintf('%s-%06d', $series, $number),
                'status' => Document::CURRENT,
                'reservation_id' => $reservation->id,
                'landlord_id' => $landlord->id,
                'property_id' => $property->id,
                'fee_agreement_id' => $type === DocumentType::ProFormaFee ? $assessment['agreement']->id : null,
                'reservation_snapshot_id' => $reservation->latest_snapshot_id,
                // On or before the date of supply; a booking first seen late is dated at its date of supply.
                'issue_date' => min(Dubai::today()->toDateString(), $supply),
                'conversion_due_date' => $assessment['conversion_due']->toDateString(),
                'basis_hash' => $basis,
                'issued_by' => auth()->id(),
            ]);

            $outcome = $latest ? self::REGENERATED : ($outcome === self::REGENERATED ? $outcome : self::CREATED);
        }

        return $outcome;

    }

    /** Sync every reservation that could need a pro forma. Used by the 02:30 job. */
    public function syncAll(): array
    {
        $counts = [];

        Reservation::invoiceable()->whereIn('status', ['confirmed', 'cancelled'])->orderBy('check_in')->orderBy('hostaway_reservation_id')
            ->each(function (Reservation $reservation) use (&$counts) {
                $outcome = $this->sync($reservation);
                $counts[$outcome] = ($counts[$outcome] ?? 0) + 1;
            });

        return $counts;
    }

    private function void($documents, string $reason): bool
    {
        $documents->each(fn (Document $d) => $d->update(['status' => Document::VOIDED, 'reason' => $reason, 'voided_at' => now()]));

        return $documents->isNotEmpty();
    }

    private function trackVatMismatch(Reservation $reservation, array $assessment): void
    {
        $problem = $assessment['guest']['problems']['guest_vat_mismatch'] ?? null;

        if ($problem) {
            $this->discrepancies->raise('guest_vat_mismatch', Discrepancy::HIGH, $reservation, $problem['reason'], $problem);
        } else {
            $this->discrepancies->clear('guest_vat_mismatch', $reservation, 'Cleared automatically: guest VAT now follows the rule.');
        }
    }
}
