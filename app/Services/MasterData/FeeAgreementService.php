<?php

namespace App\Services\MasterData;

use App\Enums\FeeBasis;
use App\Enums\VatMode;
use App\Exceptions\MissingFeeAgreementException;
use App\Models\FeeAgreement;
use App\Models\Property;
use App\Models\User;
use App\Services\Settings;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Effective-dated management fee agreements.
 *
 * [RULE] A reservation always uses the agreement in force on its check-in date: inForceOn().
 */
class FeeAgreementService
{
    public function __construct(private Settings $settings) {}

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'fee_percent' => ['required', 'numeric', 'gt:0', 'max:100', 'regex:/^\d{1,3}(\.\d{1,2})?$/'],
            'fee_basis' => ['nullable', Rule::enum(FeeBasis::class)],
            'vat_mode' => ['required', Rule::enum(VatMode::class)],
            'valid_from' => ['required', 'date_format:Y-m-d'],
            'valid_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:valid_from'],
            'attachment_id' => ['nullable', 'integer', Rule::exists('attachments', 'id')],
            'notes' => ['nullable', 'string', 'max:5000'],
        ];
    }

    /**
     * Add an agreement for a property. An existing open-ended agreement that starts earlier is
     * end-dated the day before the new one starts; any other overlap is rejected.
     *
     * @param  array<string, mixed>  $input
     * @param  User|null  $confirmedBy  null leaves the agreement unconfirmed (imports), so it cannot be invoiced yet
     */
    public function set(Property $property, array $input, ?User $confirmedBy = null, string $source = 'ui'): FeeAgreement
    {
        $data = Validator::make($input, $this->rules(), [
            'fee_percent.regex' => 'The fee percent can have at most 2 decimals.',
        ])->validate();

        $data['fee_basis'] ??= $this->settings->get('fee_basis_default');
        $from = $data['valid_from'];
        $to = $data['valid_to'] ?? null;

        return DB::transaction(function () use ($property, $data, $from, $to, $confirmedBy, $source) {
            $existing = FeeAgreement::where('property_id', $property->id)->lockForUpdate()->get();

            foreach ($existing as $agreement) {
                $otherFrom = $agreement->valid_from->format('Y-m-d');
                $otherTo = $agreement->valid_to?->format('Y-m-d');

                // The current open-ended agreement is superseded: close it the day before.
                if ($otherTo === null && $otherFrom < $from) {
                    $agreement->update(['valid_to' => CarbonImmutable::parse($from)->subDay()->toDateString()]);

                    continue;
                }

                $overlaps = ($otherTo === null || $otherTo >= $from) && ($to === null || $otherFrom <= $to);

                if ($overlaps) {
                    throw ValidationException::withMessages([
                        'valid_from' => 'This overlaps the agreement in force from '.$otherFrom.($otherTo ? " to {$otherTo}" : '').'.',
                    ]);
                }
            }

            return FeeAgreement::create([
                'property_id' => $property->id,
                'fee_percent' => number_format((float) $data['fee_percent'], 2, '.', ''),
                'fee_basis' => $data['fee_basis'],
                'vat_mode' => $data['vat_mode'],
                'valid_from' => $from,
                'valid_to' => $to,
                'attachment_id' => $data['attachment_id'] ?? null,
                'notes' => $data['notes'] ?? null,
                'source' => $source,
                'created_by' => auth()->id(),
                'confirmed_at' => $confirmedBy ? now() : null,
                'confirmed_by' => $confirmedBy?->id,
            ]);
        });
    }

    /** A human confirms an imported agreement (fee %, basis and VAT mode checked against the contract). */
    public function confirm(FeeAgreement $agreement, User $by): FeeAgreement
    {
        if (! $agreement->isConfirmed()) {
            $agreement->update(['confirmed_at' => now(), 'confirmed_by' => $by->id]);
        }

        return $agreement;
    }

    /** The agreement in force on a Dubai calendar date, confirmed or not. */
    public function inForceOn(Property $property, DateTimeInterface|string $date): ?FeeAgreement
    {
        return $property->feeAgreements()->get()->first(fn (FeeAgreement $agreement) => $agreement->coversDate($date));
    }

    /**
     * The confirmed agreement to invoice with for a given check-in date.
     *
     * @throws MissingFeeAgreementException
     */
    public function requireForInvoicing(Property $property, DateTimeInterface|string $checkIn): FeeAgreement
    {
        $day = is_string($checkIn) ? substr($checkIn, 0, 10) : $checkIn->format('Y-m-d');
        $agreement = $this->inForceOn($property, $day);

        if ($agreement === null) {
            throw new MissingFeeAgreementException($property, $day);
        }
        if (! $agreement->isConfirmed()) {
            throw new MissingFeeAgreementException($property, $day, unconfirmed: true);
        }

        return $agreement;
    }
}
