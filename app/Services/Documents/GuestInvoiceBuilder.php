<?php

namespace App\Services\Documents;

use App\Enums\BreakdownCode;
use App\Models\Landlord;
use App\Models\Reservation;
use App\Services\Settings;
use App\Support\Money;

/**
 * Builds the lines of the guest invoice (landlord → guest) from the reservation breakdown.
 * Everything is in integer fils. The gross total always equals total guest paid, or a problem is reported.
 *
 * VAT (decided with Mazen 2026-12-11, setting `guest_vat_rule`, to be confirmed by the tax agent):
 * - Landlord not VAT-registered: no VAT on any line. A VAT line from Hostaway is a problem.
 * - Landlord registered: accommodation, cleaning, other fees and discounts are taxable at the VAT rate;
 *   Tourism Dirham and municipality fees carry no VAT.
 *   - Hostaway sends a VAT line: the other lines are net and that line is the VAT (it must be the VAT
 *     rate on the taxable lines, within one fil per line).
 *   - No VAT line: the taxable lines are treated as including VAT.
 */
class GuestInvoiceBuilder
{
    private const TAXABLE = [
        BreakdownCode::Accommodation, BreakdownCode::ExtraGuestFee, BreakdownCode::PetFee,
        BreakdownCode::OtherGuestFee, BreakdownCode::CleaningFee, BreakdownCode::Discount,
    ];

    public function __construct(private Settings $settings) {}

    /**
     * @return array{lines: list<array<string, mixed>>, net: int, vat: int, gross: int, vat_method: string, problems: array<string, array<string, mixed>>}
     */
    public function build(Reservation $reservation, Landlord $landlord): array
    {
        $rateBp = Money::basisPoints($this->settings->get('vat_rate'));
        $rule = $this->settings->get('guest_vat_rule');
        $registered = $landlord->vat_registered === true;
        $problems = [];

        $source = $reservation->lines->filter(fn ($l) => $l->code->isGuestComponent() && $l->code !== BreakdownCode::VatCollected)->values();

        // A discount is shown in the Discount column of the accommodation line, not as a line of its own.
        $accommodationAt = $source->search(fn ($l) => $l->code === BreakdownCode::Accommodation);
        $discount = 0;

        if ($accommodationAt !== false) {
            $discount = $source->where('code', BreakdownCode::Discount)->sum(fn ($l) => Money::fils($l->amount));
            $accommodation = $source[$accommodationAt];
            $source = $source->reject(fn ($l) => $l->code === BreakdownCode::Discount)->values();
            $accommodationAt = $source->search(fn ($l) => $l === $accommodation);
        }

        $vatLine = $reservation->lines->where('code', BreakdownCode::VatCollected)->sum(fn ($l) => Money::fils($l->amount));

        $amounts = $source->map(fn ($l, $i) => Money::fils($l->amount) + ($i === $accommodationAt ? $discount : 0))->all();
        $taxable = $source->map(fn ($l) => $registered && in_array($l->code, self::TAXABLE, true))->all();
        $taxableAmounts = array_map(fn ($amount, $isTaxable) => $isTaxable ? $amount : 0, $amounts, $taxable);
        $taxableSum = array_sum($taxableAmounts);
        $vatParts = array_map(fn () => 0, $amounts);
        $method = 'none';

        if (! $registered) {
            $treatment = $this->settings->get('unregistered_vat_collected');

            if ($vatLine !== 0 && $treatment === 'owner_rent' && $accommodationAt !== false) {
                // [RULE] Accountant's answer (setting): the channel's VAT goes to the owner as part of the rent.
                $amounts[$accommodationAt] += $vatLine;
            } elseif ($vatLine !== 0) {
                $problems['guest_vat_mismatch'] = ['reason' => 'Hostaway reports VAT collected but the landlord is not VAT-registered.'
                    .($treatment === 'hold' ? ' Waiting for the accountant\'s answer (Accountant questions).' : ''), 'hostaway_vat' => Money::decimal($vatLine)];
            }
        } elseif ($rule === 'hold') {
            $problems['guest_vat_rule_hold'] = ['reason' => 'Invoicing for VAT-registered landlords is on hold in Settings.'];
        } elseif ($vatLine !== 0) {
            // Hostaway's lines are net; its VAT line is the VAT.
            $method = 'hostaway_line';
            $expected = Money::ratio($taxableSum, $rateBp, 10000);
            $tolerance = max(1, count(array_filter($taxable)));

            // [RULE] Where the channel charged no VAT on the cleaning fee, cleaning carries none (Owner, 2026-12-16).
            if (abs($expected - $vatLine) > $tolerance) {
                $isCleaning = $source->map(fn ($l) => $l->code === BreakdownCode::CleaningFee)->all();
                $withoutCleaning = array_map(fn ($amount, $cleaning) => $cleaning ? 0 : $amount, $taxableAmounts, $isCleaning);
                $expectedWithoutCleaning = Money::ratio(array_sum($withoutCleaning), $rateBp, 10000);

                if (in_array(true, $isCleaning, true) && abs($expectedWithoutCleaning - $vatLine) <= $tolerance) {
                    $taxable = array_map(fn ($isTaxable, $cleaning) => $isTaxable && ! $cleaning, $taxable, $isCleaning);
                    $taxableAmounts = $withoutCleaning;
                    $taxableSum = array_sum($taxableAmounts);
                    $expected = $expectedWithoutCleaning;
                }
            }

            if (abs($expected - $vatLine) > $tolerance) {
                $problems['guest_vat_mismatch'] = [
                    'reason' => 'Hostaway\'s VAT line is not the VAT rate on the taxable lines.',
                    'taxable_net' => Money::decimal($taxableSum), 'expected_vat' => Money::decimal($expected), 'hostaway_vat' => Money::decimal($vatLine),
                ];
            }

            $vatParts = Money::allocate($vatLine, $taxableAmounts);
        } elseif ($rule === 'hostaway_line_only') {
            $problems['guest_vat_mismatch'] = ['reason' => 'The landlord is VAT-registered but Hostaway sent no VAT line.'];
        } else {
            // Prices include VAT: take the VAT out of the taxable lines.
            $method = 'inclusive';
            $vatParts = Money::allocate(Money::ratio($taxableSum, $rateBp, 10000 + $rateBp), $taxableAmounts);
        }

        $lines = [];

        foreach ($source as $i => $line) {
            $gross = $method === 'hostaway_line' ? $amounts[$i] + $vatParts[$i] : $amounts[$i];
            $net = $gross - $vatParts[$i];
            $quantity = $line->code === BreakdownCode::Accommodation && $reservation->nights > 0 ? $reservation->nights : 1;
            // The discount in net terms: what the line would have been without it, less what it is.
            $lineDiscount = $i === $accommodationAt && $discount !== 0
                ? -($method === 'inclusive' ? Money::ratio($discount, 10000, 10000 + $rateBp) : $discount)
                : 0;

            $lines[] = [
                'code' => $line->code->value,
                'description' => $this->describe($line->code, $line->channel_label, $quantity),
                'quantity' => $quantity,
                'unit_price' => Money::ratio($net + $lineDiscount, 1, $quantity),
                'discount' => $lineDiscount,
                'net' => $net,
                'vat_rate' => $taxable[$i] ? $this->settings->get('vat_rate') : null,
                'vat' => $vatParts[$i],
                'gross' => $gross,
                'tax_code' => ! $registered ? null : ($taxable[$i] ? 'SR-DXB' : 'OS'),
            ];
        }

        $totals = ['net' => array_sum(array_column($lines, 'net')), 'vat' => array_sum(array_column($lines, 'vat')), 'gross' => array_sum(array_column($lines, 'gross'))];
        $total = Money::fils($reservation->total_guest_paid);

        if ($problems === [] && $totals['gross'] !== $total) {
            $problems['guest_total_mismatch'] = ['invoice_total' => Money::decimal($totals['gross']), 'total_guest_paid' => Money::decimal($total)];
        }

        return ['lines' => $lines, ...$totals, 'vat_method' => $method, 'problems' => $problems];
    }

    private function describe(BreakdownCode $code, ?string $channelLabel, int $quantity): string
    {
        $label = match ($code) {
            BreakdownCode::Accommodation => 'Accommodation, '.$quantity.' '.($quantity === 1 ? 'night' : 'nights'),
            BreakdownCode::OtherGuestFee => filled($channelLabel) ? $channelLabel : 'Other fee',
            default => $code->label(),
        };

        return mb_substr($label, 0, 255);
    }
}
