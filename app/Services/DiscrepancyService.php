<?php

namespace App\Services;

use App\Enums\DiscrepancyStatus;
use App\Models\Discrepancy;
use App\Models\Reservation;
use App\Models\User;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/** Raises, clears and resolves discrepancies. Phase 7 adds the remaining reconciliation checks on top. */
class DiscrepancyService
{
    /** Raise a discrepancy, or refresh the one already open for the same reservation and type. */
    public function raise(string $type, string $severity, ?Reservation $reservation, string $summary, array $details = []): Discrepancy
    {
        $existing = Discrepancy::active()->where('type', $type)->where('reservation_id', $reservation?->id)->first();

        if ($existing) {
            $existing->update(['summary' => $summary, 'details' => $details, 'severity' => $severity, 'last_detected_at' => now()]);

            return $existing;
        }

        return Discrepancy::create([
            'type' => $type,
            'severity' => $severity,
            'reservation_id' => $reservation?->id,
            'summary' => $summary,
            'details' => $details,
            'status' => DiscrepancyStatus::Open,
            'detected_at' => now(),
            'last_detected_at' => now(),
        ]);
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
