<?php

namespace App\Services;

use App\Enums\DiscrepancyStatus;
use App\Models\Discrepancy;
use App\Models\HostawayListing;
use App\Models\Reservation;
use App\Models\User;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/** Raises, clears and resolves discrepancies. Phase 7 adds the remaining reconciliation checks on top. */
class DiscrepancyService
{
    /** Raise a discrepancy, or refresh the one already open for the same reservation and type. */
    public function raise(string $type, string $severity, ?Reservation $reservation, string $summary, array $details = []): ?Discrepancy
    {
        if ($this->disregarded($reservation)) {
            return null;
        }

        $existing = Discrepancy::active()->where('type', $type)->where('reservation_id', $reservation?->id)->first();

        if ($existing) {
            $existing->update(['summary' => $summary, 'details' => $details, 'severity' => $severity, 'last_detected_at' => now()]);

            return $existing;
        }

        return Discrepancy::create([
            'type' => $type,
            'check_code' => $type === 'changed_after_conversion' ? 'hostaway' : 'breakdown',
            'period' => $reservation?->check_in?->format('Y-m'),
            'landlord_id' => $reservation?->property()?->landlord_id,
            'severity' => $severity,
            'reservation_id' => $reservation?->id,
            'summary' => $summary,
            'details' => $details,
            'status' => DiscrepancyStatus::Open,
            'detected_at' => now(),
            'last_detected_at' => now(),
        ]);
    }

    /**
     * Raise or refresh a discrepancy found by a reconciliation check. The thing it is about is a
     * reservation, a `subject` (a serial, a bank line, a landlord-month), or both.
     *
     * A discrepancy a person has accepted for the same thing is left alone and not raised again.
     *
     * @param  array{reservation?: ?Reservation, subject?: ?string, landlord_id?: ?int, period?: ?string, link?: ?string, details?: array}  $options
     */
    public function flag(string $check, string $type, string $severity, string $summary, array $options = []): ?Discrepancy
    {
        $reservation = $options['reservation'] ?? null;
        if ($this->disregarded($reservation)) {
            return null;
        }
        $subject = $options['subject'] ?? null;
        $same = fn () => Discrepancy::where('type', $type)->where('reservation_id', $reservation?->id)->where('subject', $subject);

        if ($same()->where('status', DiscrepancyStatus::Accepted)->exists()) {
            return null;
        }

        $attributes = [
            'check_code' => $check,
            'severity' => $severity,
            'summary' => mb_substr($summary, 0, 255),
            'details' => $options['details'] ?? [],
            'landlord_id' => $options['landlord_id'] ?? $reservation?->property()?->landlord_id,
            'period' => $options['period'] ?? $reservation?->check_in?->format('Y-m'),
            'link' => $options['link'] ?? null,
            'last_detected_at' => now(),
        ];

        if ($existing = $same()->active()->first()) {
            $existing->update($attributes);

            return $existing;
        }

        return Discrepancy::create($attributes + [
            'type' => $type, 'reservation_id' => $reservation?->id, 'subject' => $subject,
            'status' => DiscrepancyStatus::Open, 'detected_at' => now(),
        ]);
    }

    /** A booking on a listing flagged internal-only (a test or log listing) is outside the books: nothing is raised for it. */
    private function disregarded(?Reservation $reservation): bool
    {
        return $reservation !== null && HostawayListing::where('hostaway_listing_id', $reservation->hostaway_listing_id)->where('internal_only', true)->exists();
    }

    /** The check now passes: close what was open for it, saying why. */
    public function clear(string $type, Reservation $reservation, string $note): int
    {
        return Discrepancy::active()->where('type', $type)->where('reservation_id', $reservation->id)->get()
            ->each(fn (Discrepancy $d) => $d->update([
                'status' => DiscrepancyStatus::Resolved,
                'resolution_note' => $note,
                'resolved_at' => now(),
            ]))->count();
    }

    /** A person moves a discrepancy on. Resolving or accepting needs a note. */
    public function update(Discrepancy $discrepancy, array $input, User $user): Discrepancy
    {
        $data = Validator::make($input, [
            'status' => ['required', Rule::enum(DiscrepancyStatus::class)],
            'resolution_note' => ['nullable', 'string', 'max:2000', Rule::requiredIf(fn () => in_array($input['status'] ?? null, ['resolved', 'accepted'], true))],
        ], ['resolution_note.required' => 'A resolution note is required to resolve or accept a discrepancy.'])->validate();

        $status = DiscrepancyStatus::from($data['status']);
        $closing = ! $status->isActive();

        $discrepancy->update([
            'status' => $status,
            'owner_id' => $discrepancy->owner_id ?? $user->id,
            'resolution_note' => $data['resolution_note'] ?? $discrepancy->resolution_note,
            'resolved_by' => $closing ? $user->id : null,
            'resolved_at' => $closing ? now() : null,
        ]);

        return $discrepancy;
    }
}
