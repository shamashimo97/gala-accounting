<?php

namespace App\Services\Reconciliation;

use App\Models\Account;
use App\Models\JournalEntry;
use App\Models\Landlord;
use App\Models\OwnerExpense;
use App\Models\Property;
use App\Models\Reservation;
use App\Services\Statements\PayableBalance;
use App\Support\Dubai;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Owner payout reconciliation on the payout cycle (Owner, 2026-12-16).
 *
 * Statements stay per calendar month; payouts run on a cycle: stays from the 15th to the 14th of the next
 * month, paid on the 15th. Each cycle must net to zero for each owner:
 *
 *   owed       = carried from the previous cycle + earned in the cycle
 *   paid       = payouts dated from the payout day (15th) to the day before the next one (14th)
 *   difference = owed − paid            0 = settled, > 0 underpaid, < 0 overpaid; carried into the next cycle
 *
 * [RULE] Earned in the cycle = the owner's full net on every stay whose date of supply falls in the cycle
 * (rent and guest VAT less OTA charges, management fee, cleaning and government fees, from the landlord's
 * ledger, whatever date the deductions were posted), plus the expected deductions of stays still on a pro
 * forma (as on the payout screen), plus other ledger adjustments dated in the cycle, plus owner expenses and
 * extras dated in the cycle (they are on the property statements, so the owner is paid net of them).
 * Reversed entries and their reversals both drop out, so a corrected stay counts once, at its corrected figure.
 */
class OwnerPayoutReconciliation
{
    public const PAY_DAY = 15;

    public function __construct(private PayableBalance $payable) {}

    /** The cycle that a date belongs to: start (15th) and end (14th). */
    public static function cycleOf(CarbonImmutable $date): array
    {
        $start = $date->day >= self::PAY_DAY ? $date->day(self::PAY_DAY) : $date->subMonthNoOverflow()->day(self::PAY_DAY);

        return [$start->startOfDay(), $start->addMonthNoOverflow()->day(self::PAY_DAY - 1)->startOfDay()];
    }

    /** "2026-11" names the cycle 15 Nov – 14 Dec 2026, paid on 15 Dec. */
    public static function cycleFromKey(string $key): array
    {
        if (! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $key)) {
            throw ValidationException::withMessages(['cycle' => 'Give the cycle as YYYY-MM (the month it starts in).']);
        }

        return self::cycleOf(CarbonImmutable::parse($key.'-'.self::PAY_DAY, config('gala.timezone')));
    }

    /** Every owner, for one cycle. */
    public function summary(string $cycleKey): array
    {
        $rows = [];

        foreach (Landlord::orderBy('code')->get() as $landlord) {
            $cycles = $this->cycles($landlord);
            $row = collect($cycles)->firstWhere('key', $cycleKey);

            if ($row === null || ($row['owed'] === 0 && $row['paid'] === 0 && $row['earned'] === 0)) {
                continue;
            }

            $rows[] = ['landlord' => $landlord] + $row;
        }

        [$start, $end] = self::cycleFromKey($cycleKey);

        return [
            'key' => $cycleKey, 'start' => $start, 'end' => $end, 'pay_day' => $end->addDay(),
            'rows' => $rows,
            'totals' => [
                'owed' => array_sum(array_column($rows, 'owed')), 'paid' => array_sum(array_column($rows, 'paid')),
                'difference' => array_sum(array_column($rows, 'difference')),
                'flagged' => count(array_filter($rows, fn ($r) => in_array($r['status'], ['underpaid', 'overpaid', 'due', 'part_paid'], true))),
            ],
        ];
    }

    /**
     * Every cycle for one owner, oldest first, from the first activity to the current cycle.
     *
     * @return list<array{key: string, start: CarbonImmutable, end: CarbonImmutable, pay_day: CarbonImmutable, carried: int, earned: int, owed: int, paid: int, difference: int, status: string, items: list<array>, payouts: list<array>}>
     */
    public function cycles(Landlord $landlord): array
    {
        $items = $this->items($landlord);
        $payouts = $this->payouts($landlord);
        $dates = $items->pluck('date')->merge($payouts->pluck('date'));

        if ($dates->isEmpty()) {
            return [];
        }

        $today = Dubai::today()->toDateString();
        [$cursor] = self::cycleOf(CarbonImmutable::parse($dates->min()));
        // The first cycle with a payout but no earnings still has to show; so does the cycle running now.
        [$last] = self::cycleOf(CarbonImmutable::parse(max($dates->max(), $today)));

        $cycles = [];
        $carried = 0;

        for (; $cursor->lessThanOrEqualTo($last); $cursor = $cursor->addMonthNoOverflow()) {
            [$start, $end] = self::cycleOf($cursor);
            $payDay = $end->addDay();
            $windowEnd = $payDay->addMonthNoOverflow()->subDay();

            $in = $items->filter(fn ($i) => $i['date'] >= $start->toDateString() && $i['date'] <= $end->toDateString())->values();
            $out = $payouts->filter(fn ($p) => $p['date'] >= $payDay->toDateString() && $p['date'] <= $windowEnd->toDateString())->values();

            $earned = (int) $in->sum('amount');
            $owed = $carried + $earned;
            $paid = (int) $out->sum('amount');
            $difference = $owed - $paid;

            $status = match (true) {
                $today < $payDay->toDateString() => 'open',
                $owed === 0 && $paid === 0 => 'settled',
                $today <= $windowEnd->toDateString() && $paid === 0 && $owed > 0 => 'due',
                $today <= $windowEnd->toDateString() && $difference > 0 => 'part_paid',
                $difference === 0 => 'settled',
                $difference > 0 => 'underpaid',
                default => 'overpaid',
            };

            $cycles[] = [
                'key' => $start->format('Y-m'), 'start' => $start, 'end' => $end, 'pay_day' => $payDay, 'window_end' => $windowEnd,
                'carried' => $carried, 'earned' => $earned, 'owed' => $owed, 'paid' => $paid, 'difference' => $difference,
                'status' => $status, 'items' => $in->all(), 'payouts' => $out->all(),
            ];

            $carried = $difference;
        }

        return $cycles;
    }

    /** What the owner earned, item by item, each on the date it counts for the cycle. Amounts in fils. */
    private function items(Landlord $landlord): Collection
    {
        $due = Account::of(Account::LANDLORD, Account::DUE_FROM_GALA)->id;

        $entries = JournalEntry::standing()->posted()->where('book', Account::LANDLORD)->where('landlord_id', $landlord->id)
            ->with('lines')->orderBy('entry_date')->orderBy('id')->get();

        $supply = $entries->where('stage', 'S2')->whereNotNull('reservation_id')
            ->groupBy('reservation_id')->map(fn ($g) => $g->min(fn ($e) => $e->entry_date->toDateString()));

        $stays = [];
        $items = collect();

        foreach ($entries as $entry) {
            if ($entry->stage === 'S8' && $entry->reservation_id === null) {
                continue; // payouts are the other side
            }

            $movement = (int) $entry->lines->where('account_id', $due)->sum(fn ($l) => Money::fils($l->debit) - Money::fils($l->credit));
            if ($movement === 0) {
                continue;
            }

            if ($entry->reservation_id !== null) {
                $date = $supply[$entry->reservation_id] ?? $entry->entry_date->toDateString();
                $stays[$entry->reservation_id] ??= ['date' => $date, 'amount' => 0, 'stages' => []];
                $stays[$entry->reservation_id]['amount'] += $movement;
                $stays[$entry->reservation_id]['stages'][$entry->stage] = true;

                continue;
            }

            $items->push(['kind' => 'adjustment', 'date' => $entry->entry_date->toDateString(), 'amount' => $movement,
                'label' => $entry->description, 'ref' => $entry->ref]);
        }

        // Deductions not posted yet: stays still on a pro forma (management fee, cleaning, govt fees to come off).
        $pending = collect($this->payable->for($landlord)['items'])->keyBy('reservation_id');

        $reservations = Reservation::whereIn('id', array_keys($stays) ?: [0])->with('listing.property')->get()->keyBy('id');
        foreach ($stays as $id => $stay) {
            $reservation = $reservations[$id] ?? null;
            $hold = (int) ($pending[$id]['total'] ?? 0);
            $items->push([
                'kind' => 'stay', 'date' => $stay['date'], 'amount' => $stay['amount'] - $hold, 'pending_deductions' => $hold,
                'reservation_id' => $id, 'hostaway_reservation_id' => $reservation?->hostaway_reservation_id,
                'property' => $reservation?->listing?->property?->official_name,
                'check_in' => $reservation?->check_in?->toDateString(), 'check_out' => $reservation?->check_out?->toDateString(),
                'label' => 'Stay '.($reservation?->hostaway_reservation_id ?? $id), 'stages' => array_keys($stay['stages']),
            ]);
        }

        // Owner expenses and extras on the owner's property statements.
        $properties = Property::where('landlord_id', $landlord->id)->get();
        foreach ($properties as $property) {
            OwnerExpense::allocated()->forProperty($property)->get()
                ->filter(fn (OwnerExpense $e) => $e->resolvedProperty()?->id === $property->id)
                ->each(fn (OwnerExpense $e) => $items->push([
                    'kind' => 'owner_expense', 'date' => $e->expense_date->toDateString(), 'amount' => Money::fils($e->amount),
                    'label' => $e->concept, 'property' => $property->official_name, 'ref' => $e->hostaway_expense_id ? "Hostaway #{$e->hostaway_expense_id}" : 'Entered',
                ]));
        }

        return $items->sortBy('date')->values();
    }

    /** Payouts in the ledger (reversed ones drop out). */
    private function payouts(Landlord $landlord): Collection
    {
        $due = Account::of(Account::LANDLORD, Account::DUE_FROM_GALA)->id;

        return JournalEntry::standing()->posted()->where('book', Account::LANDLORD)->where('landlord_id', $landlord->id)
            ->where('stage', 'S8')->whereNull('reservation_id')->with('lines')->orderBy('entry_date')->get()
            ->map(fn (JournalEntry $e) => [
                'date' => $e->entry_date->toDateString(), 'ref' => $e->ref,
                'amount' => -(int) $e->lines->where('account_id', $due)->sum(fn ($l) => Money::fils($l->debit) - Money::fils($l->credit)),
                'bank_reference' => $e->details['bank_reference'] ?? null,
            ])->filter(fn ($p) => $p['amount'] !== 0)->values();
    }
}
