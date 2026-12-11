<?php

namespace App\Services\MasterData;

use App\Enums\PropertyStatus;
use App\Models\Property;
use App\Models\PropertyStatusHistory;
use App\Support\Dubai;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Single entry point for creating and changing properties (UI, CSV import and, later, MCP). */
class PropertyService
{
    public const TYPES = ['studio', 'apartment', 'townhouse', 'villa', 'other'];

    /** @return array<string, mixed> */
    public function rules(?Property $property = null): array
    {
        return [
            'landlord_id' => [$property ? 'nullable' : 'required', 'integer', Rule::exists('landlords', 'id')],
            'official_name' => ['required', 'string', 'max:255'],
            'building' => ['nullable', 'string', 'max:255'],
            'unit_no' => ['nullable', 'string', 'max:50'],
            'community' => ['nullable', 'string', 'max:255'],
            'title_deed_no' => ['nullable', 'string', 'max:100', Rule::unique('properties', 'title_deed_no')->ignore($property)],
            'plot_no' => ['nullable', 'string', 'max:100'],
            'size_sqft' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            'bedrooms' => ['nullable', 'integer', 'min:0', 'max:20'],
            'property_type' => ['nullable', Rule::in(self::TYPES)],
            'dtcm_permit_no' => ['nullable', 'string', 'max:100'],
            'invoice_address_override' => ['nullable', 'string', 'max:255'],
            'status' => ['nullable', Rule::enum(PropertyStatus::class)],
            'notes' => ['nullable', 'string', 'max:5000'],
        ];
    }

    /**
     * Create or update a property. The landlord is fixed at creation; status changes after
     * creation go through setStatus() so they are dated.
     *
     * @param  array<string, mixed>  $input
     */
    public function save(array $input, ?Property $property = null): Property
    {
        $merged = $property ? array_merge($property->only(array_keys($this->rules())), $input) : $input;
        $merged['status'] = ($merged['status'] ?? null) instanceof PropertyStatus ? $merged['status']->value : ($merged['status'] ?? null);

        $data = Validator::make($merged, $this->rules($property), [
            'title_deed_no.unique' => 'Another property already has this title deed number.',
        ])->validate();

        return DB::transaction(function () use ($data, $property) {
            if ($property) {
                unset($data['landlord_id'], $data['status']);
                $property->update($data);

                return $property;
            }

            $data['status'] ??= PropertyStatus::Onboarding->value;
            $property = Property::create($data);

            PropertyStatusHistory::create([
                'property_id' => $property->id,
                'status' => $property->status,
                'effective_from' => Dubai::today()->toDateString(),
                'note' => 'Created',
                'changed_by' => auth()->id(),
            ]);

            return $property;
        });
    }

    /** Change status from a given Dubai date (today or earlier, never before the previous change). */
    public function setStatus(Property $property, PropertyStatus $status, DateTimeInterface|string|null $effectiveFrom = null, ?string $note = null): Property
    {
        $date = $effectiveFrom === null
            ? Dubai::today()
            : CarbonImmutable::parse(is_string($effectiveFrom) ? $effectiveFrom : $effectiveFrom->format('Y-m-d'), config('gala.timezone'))->startOfDay();

        return DB::transaction(function () use ($property, $status, $date, $note) {
            $last = $property->statusHistory()->get()->last();

            if ($date->greaterThan(Dubai::today())) {
                throw ValidationException::withMessages(['effective_from' => 'A status change cannot be dated in the future.']);
            }
            if ($last && $date->toDateString() < $last->effective_from->format('Y-m-d')) {
                throw ValidationException::withMessages(['effective_from' => 'A status change cannot be dated before the previous change ('.$last->effective_from->format('d M Y').').']);
            }
            if ($last && $last->status === $status) {
                throw ValidationException::withMessages(['status' => "The property is already {$status->value}."]);
            }

            PropertyStatusHistory::create([
                'property_id' => $property->id,
                'status' => $status,
                'effective_from' => $date->toDateString(),
                'note' => $note,
                'changed_by' => auth()->id(),
            ]);

            $property->update(['status' => $status]);

            return $property;
        });
    }

    /** The status a property had on a given Dubai date (null before its first record). */
    public function statusOn(Property $property, DateTimeInterface|string $date): ?PropertyStatus
    {
        $day = is_string($date) ? substr($date, 0, 10) : $date->format('Y-m-d');

        return $property->statusHistory()->get()
            ->filter(fn (PropertyStatusHistory $row) => $row->effective_from->format('Y-m-d') <= $day)
            ->last()?->status;
    }
}
