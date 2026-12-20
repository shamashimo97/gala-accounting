<?php

namespace App\Services\Statements;

use App\Models\Account;
use App\Models\JournalEntry;
use App\Models\Landlord;
use App\Models\Property;
use App\Models\PropertyStatement;
use App\Support\Money;
use Carbon\CarbonImmutable;

/**
 * The owner balance carried from one monthly statement to the next (Owner, 20 Dec 2026).
 *
 * [RULE] Each property statement carries the owner's balance forward:
 *
 *   brought forward (what the earlier statements told the owner, less what was paid)
 * + adjustments to earlier statements (a stay cancelled, extended, re-priced or invoiced late, an expense
 *   entered late: what is due now for the earlier months less what the earlier statements showed)
 * + net to owner this month (all the owner's properties)
 * + payments made for the owner this month (ledger, e.g. service charges paid from client money)
 * − paid to the owner this month
 * = balance carried forward: credit = Gala owes the owner (paid on the 15th, or held at the owner's
 *   instruction); debit = the owner owes Gala, taken off the next payout.
 *
 * "What the earlier statements showed" is the frozen figures of each final statement (its month and the
 * adjustments it carried, so an adjustment is shown once); a draft statement is live, so it shows what
 * is due now. The balance runs from config gala.owner_balance_from (1 Oct 2026, the accounting period
 * in scope); nothing before it is carried. Fee calculation is untouched: the figures are the statements'.
 *
 * Amounts in fils inside, decimal strings in what is returned.
 */
class OwnerBalance
{
    /** @var array<string, array> one result per landlord and month for the life of this instance */
    private array $cache = [];

    public function __construct(private OwnerExpenseService $expenses) {}

    public function forget(): void
    {
        $this->cache = [];
    }

    public static function from(): string
    {
        return (string) config('gala.owner_balance_from', '2026-10');
    }

    /** The owner's balance for the month across all their properties, with each property's part. */
    public function forLandlord(Landlord $landlord, string $period, PropertyStatementService $statements): ?array
    {
        $from = self::from();
        if ($period < $from) {
            return null;
        }

        return $this->cache[$landlord->id.'|'.$period] ??= $this->compute($landlord, $period, $statements);
    }

    private function compute(Landlord $landlord, string $period, PropertyStatementService $statements): array
    {
        $from = self::from();
        $properties = Property::where('landlord_id', $landlord->id)->orderBy('official_name')->get();
        $parts = [];

        foreach ($properties as $property) {
            $parts[$property->id] = $this->forProperty($property, $period, $statements);
        }

        // Owner-level ledger movements on Due from Gala that are not a stay: payouts, and the rest
        // (payments made for the owner, other adjustments).
        $start = CarbonImmutable::parse($from.'-01')->toDateString();
        $monthStart = CarbonImmutable::parse($period.'-01');
        $end = $monthStart->endOfMonth()->toDateString();
        $due = Account::of(Account::LANDLORD, Account::DUE_FROM_GALA)->id;

        $ledger = JournalEntry::standing()->posted()->where('book', Account::LANDLORD)->where('landlord_id', $landlord->id)
            ->whereNull('reservation_id')->whereBetween('entry_date', [$start, $end])
            ->with('lines')->orderBy('entry_date')->orderBy('id')->get()
            ->map(fn (JournalEntry $e) => [
                'date' => $e->entry_date->toDateString(), 'ref' => $e->ref, 'label' => $e->description,
                'payout' => $e->stage === 'S8', 'bank_reference' => $e->details['bank_reference'] ?? null,
                'amount' => (int) $e->lines->where('account_id', $due)->sum(fn ($l) => Money::fils($l->debit) - Money::fils($l->credit)),
            ])->filter(fn ($i) => $i['amount'] !== 0)->values();

        $before = $ledger->filter(fn ($i) => $i['date'] < $monthStart->toDateString());
        $in = $ledger->filter(fn ($i) => $i['date'] >= $monthStart->toDateString());

        $broughtForward = array_sum(array_column($parts, 'brought_forward')) + (int) $before->sum('amount');
        $adjustments = [];
        foreach ($properties as $property) {
            foreach ($parts[$property->id]['adjustments'] as $item) {
                $adjustments[] = $item + ['property_id' => $property->id, 'property' => $property->official_name];
            }
        }
        $adjustmentsTotal = array_sum(array_column($parts, 'adjustments_total'));
        $net = array_sum(array_column($parts, 'month'));
        $otherItems = $in->where('payout', false)->values();
        $payouts = $in->where('payout', true)->values();
        $other = (int) $otherItems->sum('amount');
        $paid = -(int) $payouts->sum('amount');
        $closing = $broughtForward + $adjustmentsTotal + $net + $other - $paid;

        $rule = $landlord->payout_rule ?: 'monthly';
        $position = match (true) {
            $closing > 0 && $rule === 'hold' => 'held',
            $closing > 0 => 'due_to_owner',
            $closing < 0 => 'due_from_owner',
            default => 'settled',
        };

        return [
            'from' => $from,
            'payout_rule' => $rule,
            'payout_rule_label' => Landlord::PAYOUT_RULES[$rule] ?? $rule,
            'payout_note' => $landlord->payout_note,
            'brought_forward' => Money::decimal($broughtForward),
            'adjustments' => array_map(fn ($a) => ['amount' => Money::decimal($a['amount'])] + $a, $adjustments),
            'adjustments_total' => Money::decimal($adjustmentsTotal),
            'properties' => $properties->map(fn (Property $p) => [
                'id' => $p->id, 'name' => $p->official_name,
                'net' => Money::decimal($parts[$p->id]['month']), 'adjustments' => Money::decimal($parts[$p->id]['adjustments_total']),
            ])->all(),
            'net' => Money::decimal($net),
            'other' => $otherItems->map(fn ($i) => ['amount' => Money::decimal($i['amount'])] + $i)->all(),
            'other_total' => Money::decimal($other),
            'payouts' => $payouts->map(fn ($i) => ['amount' => Money::decimal(-$i['amount'])] + $i)->all(),
            'paid_out' => Money::decimal($paid),
            'closing' => Money::decimal($closing),
            'position' => $position,
            'position_label' => match ($position) {
                'held' => 'Credit balance held for the owner'.($landlord->payout_note ? ': '.$landlord->payout_note : ' at their instruction'),
                'due_to_owner' => 'Credit balance due to the owner, paid on the 15th',
                'due_from_owner' => 'Debit balance: the owner owes Gala; it comes off the next payout',
                default => 'Settled: nothing due either way',
            },
            'to_pay' => Money::decimal($rule === 'hold' ? 0 : max(0, $closing)),
        ];
    }

    /**
     * One property's part: what the earlier statements showed (brought forward), the adjustments to them,
     * and this month's net to owner. Keys: "r:<reservation id>", "e:<owner expense id>".
     *
     * @return array{brought_forward: int, adjustments: list<array>, adjustments_total: int, month: int}
     */
    public function forProperty(Property $property, string $period, PropertyStatementService $statements): array
    {
        $from = self::from();
        $live = $statements->monthlyShares($property, $from, $period);
        $finals = PropertyStatement::where('property_id', $property->id)->where('status', PropertyStatement::FINAL)
            ->where('period', '>=', $from)->where('period', '<', $period)->get()->keyBy('period');

        $told = [];      // key => fils the statements before $period showed
        $liveCum = [];   // key => fils due now for the months before $period
        $meta = [];

        foreach ($live as $key => $row) {
            $meta[$key] = $row['meta'];
        }

        for ($m = CarbonImmutable::parse($from.'-01'); $m->format('Y-m') < $period; $m = $m->addMonthNoOverflow()) {
            $month = $m->format('Y-m');
            foreach ($live as $key => $row) {
                $liveCum[$key] = ($liveCum[$key] ?? 0) + ($row['months'][$month] ?? 0);
            }

            $statement = $finals->get($month);
            $payload = $statement?->data();
            if ($payload === null) {
                // Draft (or none): live, so it showed what is due now.
                foreach (array_keys($told + $liveCum) as $key) {
                    $told[$key] = $liveCum[$key] ?? 0;
                }

                continue;
            }

            foreach ($payload['reservations'] ?? [] as $r) {
                $key = 'r:'.$r['reservation_id'];
                $told[$key] = ($told[$key] ?? 0) + Money::fils($r['month']['owner_share'] ?? 0);
                $meta[$key] ??= ['label' => 'Reservation '.($r['hostaway_reservation_id'] ?? $r['reservation_id']), 'hostaway_reservation_id' => $r['hostaway_reservation_id'] ?? null, 'status' => $r['status'] ?? null];
            }
            foreach ($payload['expenses'] ?? [] as $e) {
                $key = 'e:'.$e['id'];
                $told[$key] = ($told[$key] ?? 0) + Money::fils($e['amount']);
                $meta[$key] ??= ['label' => ($e['concept'] ?? 'Expense').' ('.($e['date'] ?? '').')', 'kind' => 'expense'];
            }
            foreach ($payload['adjustments'] ?? [] as $a) {
                $told[$a['key']] = ($told[$a['key']] ?? 0) + Money::fils($a['amount']);
                $meta[$a['key']] ??= ['label' => $a['label'] ?? $a['key']];
            }
        }

        $adjustments = [];
        foreach (array_keys($told + $liveCum) as $key) {
            $difference = ($liveCum[$key] ?? 0) - ($told[$key] ?? 0);
            if ($difference === 0) {
                continue;
            }
            $adjustments[] = [
                'key' => $key,
                'label' => $meta[$key]['label'] ?? $key,
                'hostaway_reservation_id' => $meta[$key]['hostaway_reservation_id'] ?? null,
                'reason' => $this->reason($key, $meta[$key] ?? [], $told[$key] ?? 0, $liveCum[$key] ?? 0),
                'shown_before' => Money::decimal($told[$key] ?? 0),
                'due_now' => Money::decimal($liveCum[$key] ?? 0),
                'amount' => $difference,
            ];
        }

        $month = 0;
        foreach ($live as $row) {
            $month += $row['months'][$period] ?? 0;
        }

        return [
            'brought_forward' => array_sum($told),
            'adjustments' => $adjustments,
            'adjustments_total' => array_sum(array_column($adjustments, 'amount')),
            'month' => $month,
        ];
    }

    private function reason(string $key, array $meta, int $told, int $due): string
    {
        if (str_starts_with($key, 'e:')) {
            return $told === 0 ? 'Expense or extra entered after the earlier statement' : ($due === 0 ? 'Expense or extra removed or excluded since the earlier statement' : 'Expense or extra changed since the earlier statement');
        }

        return match (true) {
            ($meta['status'] ?? null) === 'cancelled' => 'Cancelled after the earlier statement',
            $told === 0 => 'Not on the earlier statement (booked, changed or invoiced later)',
            $due === 0 => 'No longer due to the owner',
            $due > $told => 'More now: extended, re-priced or a lower fee since the earlier statement',
            default => 'Less now: shortened, re-priced or a refund since the earlier statement',
        };
    }
}
