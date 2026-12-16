<?php

namespace App\Services\Hostaway;

use App\Enums\BreakdownCode;
use App\Enums\ReservationStatus;
use App\Models\FinanceFieldMapping;
use App\Services\Settings;
use App\Support\Money;

/**
 * Turns Hostaway's finance fields into normalised breakdown lines and runs the two integrity checks.
 *
 * [RULE] Components must sum exactly to total guest paid, and the net of OTA deductions must equal the
 * expected payout from the channel. Anything that does not tie is returned as an issue; nothing is
 * guessed. A finance field we have no mapping for is kept as "not classified" and is itself an issue.
 */
class BreakdownDeriver
{
    /**
     * @param  array<string, mixed>  $payload  raw Hostaway reservation
     * @return array{lines: list<array<string, mixed>>, total: int, expected_payout: int|null, payout_source: string|null, issues: array<string, array<string, mixed>>}
     */
    public function derive(array $payload): array
    {
        $mappings = FinanceFieldMapping::pluck('code', 'hostaway_name');
        $lines = [];

        foreach ((array) ($payload['financeField'] ?? []) as $index => $field) {
            if (! is_array($field) || ! empty($field['isDeleted'])) {
                continue;
            }

            $amount = Money::fils($field['total'] ?? $field['value'] ?? 0);

            if ($amount === 0) {
                continue;
            }

            $code = $mappings[FinanceFieldMapping::normalise($field['name'] ?? '')] ?? BreakdownCode::Unclassified;

            // Stored signed: discounts and what the channel keeps are negative.
            if (in_array($code, [BreakdownCode::Discount, BreakdownCode::OtaHostCommission, BreakdownCode::OtaPaymentProcessing], true)) {
                $amount = -abs($amount);
            }

            $lines[] = [
                'code' => $code,
                'channel_label' => $field['title'] ?? $field['alias'] ?? $field['name'] ?? null,
                'source_name' => $field['name'] ?? null,
                'source_type' => $field['type'] ?? null,
                'amount' => $amount,
                'sort' => $index,
            ];
        }

        $total = Money::fils($payload['totalPrice'] ?? 0);
        $sum = fn (callable $filter) => array_sum(array_map(fn ($l) => $l['amount'], array_filter($lines, fn ($l) => $filter($l['code']))));

        $components = $sum(fn (BreakdownCode $c) => $c->isGuestComponent());
        $taxable = $sum(fn (BreakdownCode $c) => ! in_array($c, [BreakdownCode::TourismDirham, BreakdownCode::MunicipalityFee, BreakdownCode::VatCollected], true) && $c->isGuestComponent());
        $uplift = $this->expediaUplift($payload, $components, $taxable, $total, count($lines));
        $lines = [...$lines, ...$uplift];
        $components += array_sum(array_column($uplift, 'amount'));
        $sum = fn (callable $filter) => array_sum(array_map(fn ($l) => $l['amount'], array_filter($lines, fn ($l) => $filter($l['code']))));
        $deductions = $sum(fn (BreakdownCode $c) => $c->isOtaDeduction());
        $computedPayout = $total + $deductions;

        [$reportedPayout, $reportedFrom] = $this->reportedPayout($payload, $lines);

        $issues = [];

        if (ReservationStatus::fromHostaway($payload['status'] ?? null)->isChecked()) {
            $unclassified = array_values(array_filter($lines, fn ($l) => $l['code'] === BreakdownCode::Unclassified));

            if ($lines === [] && $total !== 0) {
                $issues['no_finance_breakdown'] = ['total_guest_paid' => Money::decimal($total)];
            } elseif ($components !== $total) {
                $issues['breakdown_sum_mismatch'] = [
                    'components_sum' => Money::decimal($components),
                    'total_guest_paid' => Money::decimal($total),
                    'difference' => Money::decimal($components - $total),
                ];
            }

            if ($unclassified !== []) {
                $issues['unclassified_finance_field'] = [
                    'fields' => array_map(fn ($l) => ['name' => $l['source_name'], 'label' => $l['channel_label'], 'amount' => Money::decimal($l['amount'])], $unclassified),
                ];
            }

            if ($reportedPayout !== null && $reportedPayout !== $computedPayout) {
                $issues['payout_mismatch'] = [
                    'total_guest_paid' => Money::decimal($total),
                    'ota_deductions' => Money::decimal($deductions),
                    'computed_payout' => Money::decimal($computedPayout),
                    'channel_payout' => Money::decimal($reportedPayout),
                    'channel_payout_from' => $reportedFrom,
                    'difference' => Money::decimal($computedPayout - $reportedPayout),
                ];
            }
        }

        return [
            'lines' => $lines,
            'total' => $total,
            'expected_payout' => $reportedPayout ?? $computedPayout,
            'payout_source' => $reportedPayout !== null ? 'channel' : 'derived',
            'issues' => $issues,
        ];
    }

    /**
     * Expedia charges 12% on top of everything and Hostaway gives no field for it. Once the accountant
     * has said what it is (setting `expedia_uplift_treatment`), the gap is split into lines; only an
     * exact 12% gap (within a fil per line) is treated this way, anything else still does not tie.
     *
     * @return list<array<string, mixed>>
     */
    private function expediaUplift(array $payload, int $components, int $taxable, int $total, int $sort): array
    {
        $treatment = app(Settings::class)->get('expedia_uplift_treatment');
        $gap = $total - $components;

        if ($treatment === 'hold' || $gap <= 0 || ! str_contains(strtolower((string) ($payload['channelName'] ?? '')), 'expedia')
            || abs(Money::ratio($components, 12, 100) - $gap) > 2) {
            return [];
        }

        $line = fn (BreakdownCode $code, string $label, int $amount) => [
            'code' => $code, 'channel_label' => $label, 'source_name' => 'derived:expedia_uplift', 'source_type' => 'derived', 'amount' => $amount, 'sort' => $sort++,
        ];

        if ($treatment === 'accommodation') {
            return [$line(BreakdownCode::OtherGuestFee, 'Expedia 12% (part of the rent)', $gap)];
        }

        // VAT is 5% of what VAT applies to (not the Tourism Dirham), so it matches the guest invoice;
        // the rest of the 12% is the municipality fee.
        $vat = Money::ratio($taxable, Money::basisPoints(app(Settings::class)->get('vat_rate')), 10000);

        return [
            $line(BreakdownCode::VatCollected, 'Expedia 12%: VAT', $vat),
            $line(BreakdownCode::MunicipalityFee, 'Expedia 12%: municipality fee', $gap - $vat),
        ];
    }

    /**
     * The channel's own payout figure, if Hostaway carries one.
     *
     * @return array{0: int|null, 1: string|null}
     */
    private function reportedPayout(array $payload, array $lines): array
    {
        $fromLines = array_filter($lines, fn ($l) => $l['code'] === BreakdownCode::ExpectedPayout);

        if ($fromLines !== []) {
            return [array_sum(array_column($fromLines, 'amount')), implode(', ', array_column($fromLines, 'source_name'))];
        }

        foreach (config('hostaway.payout_fields') as $field) {
            if (isset($payload[$field]) && Money::fils($payload[$field]) !== 0) {
                return [Money::fils($payload[$field]), $field];
            }
        }

        return [null, null];
    }
}
