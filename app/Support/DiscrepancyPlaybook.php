<?php

namespace App\Support;

use App\Models\BankLine;
use App\Models\Discrepancy;
use App\Services\Bank\ReservationAllocator;
use Illuminate\Support\Collection;

/**
 * What to do next about each kind of discrepancy, and who does it: the road to zero open items.
 *
 * Shown at the top of Discrepancies as one card per kind (count, the next action, who acts) and as a
 * "Next step" button on every row, so nobody has to work out where a discrepancy is fixed.
 */
class DiscrepancyPlaybook
{
    /** Kinds in the order they should be worked: clearing the first ones closes many of the later ones by itself. */
    public const PLAYS = [
        'bank_unmatched' => ['actor' => 'You', 'action' => 'Allocate each credit to its reservation (or explain it)', 'why' => 'Almost every credit is a guest payment. Allocating it also clears the matching "money expected" item.'],
        'missing_money' => ['actor' => 'You', 'action' => 'Allocate the bank credits first, then record cash / crypto or chase the channel', 'why' => 'Most of these close by themselves once the credit that paid them is allocated.'],
        'receipt_not_in_bank' => ['actor' => 'You', 'action' => 'Upload the missing bank statement or match the receipt', 'why' => 'A receipt is in the books but not on the bank yet.'],
        'payout_not_in_bank' => ['actor' => 'You', 'action' => 'Match the payout on the bank statement', 'why' => 'A payout to an owner is recorded but the bank does not show it.'],
        'bank_cycle_overdue' => ['actor' => 'You', 'action' => 'Upload the bank statement', 'why' => 'Nothing can be matched for a period without its statement.'],
        'payout_partial' => ['actor' => 'Accountant', 'action' => 'Check the channel\'s payout report and book the variance', 'why' => 'The channel paid less than Hostaway expects (commission VAT, adjustments).'],
        'payout_overpaid' => ['actor' => 'Accountant', 'action' => 'Book the extra as a variance', 'why' => 'The channel paid more than expected.'],
        'payout_unmatched_line' => ['actor' => 'Accountant', 'action' => 'Link the payout line to its reservation', 'why' => 'A payout report line names no reservation we know.'],
        'property_statement_difference' => ['actor' => 'System', 'action' => 'Re-pull Hostaway and regenerate the month\'s property statements', 'why' => 'Hostaway changed after the books; usually closes on the next statement run.'],
        'ledger_behind_hostaway' => ['actor' => 'System', 'action' => 'Re-derive the reservation from Hostaway', 'why' => 'Hostaway changed after the date of supply was booked.'],
        'hostaway_drift' => ['actor' => 'Accountant', 'action' => 'Issue a credit note or adjust in Hostaway', 'why' => 'The invoiced amount no longer matches Hostaway.'],
        'guest_vat_mismatch' => ['actor' => 'Accountant', 'action' => 'Fix the VAT on the reservation in Hostaway or accept it with a note', 'why' => 'Guest VAT does not follow the VAT rule.'],
        'breakdown_sum_mismatch' => ['actor' => 'Accountant', 'action' => 'Classify the missing Hostaway fields', 'why' => 'The breakdown does not add up to what the guest paid.'],
        'payout_mismatch' => ['actor' => 'Accountant', 'action' => 'Check the OTA deductions on the reservation', 'why' => 'Commission and fees do not tie to the payout.'],
        'unclassified_finance_field' => ['actor' => 'Accountant', 'action' => 'Classify the Hostaway finance field once', 'why' => 'A new Hostaway field needs a home in the books.'],
    ];

    /**
     * One card per kind with open items, worked in playbook order.
     *
     * @return Collection<int, array{type: string, label: string, count: int, actor: string, action: string, why: string, url: string}>
     */
    public function plays(): Collection
    {
        $counts = Discrepancy::active()->selectRaw('type, count(*) as n')->groupBy('type')->pluck('n', 'type');
        $order = array_flip(array_keys(self::PLAYS));

        return $counts->map(fn ($n, $type) => [
            'type' => $type, 'label' => Discrepancy::TYPES[$type] ?? $type, 'count' => (int) $n,
            'actor' => self::PLAYS[$type]['actor'] ?? 'Accountant', 'action' => self::PLAYS[$type]['action'] ?? 'Open and resolve with a note', 'why' => self::PLAYS[$type]['why'] ?? '',
            'url' => $this->kindUrl($type),
        ])->sortBy(fn ($p) => $order[$p['type']] ?? 99)->values();
    }

    /** Where a whole kind is worked. */
    private function kindUrl(string $type): string
    {
        return match ($type) {
            'bank_unmatched' => route('bank.review', ['queue' => 'unmatched']),
            'missing_money' => route('bank.missing'),
            'bank_cycle_overdue' => route('bank.index'),
            default => route('discrepancies.index', ['type' => $type]),
        };
    }

    /**
     * The next step for each discrepancy on the page: a button label, a link and, for a bank credit, the reservation it most likely is.
     *
     * @param  iterable<Discrepancy>  $discrepancies
     * @return array<int, array{label: string, url: string, hint: ?string}>
     */
    public function steps(iterable $discrepancies): array
    {
        $lineIds = collect($discrepancies)->filter(fn (Discrepancy $d) => $d->type === 'bank_unmatched' && str_starts_with((string) $d->subject, 'bank:'))
            ->map(fn (Discrepancy $d) => (int) substr($d->subject, 5))->values();
        $lines = BankLine::whereIn('id', $lineIds)->whereNotNull('bank_account_id')->with('account')->get()->keyBy('id');
        $allocator = app(ReservationAllocator::class);
        $steps = [];

        foreach ($discrepancies as $d) {
            $line = str_starts_with((string) $d->subject, 'bank:') ? $lines->get((int) substr($d->subject, 5)) : null;
            if ($line && $line->amount > 0 && $line->status !== 'matched') {
                $best = $allocator->rank($line, '', 1)->first();
                $steps[$d->id] = [
                    'label' => 'Allocate to reservation', 'url' => route('bank.review', ['queue' => 'all', 'line' => $line->id]).'#allocate',
                    'hint' => $best ? 'Likely '.($best['movement']->reservation?->guest_name ?? $best['movement']->reference).' · '.Money::format(Money::decimal($best['remaining']))
                        .($best['difference'] !== 0 ? ' ('.($best['difference'] > 0 ? '+' : '−').Money::format(Money::decimal(abs($best['difference']))).')' : '').' · '.$best['score'].'%' : null,
                ];

                continue;
            }
            $steps[$d->id] = match (true) {
                $d->type === 'bank_unmatched' && $d->link !== null => ['label' => 'Explain the payment', 'url' => url($d->link), 'hint' => null],
                $d->type === 'missing_money' => ['label' => 'Find the payment', 'url' => route('bank.review', ['queue' => 'unmatched', 'q' => $d->reservation?->guest_name]), 'hint' => null],
                $d->link !== null => ['label' => 'Open', 'url' => url($d->link), 'hint' => null],
                $d->reservation !== null => ['label' => 'Open reservation', 'url' => route('reservations.show', $d->reservation), 'hint' => null],
                default => ['label' => 'Open', 'url' => route('discrepancies.index', ['type' => $d->type]), 'hint' => null],
            };
        }

        return $steps;
    }
}
