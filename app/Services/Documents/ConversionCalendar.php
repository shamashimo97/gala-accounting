<?php

namespace App\Services\Documents;

use App\Enums\DocumentType;
use App\Models\Document;
use App\Models\Reservation;
use App\Support\Dubai;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * What the conversion calendar shows per Dubai day: pro formas due, conversions done (with serials),
 * pro formas voided, and blocked conversions with their reasons.
 */
class ConversionCalendar
{
    public function __construct(private InvoiceReadiness $readiness, private ConversionService $conversion) {}

    /**
     * @param  array{landlord_id?: mixed, property_id?: mixed, channel_id?: mixed}  $filters
     * @return Collection<int, array<string, mixed>> entries sorted by date
     */
    public function entries(CarbonImmutable $from, CarbonImmutable $to, array $filters = []): Collection
    {
        $today = Dubai::today()->toDateString();
        [$start, $end] = [$from->toDateString(), $to->toDateString()];
        $entries = collect();

        $scope = fn ($query) => $query
            ->when($filters['landlord_id'] ?? null, fn ($q, $id) => $q->where('landlord_id', (int) $id))
            ->when($filters['property_id'] ?? null, fn ($q, $id) => $q->where('property_id', (int) $id))
            ->when($filters['channel_id'] ?? null, fn ($q, $id) => $q->whereHas('reservation', fn ($r) => $r->where('channel_id', (int) $id)))
            ->with(['reservation.channel', 'property', 'landlord']);

        $row = fn (string $date, string $kind, Document $d, array $extra = []) => $extra + [
            'date' => $date,
            'kind' => $kind,
            'reservation' => $d->reservation,
            'property' => $d->property->official_name,
            'landlord' => $d->landlord->code,
            'channel' => $d->reservation->channel->name,
            'document' => $d,
            'serials' => [$d->serial],
            'reasons' => [],
            'gross' => $d->gross,
        ];

        // Pro formas waiting to convert: ready, or blocked if their day has come and something is in the way.
        $scope(Document::currentProForma()->where('type', DocumentType::ProFormaGuest))
            ->whereDate('conversion_due_date', '>=', $start)->whereDate('conversion_due_date', '<=', $end)->get()
            ->each(function (Document $d) use (&$entries, $row, $today) {
                $due = $d->conversion_due_date->format('Y-m-d');
                $blockers = $this->readiness->assess($d->reservation)['blockers'];

                $entries->push($row($due, $blockers !== [] && $due <= $today ? 'blocked' : 'due', $d, ['reasons' => array_column($blockers, 'label')]));
            });

        // Conversions done, on the day the invoice was issued.
        $fees = Document::where('type', DocumentType::TaxInvoiceFee)->whereDate('issue_date', '>=', $start)->whereDate('issue_date', '<=', $end)->get()->keyBy('reservation_id');

        $scope(Document::where('type', DocumentType::TaxInvoiceGuest))->withCount('creditNotes')
            ->whereDate('issue_date', '>=', $start)->whereDate('issue_date', '<=', $end)->get()
            ->each(function (Document $d) use (&$entries, $row, $fees) {
                $fee = $fees->get($d->reservation_id);

                $entries->push($row($d->issue_date->format('Y-m-d'), 'converted', $d, [
                    'serials' => array_values(array_filter([$d->serial, $fee?->serial])),
                    'reasons' => $d->credit_notes_count > 0 ? ['Credited since'] : [],
                ]));
            });

        // Pro formas voided because the booking was cancelled, on the day they were voided.
        $scope(Document::where('type', DocumentType::ProFormaGuest)->where('status', Document::VOIDED))
            ->whereBetween('voided_at', [$from->startOfDay()->utc(), $to->endOfDay()->utc()])->get()
            ->each(fn (Document $d) => $entries->push($row(Dubai::format($d->voided_at, 'Y-m-d'), 'voided', $d, ['reasons' => array_filter([$d->reason])])));

        // Bookings that could not even get a pro forma, on the day they should have converted.
        foreach ($this->conversion->dueWithoutProForma($today) as $blocked) {
            $date = $blocked['due'] ?? $today;
            $reservation = Reservation::with('channel')->find($blocked['reservation_id']);
            $property = $reservation->property();

            if ($date < $start || $date > $end
                || (($filters['landlord_id'] ?? null) && (int) $filters['landlord_id'] !== $property?->landlord_id)
                || (($filters['property_id'] ?? null) && (int) $filters['property_id'] !== $property?->id)
                || (($filters['channel_id'] ?? null) && (int) $filters['channel_id'] !== $reservation->channel_id)) {
                continue;
            }

            $entries->push([
                'date' => $date, 'kind' => 'blocked', 'reservation' => $reservation,
                'property' => $property?->official_name ?? 'Unmapped listing', 'landlord' => $property?->landlord->code ?? '—',
                'channel' => $reservation->channel->name, 'document' => null, 'serials' => [], 'reasons' => $blocked['reasons'],
                'gross' => $reservation->total_guest_paid,
            ]);
        }

        return $entries->sortBy([['date', 'asc'], fn ($a, $b) => $a['reservation']->hostaway_reservation_id <=> $b['reservation']->hostaway_reservation_id])->values();
    }
}
