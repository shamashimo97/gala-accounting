<?php

namespace App\Services\Hostaway;

use App\Enums\BreakdownCode;
use App\Enums\ReservationStatus;
use App\Models\FinanceFieldMapping;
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
