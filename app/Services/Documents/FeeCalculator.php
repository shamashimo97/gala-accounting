<?php

namespace App\Services\Documents;

use App\Enums\BreakdownCode;
use App\Enums\FeeBasis;
use App\Enums\VatMode;
use App\Models\FeeAgreement;
use App\Models\Reservation;
use App\Services\Settings;
use App\Support\Money;

/**
 * The management fee for one reservation under one agreement, in integer fils, rounded half up.
 *
 * Default basis (brief §3.3):
 *   fee_base = accommodation + other revenue fees − OTA host commission − OTA payment processing − booking agent commission
 *              − cleaning fee − Tourism Dirham and other pass-through government fees
 * which is the same as: accommodation + extra guest / pet / other fees + discounts − OTA charges.
 * Guest VAT (registered landlords) is excluded from the base unless Settings say otherwise.
 *
 * [RULE] The formula, its inputs and the result are returned together and stored on the fee document.
 */
class FeeCalculator
{
    public function __construct(private Settings $settings) {}

    /**
     * @param  array{lines: list<array<string, mixed>>, net: int, vat: int, gross: int}  $guest  from GuestInvoiceBuilder
     * @return array<string, mixed>
     */
    public function calculate(Reservation $reservation, FeeAgreement $agreement, array $guest): array
    {
        $excludeGuestVat = $this->settings->get('fee_base_guest_vat') !== 'include';
        $rate = (string) $this->settings->get('vat_rate');
        $rateBp = Money::basisPoints($rate);
        $percentBp = Money::basisPoints($agreement->fee_percent);

        $of = fn (BreakdownCode ...$codes) => array_sum(array_map(
            fn ($line) => in_array($line['code'], array_map(fn ($c) => $c->value, $codes), true) ? ($excludeGuestVat ? $line['net'] : $line['gross']) : 0,
            $guest['lines'],
        ));
        $ota = fn (BreakdownCode $code) => abs($reservation->lines->where('code', $code)->sum(fn ($l) => Money::fils($l->amount)));

        $inputs = [
            'total_guest_paid' => Money::fils($reservation->total_guest_paid),
            'guest_vat' => $guest['vat'],
            'accommodation' => $of(BreakdownCode::Accommodation),
            'other_revenue_fees' => $of(BreakdownCode::ExtraGuestFee, BreakdownCode::PetFee, BreakdownCode::OtherGuestFee),
            'discounts' => $of(BreakdownCode::Discount),
            'cleaning_fee' => $of(BreakdownCode::CleaningFee),
            'pass_through_fees' => $of(BreakdownCode::TourismDirham, BreakdownCode::MunicipalityFee),
            'ota_host_commission' => $ota(BreakdownCode::OtaHostCommission),
            'ota_payment_processing' => $ota(BreakdownCode::OtaPaymentProcessing),
            'agent_commission' => $ota(BreakdownCode::AgentCommission),
            'expected_payout' => Money::fils($reservation->expected_payout),
        ];

        // Shown in the settlement waterfall only; not part of any fee base. Added only when present, so
        // existing documents keep their content.
        $resolution = $reservation->lines->where('code', BreakdownCode::OtaResolution)->sum(fn ($l) => Money::fils($l->amount));
        if ($resolution !== 0) {
            $inputs['ota_resolution'] = $resolution;
        }

        $revenue = $inputs['accommodation'] + $inputs['other_revenue_fees'] + $inputs['discounts'];
        $allGuestLines = $revenue + $inputs['cleaning_fee'] + $inputs['pass_through_fees'];

        [$base, $formula] = match ($agreement->fee_basis) {
            FeeBasis::NetOfOtaAndPassThrough => [
                $revenue - $inputs['ota_host_commission'] - $inputs['ota_payment_processing'] - $inputs['agent_commission'],
                'fee_base = accommodation + other_revenue_fees + discounts - ota_host_commission - ota_payment_processing - agent_commission (cleaning fee, pass-through government fees and guest VAT are not part of the base)',
            ],
            FeeBasis::GrossGuestPaid => [$allGuestLines, 'fee_base = accommodation + other_revenue_fees + discounts + cleaning_fee + pass_through_fees'],
            FeeBasis::AccommodationOnly => [$inputs['accommodation'] + $inputs['discounts'], 'fee_base = accommodation + discounts'],
            FeeBasis::NetPayout => [
                $inputs['expected_payout'] - $inputs['agent_commission'] - ($excludeGuestVat ? $inputs['guest_vat'] : 0),
                'fee_base = expected_payout - agent_commission'.($excludeGuestVat ? ' - guest_vat' : ''),
            ],
        };

        $base = max(0, $base);

        if ($agreement->vat_mode === VatMode::Exclusive) {
            $net = Money::ratio($base, $percentBp, 10000);
            $vat = Money::ratio($net, $rateBp, 10000);
            $gross = $net + $vat;
            $steps = 'net = fee_base x fee_percent; vat = net x vat_rate; gross = net + vat';
        } else {
            $gross = Money::ratio($base, $percentBp, 10000);
            $net = Money::ratio($gross, 10000, 10000 + $rateBp);
            $vat = $gross - $net;
            $steps = 'gross = fee_base x fee_percent; net = gross / (1 + vat_rate); vat = gross - net';
        }

        return [
            'fee_agreement_id' => $agreement->id,
            'basis' => $agreement->fee_basis->value,
            'fee_percent' => $agreement->fee_percent,
            'vat_mode' => $agreement->vat_mode->value,
            'vat_rate' => $rate,
            'guest_vat_in_base' => $excludeGuestVat ? 'excluded' : 'included',
            'formula' => $formula.'; '.$steps.'; rounded half up to the fil',
            'inputs' => array_map(fn (int $fils) => Money::decimal($fils), $inputs),
            'fee_base' => Money::decimal($base),
            'net' => Money::decimal($net),
            'vat' => Money::decimal($vat),
            'gross' => Money::decimal($gross),
            'fils' => ['base' => $base, 'net' => $net, 'vat' => $vat, 'gross' => $gross],
        ];
    }
}
