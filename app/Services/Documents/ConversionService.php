<?php

namespace App\Services\Documents;

use App\Enums\DocumentType;
use App\Models\AuditLog;
use App\Models\Document;
use App\Models\Reservation;
use App\Services\Ledger\ReservationLedger;
use App\Services\Settings;
use App\Support\Dubai;
use Illuminate\Support\Facades\DB;

/**
 * Converts due pro formas into tax invoices.
 *
 * [RULE] Tax serials are assigned only here, in strict order of conversion date, then check-in date,
 * then Hostaway reservation ID. Each reservation converts in its own transaction under the global
 * issuing lock, with the series counters incremented in that transaction: no gaps, no reuse, no
 * reordering, however many runs overlap.
 * [RULE] Series are per landlord and start at 1 ({LL}-INV-000001; GG-{LL}-000001). Gala's fee invoices
 * also get a master register number (GG-{year}-000001), restarting each calendar year of issue.
 * [RULE] A blocked reservation (open high-severity discrepancy, missing data, locked period) is skipped
 * and reported; it does not hold up the ones after it and uses no serial.
 */
class ConversionService
{
    public function __construct(
        private ProFormaService $proFormas,
        private InvoiceReadiness $readiness,
        private DocumentIssuer $issuer,
        private SerialAllocator $serials,
        private Settings $settings,
        private ReservationLedger $ledger,
    ) {}

    /**
     * @param  bool  $backdate  backfill only: date each invoice at its conversion date instead of the run date
     * @return array{as_of: string, dry_run: bool, converted: list<array<string, mixed>>, blocked: list<array<string, mixed>>}
     */
    public function run(?string $asOf = null, bool $backdate = false, bool $dryRun = false, string $source = 'system', ?int $onlyReservationId = null): array
    {
        $asOf ??= Dubai::today()->toDateString();
        $report = ['as_of' => $asOf, 'dry_run' => $dryRun, 'converted' => [], 'blocked' => []];

        foreach ($this->due($asOf) as $reservation) {
            if ($onlyReservationId !== null && $reservation->id !== $onlyReservationId) {
                continue;
            }

            if (! $dryRun) {
                // Make sure the pro forma reflects the latest data before it becomes a tax invoice.
                $this->proFormas->sync($reservation);
            }

            $result = $this->convert($reservation, $asOf, $backdate, $dryRun, $source);

            if ($result['outcome'] === 'converted' || $result['outcome'] === 'ready') {
                $report['converted'][] = $result;
            } elseif ($result['outcome'] === 'blocked') {
                $report['blocked'][] = $result;
            }
        }

        foreach ($this->dueWithoutProForma($asOf, $onlyReservationId) as $row) {
            $report['blocked'][] = $row;
        }

        if (! $dryRun && ($report['converted'] !== [] || $report['blocked'] !== [])) {
            AuditLog::record('documents.conversion_run', meta: [
                'as_of' => $asOf, 'backdate' => $backdate,
                'converted' => count($report['converted']), 'blocked' => count($report['blocked']),
            ]);
        }

        return $report;
    }

    /** Reservations with a current guest pro forma due on or before the date, in conversion order. */
    public function due(string $asOf)
    {
        return Document::currentProForma()->where('type', DocumentType::ProFormaGuest)->whereDate('conversion_due_date', '<=', $asOf)
            ->with('reservation')->get()
            ->sortBy(fn (Document $d) => [$d->conversion_due_date->format('Y-m-d'), $d->reservation->check_in->format('Y-m-d'), $d->reservation->hostaway_reservation_id])
            ->map(fn (Document $d) => $d->reservation)->values();
    }

    /**
     * Bookings that should have converted by now but could not even get a pro forma (data missing or
     * not trustworthy). They are reported as blocked so nobody has to go looking for them.
     */
    public function dueWithoutProForma(string $asOf, ?int $onlyReservationId = null): array
    {
        $rows = [];

        Reservation::invoiceable()->whereIn('status', ['confirmed', 'cancelled'])->whereDate('check_in', '<=', $asOf)
            ->when($onlyReservationId, fn ($q) => $q->whereKey($onlyReservationId))
            ->whereNotIn('id', Document::query()->select('reservation_id')->where(fn ($q) => $q->currentProForma()))
            ->whereNotIn('id', Document::query()->select('reservation_id')->where(fn ($q) => $q->liveInvoices()))
            ->orderBy('check_in')->orderBy('hostaway_reservation_id')
            ->each(function (Reservation $reservation) use (&$rows, $asOf) {
                $assessment = $this->readiness->assess($reservation);
                $due = $assessment['conversion_due']?->toDateString();

                if ($assessment['invoiceable'] && $assessment['blockers'] !== [] && ($due === null || $due <= $asOf)) {
                    $rows[] = [
                        'reservation_id' => $reservation->id, 'hostaway_reservation_id' => $reservation->hostaway_reservation_id,
                        'outcome' => 'blocked', 'due' => $due, 'reasons' => array_column($assessment['blockers'], 'label'),
                    ];
                }
            });

        return $rows;
    }

    private function convert(Reservation $reservation, string $asOf, bool $backdate, bool $dryRun, string $source): array
    {
        return DB::transaction(function () use ($reservation, $asOf, $backdate, $dryRun, $source) {
            $this->serials->lock();
            $reservation->refresh();

            $base = ['reservation_id' => $reservation->id, 'hostaway_reservation_id' => $reservation->hostaway_reservation_id];
            $proFormas = Document::where('reservation_id', $reservation->id)->currentProForma()->get()->keyBy(fn (Document $d) => $d->type->value);
            $guestPf = $proFormas->get(DocumentType::ProFormaGuest->value);
            $feePf = $proFormas->get(DocumentType::ProFormaFee->value);

            // Another run got here first, or the pro forma was voided or moved to a later date.
            if ($guestPf === null || $guestPf->conversion_due_date->format('Y-m-d') > $asOf) {
                return $base + ['outcome' => 'skipped'];
            }

            $assessment = $this->readiness->assess($reservation);
            $due = $guestPf->conversion_due_date->format('Y-m-d');
            // Normal runs date the invoice today. The backfill dates it at its conversion date, never
            // earlier than the last document already issued, so numbers and dates rise together.
            $issueDate = $backdate ? max($due, substr((string) Document::tax()->max('issue_date'), 0, 10)) : Dubai::today()->toDateString();

            $blockers = [...$assessment['blockers'], ...$this->readiness->lockBlockers($issueDate, $guestPf->landlord_id)];

            if ($blockers !== []) {
                return $base + ['outcome' => 'blocked', 'due' => $due, 'reasons' => array_column($blockers, 'label')];
            }

            if ($dryRun) {
                return $base + ['outcome' => 'ready', 'due' => $due, 'issue_date' => $issueDate];
            }

            $code = $assessment['landlord']->code;
            $common = [
                'status' => Document::ISSUED,
                'reservation_id' => $reservation->id,
                'landlord_id' => $guestPf->landlord_id,
                'property_id' => $guestPf->property_id,
                'reservation_snapshot_id' => $guestPf->reservation_snapshot_id,
                'issue_date' => $issueDate,
                'source' => $source,
                'issued_by' => auth()->id(),
            ];

            $series = "{$code}-INV";
            $number = $this->serials->next($series);
            $guest = $this->issuer->issue(DocumentType::TaxInvoiceGuest, $guestPf->data(), $common + [
                'series' => $series, 'number' => $number, 'serial' => sprintf('%s-%06d', $series, $number), 'pro_forma_id' => $guestPf->id,
            ]);
            $guestPf->update(['status' => Document::CONVERTED]);

            $fee = null;

            if ($feePf) {
                $year = substr($issueDate, 0, 4);
                $master = sprintf('GG-%s-%06d', $year, $masterNumber = $this->serials->next("GG-{$year}"));

                [$series, $number, $serial] = $this->settings->get('serial_scheme_gala') === 'global'
                    ? ["GG-{$year}", $masterNumber, $master]
                    : ["GG-{$code}", $n = $this->serials->next("GG-{$code}"), sprintf('GG-%s-%06d', $code, $n)];

                $fee = $this->issuer->issue(DocumentType::TaxInvoiceFee, $feePf->data(), $common + [
                    'series' => $series, 'number' => $number, 'serial' => $serial, 'master_serial' => $master,
                    'pro_forma_id' => $feePf->id, 'fee_agreement_id' => $feePf->fee_agreement_id,
                ]);
                $feePf->update(['status' => Document::CONVERTED]);
            }

            // S2 (if not yet posted), S3a, S3b, S3c, S3d: in this same transaction, so an invoice never
            // exists without its journals and a journal failure issues no invoice and burns no number.
            $this->ledger->converted($reservation, $guest, $fee);

            return $base + [
                'outcome' => 'converted', 'due' => $due, 'issue_date' => $issueDate,
                'guest_serial' => $guest->serial, 'fee_serial' => $fee?->serial, 'master_serial' => $fee?->master_serial,
            ];
        }, 3);
    }
}
