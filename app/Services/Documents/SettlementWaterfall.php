<?php

namespace App\Services\Documents;

use App\Support\Money;

/**
 * One reservation's money from A to Z, as a running balance that starts at what the guest paid and ends at zero.
 *
 *   What the guest paid
 *   − what the channel keeps before paying out (host fee, payment processing, adjustments)
 *   = paid out to Gala Guests
 *   − Tourism Dirham / municipality fee (to DTCM), cleaning fee (kept by Gala Guests), guest VAT (owner's VAT),
 *     booking agent commission
 *   = gross rental revenue to share
 *   − management fee (Gala Guests)
 *   − owner rental share
 *   = 0.00
 *
 * [RULE] Built only from the fee calculation (FeeCalculator::calculate, or the frozen `fee` of a fee document),
 * so it always agrees with the management fee charged. The owner's share is the remainder: the same rule as
 * the owner statement (revenue + guest VAT − channel charges − management fee incl. VAT).
 * Nothing is recalculated here; this explains, it does not decide.
 *
 * Every amount returned is a decimal string; percentages are of the figure named in the row.
 */
class SettlementWaterfall
{
    /**
     * @param  array<string, mixed>  $fee  the fee array (with `inputs` as decimal strings)
     * @return array{guest_items: list<array>, rows: list<array>, owner_receives: string, balance: string, payout_check: array|null}
     */
    public static function fromFee(array $fee, string $channel): array
    {
        $in = array_map(fn ($v) => Money::fils($v), $fee['inputs'] ?? []);
        $get = fn (string $key) => $in[$key] ?? 0;

        $vatInBase = ($fee['guest_vat_in_base'] ?? 'excluded') === 'included';
        $guestPaid = $get('total_guest_paid');
        $vat = $vatInBase ? 0 : $get('guest_vat');

        // What the guest paid, item by item (net of VAT where VAT is shown on its own).
        $items = array_values(array_filter([
            ['label' => 'Accommodation', 'amount' => $get('accommodation')],
            ['label' => 'Discounts', 'amount' => $get('discounts')],
            ['label' => 'Extra guest, pet and other fees', 'amount' => $get('other_revenue_fees')],
            ['label' => 'Cleaning fee', 'amount' => $get('cleaning_fee')],
            ['label' => 'Tourism Dirham and municipality fee', 'amount' => $get('pass_through_fees')],
            ['label' => 'VAT', 'amount' => $vat],
        ], fn ($i) => $i['amount'] !== 0));
        $itemised = array_sum(array_column($items, 'amount'));

        if ($itemised !== $guestPaid) {
            $items[] = ['label' => 'Difference to the channel\'s total', 'amount' => $guestPaid - $itemised];
        }

        $rows = [];
        $balance = $guestPaid;
        $pct = fn (int $part, int $of) => $of === 0 ? null : rtrim(rtrim(number_format($part * 100 / $of, 2, '.', ''), '0'), '.');
        $start = function (string $label, int $amount, ?string $note = null) use (&$rows) {
            $rows[] = ['kind' => 'start', 'label' => $label, 'amount' => $amount, 'percent' => null, 'note' => $note, 'balance' => $amount];
        };
        $less = function (string $label, int $amount, ?string $percent, ?string $note = null) use (&$rows, &$balance) {
            if ($amount === 0) {
                return;
            }
            $balance -= $amount;
            $rows[] = ['kind' => 'less', 'label' => $label, 'amount' => -$amount, 'percent' => $percent, 'note' => $note, 'balance' => $balance];
        };
        $total = function (string $label, ?string $note = null) use (&$rows, &$balance) {
            $rows[] = ['kind' => 'total', 'label' => $label, 'amount' => $balance, 'percent' => null, 'note' => $note, 'balance' => $balance];
        };

        // 1. Guest → channel.
        $start('Guest paid', $guestPaid, 'Total the guest paid on '.$channel);

        // 2. What the channel keeps before paying out.
        $host = $get('ota_host_commission');
        $processing = $get('ota_payment_processing');
        $resolution = -$get('ota_resolution'); // stored as a signed adjustment: negative = kept by the channel
        $less($channel.' host / channel fee', $host, $pct($host, $guestPaid), 'of guest paid');
        $less($channel.' payment processing fee', $processing, $pct($processing, $guestPaid), 'of guest paid');
        $less($channel.' resolution / adjustment', $resolution, null);
        $channelTotal = $host + $processing + $resolution;
        $total('Paid out to Gala Guests', $channelTotal !== 0 ? 'Guest paid less '.Money::format(Money::decimal($channelTotal)).' kept by '.$channel : 'Nothing kept by the channel');
        $payout = $balance;

        // 3. Amounts that are not rental revenue.
        $pass = $get('pass_through_fees');
        $cleaning = $get('cleaning_fee');
        $agent = $get('agent_commission');
        $less('Tourism Dirham and municipality fee', $pass, null, 'Passed to DTCM');
        $less('Cleaning fee', $cleaning, null, 'Kept by Gala Guests for cleaning');
        $less('VAT on the guest invoice', $vat, null, 'Owner\'s output VAT, paid to the owner');
        $less('Booking agent commission', $agent, $pct($agent, $payout), 'of payout');
        $total('Gross rental revenue to share', 'Shared between the owner and the management fee');
        $revenue = $balance;

        // 4. The split.
        $feeGross = Money::fils($fee['gross'] ?? 0);
        $feeVat = Money::fils($fee['vat'] ?? 0);
        $feeNote = ($fee['fee_percent'] ?? '0').'% of fee base '.Money::format($fee['fee_base'] ?? '0')
            .(($fee['vat_mode'] ?? 'inclusive') === 'exclusive' ? ' + VAT ' : ', incl. VAT ').Money::format(Money::decimal($feeVat));
        $less('Management fee (Gala Guests)', $feeGross, $pct($feeGross, $revenue), $feeNote);
        $owner = $balance;
        $balance -= $owner;
        $rows[] = ['kind' => 'less', 'label' => 'Owner rental share', 'amount' => -$owner, 'percent' => $pct($owner, $revenue), 'note' => 'of gross rental revenue', 'balance' => $balance];
        $total('Balance');

        $expected = $get('expected_payout');
        $payoutCheck = $expected === 0 || $expected === $payout ? null : [
            'channel_figure' => Money::decimal($expected),
            'worked_out' => Money::decimal($payout),
            'difference' => Money::decimal($expected - $payout),
        ];

        $decimal = fn (array $row) => ['amount' => Money::decimal($row['amount']), 'balance' => Money::decimal($row['balance'])] + $row;

        return [
            'guest_items' => array_map(fn ($i) => ['label' => $i['label'], 'amount' => Money::decimal($i['amount'])], $items),
            'rows' => array_map($decimal, $rows),
            'owner_receives' => Money::decimal($owner + $vat),
            'balance' => Money::decimal($balance),
            'payout_check' => $payoutCheck,
        ];
    }
}
