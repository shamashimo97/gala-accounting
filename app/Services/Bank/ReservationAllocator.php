<?php

namespace App\Services\Bank;

use App\Models\BankAccount;
use App\Models\BankLine;
use App\Models\BankMatchRule;
use App\Models\Channel;
use App\Models\ExpectedMovement;
use App\Models\User;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * "Allocate to reservation": almost every credit on Gala's accounts is guest money for a reservation, so a
 * bank line nobody matched is ranked against the reservations still waiting for money, by the guest's name
 * in the narrative, the amount and the date. One press allocates it; any difference gets its own variance.
 *
 * [RULE] A payment link (Nomod, Tabby) or card terminal keeps its fee: a credit up to FEE_PERCENT below what
 *        the reservation expects is allocated in full with the gap booked as a payment processing fee.
 * [RULE] Hostaway is the source of truth for what the reservation should bring in.
 */
class ReservationAllocator
{
    /** Nomod / Tabby / card fees seen so far are up to about 9%; a little headroom. */
    public const FEE_PERCENT = 12;

    /** A credit at most this much above the reservation is a surcharge the guest paid (Nomod/Tabby ~8–14%, some transfers ~5%), not a different booking. */
    public const OVER_PERCENT = 15;

    /** Score at or above which a ranked reservation is safe to allocate without a person (name and amount both agree). */
    public const AUTO_SCORE = 85;

    private const STOP_WORDS = ['THE', 'AND', 'MR', 'MRS', 'MS', 'MISS', 'DR', 'FROM', 'TRANSFER', 'PAYMENT', 'INWARD', 'REMITTANCE', 'IPP', 'IPI', 'AED', 'FUNDS', 'GUEST', 'BOOKING'];

    public function __construct(private BankMatching $matching) {}

    /**
     * Reservations this money-in line could be for, best first.
     *
     * @return Collection<int, array{movement: ExpectedMovement, score: int, reasons: list<string>, difference: int, remaining: int}>
     */
    public function rank(BankLine $line, string $search = '', int $limit = 8): Collection
    {
        $amount = Money::fils($line->amount);
        if ($amount <= 0) {
            return collect();
        }
        $text = BankMatchRule::normalise($line->narrative());
        $date = CarbonImmutable::parse($line->bankDate());
        $needle = BankMatchRule::normalise($search);

        return $this->matching->candidates($line)->where('source', 'channel_payout')->load(['reservation.channel', 'channel'])
            ->when($needle !== '', fn ($set) => $set->filter(fn (ExpectedMovement $m) => str_contains($this->haystack($m), $needle)))
            ->map(fn (ExpectedMovement $m) => $this->score($m, $amount, $text, $date, $needle !== ''))
            ->filter()
            ->sortBy(fn (array $r) => [-$r['score'], abs($r['difference']), $r['movement']->expected_date->toDateString()])
            ->take($limit)->values();
    }

    /** The best reservation for the line when it is clear enough to allocate without a person, else null. */
    public function confident(BankLine $line): ?array
    {
        $ranked = $this->rank($line, '', 2);
        $best = $ranked->first();
        if (! $best || $best['score'] < self::AUTO_SCORE || ! $best['named']) {
            return null;
        }
        // A runner-up just as good means two guests fit: a person decides.
        if (($ranked[1]['score'] ?? 0) >= $best['score'] - 10) {
            return null;
        }

        return $best;
    }

    /**
     * The match plan for allocating the line to these expected movements (reservations), with the
     * difference as a variance against the first one.
     *
     * @param  list<int>  $expectedIds
     */
    public function plan(BankLine $line, array $expectedIds, ?string $note = null): array
    {
        $amount = Money::fils($line->amount);
        if ($amount <= 0) {
            throw ValidationException::withMessages(['line' => 'Only money coming in can be allocated to a reservation.']);
        }
        $movements = ExpectedMovement::whereIn('id', $expectedIds)->with(['reservation', 'channel'])->get()->sortBy(fn ($m) => array_search($m->id, $expectedIds, true))->values();
        if ($movements->isEmpty() || $movements->count() !== count(array_unique($expectedIds))) {
            throw ValidationException::withMessages(['line' => 'Choose the reservation(s) this money is for.']);
        }
        foreach ($movements as $m) {
            if (! $m->isOpen() || $m->direction !== 'in') {
                throw ValidationException::withMessages(['line' => "\"{$m->description}\" is not waiting for money any more."]);
            }
        }

        // A reservation before its date of supply has no receivable yet: the whole receipt is its advance.
        $advance = $movements->count() === 1 && $movements->first()->estimate && $movements->first()->journal_entry_id === null;
        if ($advance) {
            // A surcharge on top of the Hostaway total is held apart; anything else is taken as it is, as the advance.
            $m = $movements->first();
            $expected = Money::fils($m->bankAmount()) - Money::fils($m->matched_amount);
            $over = $amount - $expected;
            $surcharge = $over > $this->matching->tolerance($expected) && $over * 100 <= $expected * self::OVER_PERCENT;

            return ['method' => 'reservation', 'reason' => 'Allocated to reservation '.$m->reference.' (advance, before the date of supply)',
                'parts' => [['expected_id' => $m->id, 'amount' => $surcharge ? $expected : $amount]],
                'variances' => $surcharge ? [['category' => 'guest_surcharge', 'amount' => $over, 'expected_id' => null,
                    'note' => $note ?: 'Guest paid '.round($over * 100 / max(1, $expected), 1).'% above the Hostaway total (surcharge, held until its treatment is decided)']] : [],
                'explanations' => []];
        }

        // One reservation, and the guest sent clearly less than what is left: an instalment, the rest stays expected.
        if ($movements->count() === 1 && in_array($movements->first()->channel?->kind, [Channel::DIRECT, Channel::AGENT, Channel::OTHER], true)) {
            $m = $movements->first();
            $open = Money::fils($m->expected_net) - Money::fils($m->matched_amount);
            $fee = $line->account->type === BankAccount::CARD && ($open - $amount) * 100 <= $open * self::FEE_PERCENT;
            if ($amount < $open - $this->matching->tolerance($open) && ! $fee) {
                return ['method' => 'reservation', 'reason' => 'Part payment for reservation '.$m->reference.', '.Money::format(Money::decimal($open - $amount)).' still expected',
                    'parts' => [['expected_id' => $m->id, 'amount' => $amount]], 'variances' => [], 'explanations' => []];
            }
        }

        $parts = $movements->map(fn (ExpectedMovement $m) => ['expected_id' => $m->id, 'amount' => Money::fils($m->expected_net) - Money::fils($m->matched_amount)])->all();
        $variances = [];
        $total = array_sum(array_column($parts, 'amount'));

        // A payout report that gave the channel's own figure: that part of the gap is the channel's.
        foreach ($movements as $m) {
            if ($m->reported_net !== null && ! $m->estimate && Money::fils($m->reported_net) !== Money::fils($m->expected_net)) {
                $gap = Money::fils($m->reported_net) - Money::fils($m->expected_net);
                $variances[] = ['category' => 'ota_adjustment', 'amount' => $gap, 'expected_id' => $m->id, 'note' => 'Payout report differs from the amount expected'];
                $total += $gap;
            }
        }

        $difference = $amount - $total;
        // A surcharge on several stays paid together is held apart (not tied to one stay, as some may be advances).
        $whole = $movements->sum(fn ($m) => Money::fils($m->expected_net));
        if ($movements->count() > 1 && $difference > $this->matching->tolerance($total) && $difference * 100 <= $whole * self::OVER_PERCENT) {
            $variances[] = ['category' => 'guest_surcharge', 'amount' => $difference, 'expected_id' => null,
                'note' => $note ?: 'Guest paid '.Money::format(Money::decimal($difference)).' above the Hostaway total of '.$movements->count().' stays (surcharge, held until its treatment is decided)'];
            $difference = 0;
        }
        // With several reservations, one not yet in the ledger takes the difference as its advance.
        $estimate = $movements->first(fn (ExpectedMovement $m) => $m->estimate && $m->journal_entry_id === null);
        if ($difference !== 0 && $estimate) {
            $parts = array_map(fn ($p) => $p['expected_id'] === $estimate->id ? ['amount' => $p['amount'] + $difference] + $p : $p, $parts);
            $difference = 0;
        }
        if ($difference !== 0) {
            $first = $movements->first();
            $tolerance = $this->matching->tolerance($total);
            $category = match (true) {
                $difference < 0 && abs($difference) <= $tolerance => 'bank_charges',
                $difference < 0 && $line->account->type === BankAccount::CARD && abs($difference) * 100 <= $total * self::FEE_PERCENT => 'processing_fee',
                $difference < 0 => 'short_payment',
                $difference * 100 <= $movements->sum(fn ($m) => Money::fils($m->expected_net)) * self::OVER_PERCENT => 'guest_surcharge', // of the whole stay, not what was left
                default => 'over_payment',
            };
            $variances[] = ['category' => $category, 'amount' => $difference, 'expected_id' => $first->id, 'note' => $note ?: match ($category) {
                'processing_fee' => 'Payment link / card fee kept by the processor ('.round(abs($difference) * 100 / max(1, $total), 1).'%)',
                'bank_charges' => 'Bank charge on the incoming transfer',
                'short_payment' => 'Guest paid less than the Hostaway total',
                'guest_surcharge' => 'Guest paid '.Money::format(Money::decimal($difference)).' above the Hostaway total (surcharge, held until its treatment is decided)',
                default => 'Guest paid more than the Hostaway total',
            }];
        }

        return ['method' => 'reservation', 'reason' => 'Allocated to reservation '.$movements->pluck('reference')->implode(', '), 'parts' => $parts, 'variances' => $variances, 'explanations' => []];
    }

    /** Allocate and post. */
    public function allocate(BankLine $line, array $expectedIds, User $by, ?string $note = null): BankLine
    {
        return $this->matching->confirm($line, $this->plan($line, array_map('intval', $expectedIds), $note), $by);
    }

    /**
     * Allocate every open money-in line whose reservation is clear (guest named and amount agrees).
     *
     * @return array{allocated: list<array{line: int, reservation: ?string, score: int}>, skipped: int, failed: array<int, string>}
     */
    public function allocateConfident(iterable $lines, User $by, bool $dryRun = false): array
    {
        $allocated = $failed = [];
        $skipped = 0;
        foreach ($lines as $line) {
            $best = Money::fils($line->amount) > 0 ? $this->confident($line) : null;
            if (! $best) {
                $skipped++;

                continue;
            }
            try {
                if (! $dryRun) {
                    $this->allocate($line, [$best['movement']->id], $by);
                }
                $allocated[] = ['line' => $line->id, 'reservation' => $best['movement']->reference, 'score' => $best['score']];
            } catch (ValidationException $e) {
                $failed[$line->id] = collect($e->errors())->flatten()->first();
            }
        }

        return compact('allocated', 'skipped', 'failed');
    }

    /** @return array{movement: ExpectedMovement, score: int, reasons: list<string>, difference: int, remaining: int, named: bool}|null */
    private function score(ExpectedMovement $m, int $amount, string $text, CarbonImmutable $date, bool $searched): ?array
    {
        $remaining = Money::fils($m->bankAmount()) - Money::fils($m->matched_amount);
        if ($remaining <= 0) {
            return null;
        }
        $score = 0;
        $reasons = [];
        $named = false;

        // Reference: the narrative carries the booking code or Hostaway id.
        foreach (array_filter([$m->reference, (string) $m->reservation?->hostaway_reservation_id, $m->reservation?->channel_confirmation_code]) as $ref) {
            $key = BankMatchRule::normalise($ref);
            if (strlen($key) >= 5 && str_contains($text, $key)) {
                $score += 60;
                $reasons[] = "Names booking {$ref}";
                $named = true;
                break;
            }
        }

        // Guest name: every part of it, or the surname / a distinctive part.
        $tokens = $this->nameTokens((string) $m->reservation?->guest_name);
        $hits = array_values(array_filter($tokens, fn ($t) => str_contains($text, $t)));
        if ($tokens !== [] && count($hits) === count($tokens) && count($tokens) >= 2) {
            $score += 45;
            $reasons[] = 'Guest name '.$m->reservation->guest_name.' on the transfer';
            $named = true;
        } elseif ($hits !== []) {
            $score += max(array_map('strlen', $hits)) >= 5 ? 30 : 18;
            $reasons[] = 'Guest name partly on the transfer ('.implode(', ', array_map(fn ($h) => ucfirst(strtolower($h)), $hits)).')';
            $named = true;
        }

        // Amount, allowing for a payment link / card fee kept by the processor.
        $difference = $amount - $remaining;
        $tolerance = $this->matching->tolerance($remaining);
        if ($difference === 0) {
            $score += 40;
            $reasons[] = 'Same amount';
        } elseif (abs($difference) <= $tolerance) {
            $score += 35;
            $reasons[] = 'Amount within '.Money::format(Money::decimal(abs($difference)));
        } elseif ($difference < 0 && -$difference * 100 <= $remaining * self::FEE_PERCENT) {
            $score += 25;
            $reasons[] = Money::format(Money::decimal(-$difference)).' less ('.round(-$difference * 100 / $remaining, 1).'%): looks like a payment link or card fee';
        } elseif ($difference > 0 && $difference * 100 <= Money::fils($m->expected_net) * self::OVER_PERCENT) {
            $score += 22;
            $reasons[] = Money::format(Money::decimal($difference)).' more ('.round($difference * 100 / $remaining, 1).'%): card or link surcharge';
        } elseif ($difference < 0) {
            $reasons[] = 'Part of '.Money::format(Money::decimal($remaining));
        } elseif (! $named && ! $searched) {
            return null; // bigger than the booking and nothing names it: not a candidate
        } else {
            $reasons[] = 'More than the reservation ('.Money::format(Money::decimal($remaining)).')';
        }

        // Date: around when the money was due (check-in for direct guests, the channel's payout day otherwise).
        $anchors = array_filter([$m->expected_date, $m->reservation?->check_in]);
        $days = min(array_map(fn ($d) => abs($date->diffInDays(CarbonImmutable::parse($d->format('Y-m-d')), false)), $anchors));
        $score += match (true) { $days <= 3 => 15, $days <= 10 => 10, $days <= 30 => 4, default => 0 };
        $reasons[] = $days === 0.0 || $days === 0 ? 'Same day' : (int) $days.' '.str('day')->plural((int) $days).' from when it was due';

        if (! $named && ! $searched && $score < 40) {
            return null;
        }

        return ['movement' => $m, 'score' => min(100, (int) $score), 'reasons' => $reasons, 'difference' => $difference, 'remaining' => $remaining, 'named' => $named];
    }

    /** @return list<string> */
    private function nameTokens(string $name): array
    {
        $words = preg_split('/[^A-Za-z0-9]+/', strtoupper($name)) ?: [];

        return array_values(array_unique(array_filter($words, fn ($w) => strlen($w) >= 3 && ! in_array($w, self::STOP_WORDS, true) && ! ctype_digit($w))));
    }

    private function haystack(ExpectedMovement $m): string
    {
        $r = $m->reservation;

        return BankMatchRule::normalise(implode(' ', array_filter([$m->reference, $m->description, $m->batch_reference, $r?->guest_name, (string) $r?->hostaway_reservation_id,
            $r?->channel_confirmation_code, $r?->listing_name ?? null, Money::decimal(Money::fils($m->bankAmount()))])));
    }
}
