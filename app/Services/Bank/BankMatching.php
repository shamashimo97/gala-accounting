<?php

namespace App\Services\Bank;

use App\Enums\AttachmentType;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\BankAccount;
use App\Models\BankLine;
use App\Models\BankLineMatch;
use App\Models\BankMatchRule;
use App\Models\Channel;
use App\Models\CompanyExpense;
use App\Models\ExpectedMovement;
use App\Models\JournalEntry;
use App\Models\Landlord;
use App\Models\Payout;
use App\Models\Property;
use App\Models\Reservation;
use App\Models\User;
use App\Models\VatReturn;
use App\Services\Expenses\ExpenseService;
use App\Services\Ledger\JournalPairService as J;
use App\Services\Ledger\LedgerReports;
use App\Services\Ledger\MoneyMovements;
use App\Services\MasterData\AttachmentService;
use App\Services\Settings;
use App\Services\Statements\PayoutService;
use App\Services\Vat\VatFilingService;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Matches bank lines to expected movements and posts the bank-date journal.
 *
 * [RULE] Nothing is posted until a match is confirmed. The engine only suggests: a suggestion at or above
 *        the confidence threshold is pre-selected for bulk confirmation, anything lower waits in Match review.
 * [RULE] A client money account only takes landlord-money movements; an operating account only Gala's own.
 * [RULE] Every difference is a variance with a category, a note and its own journal entry.
 * [RULE] Unmatching reverses what the match posted. Nothing is deleted.
 *
 * Amounts are signed fils from the bank's point of view: money in is positive, money out negative.
 */
class BankMatching
{
    /** Sources that are settled in one go: the bank line (with its variances) has to cover the whole amount. */
    private const WHOLE = ['channel_payout', 'supplier_bill', 'vat_payment'];

    public function __construct(
        private Settings $settings, private ExpectedMovements $expected, private BankCycles $cycles, private J $journals,
        private MoneyMovements $money, private LedgerReports $reports, private PayoutService $payouts, private ExpenseService $expenses,
        private VatFilingService $vat, private AttachmentService $attachments, private BankAi $ai,
    ) {}

    // =============================================================================================
    // Suggesting
    // =============================================================================================

    /** Look for a match for every open line of the account. Returns how many lines got a suggestion. */
    public function suggestForAccount(BankAccount $account): int
    {
        $this->expected->sync();
        $reserved = [];
        $found = 0;

        $lines = BankLine::where('bank_account_id', $account->id)->whereIn('status', ['unmatched', 'suggested'])
            ->whereHas('cycle', fn ($q) => $q->where('status', '!=', 'locked'))->orderBy('booked_on')->orderBy('id')->get();

        foreach ($lines as $line) {
            $suggestion = $this->suggest($line, $reserved);
            $auto = $suggestion !== null && $suggestion['confidence'] >= (int) $this->settings->get('bank_auto_confidence');
            $line->update([
                'suggestion' => $suggestion, 'confidence' => $suggestion['confidence'] ?? null, 'match_method' => $suggestion['method'] ?? null,
                'status' => $auto ? 'suggested' : 'unmatched',
            ]);
            foreach ($suggestion['parts'] ?? [] as $part) {
                $reserved[$part['expected_id']] = true;
            }
            $found += $suggestion ? 1 : 0;
        }

        return $found;
    }

    /**
     * The matching order: exact reference, payout batch, amount and date, learned rules, transfer pair, AI.
     *
     * @param  array<int, bool>  $reserved  expected movements already suggested for another line
     * @return array<string, mixed>|null
     */
    public function suggest(BankLine $line, array $reserved = []): ?array
    {
        $amount = Money::fils($line->amount);
        $text = BankMatchRule::normalise($line->narrative());
        $date = CarbonImmutable::parse($line->bankDate());
        $candidates = $this->candidates($line)->reject(fn (ExpectedMovement $m) => isset($reserved[$m->id]))->values();

        // 1. Exact reference: the line names a payout batch or a booking / invoice / payment reference.
        $byBatch = $candidates->filter(fn ($m) => $this->named($text, $m->batch_reference))->groupBy('batch_reference')->first();
        $byReference = $byBatch ?? $candidates->filter(fn ($m) => $this->named($text, $m->reference));
        if ($byReference->isNotEmpty()) {
            $plan = $this->compose($line, $byReference->values(), 'reference', $byBatch ? 'Names payout batch '.$byReference->first()->batch_reference : 'Names reference '.$byReference->pluck('reference')->implode(', '), true);
            if ($plan) {
                return $plan;
            }
        }

        // 2. Batch: a channel pays many reservations in one transfer. The payout report says which; failing that, find the set that adds up.
        if ($amount > 0) {
            $payouts = $candidates->where('source', 'channel_payout')
                ->filter(fn ($m) => abs($date->diffInDays($m->expected_date, false)) <= max(10, $m->tolerance_days * 2))->values();

            foreach ($payouts->whereNotNull('batch_reference')->groupBy('batch_reference') as $reference => $group) {
                if ($group->sum(fn ($m) => $this->remaining($m)) === $amount) {
                    return $this->compose($line, $group->values(), 'batch', "Payout report batch {$reference}: {$group->count()} reservation(s) add up to the amount", false, 97);
                }
            }

            $channel = Channel::all()->first(fn (Channel $c) => str_contains($text, BankMatchRule::normalise($c->name)) || str_contains($text, BankMatchRule::normalise($c->code)));
            $pool = ($channel ? $payouts->where('channel_id', $channel->id) : $payouts)->sortBy('expected_date')->take(22)->values();
            $subsets = $this->subsets($pool, $amount);
            if ($subsets !== []) {
                return $this->compose($line, collect($subsets[0]), 'batch', count($subsets[0]).' reservation(s) add up to the amount'.(count($subsets) > 1 ? ' (more than one combination does)' : ''), false, count($subsets) > 1 ? 60 : ($channel ? 90 : 82));
            }
        }

        // 2b. A guest paying for their own stay: the guest's name on the transfer and an amount that fits (a card or link surcharge allowed).
        if ($amount > 0 && ($best = app(ReservationAllocator::class)->confident($line)) && ! isset($reserved[$best['movement']->id])) {
            $plan = app(ReservationAllocator::class)->plan($line, [$best['movement']->id]);

            return array_merge($plan, ['confidence' => min(99, $best['score']), 'reason' => implode('; ', $best['reasons'])]);
        }

        // 3. Amount and date: one expected movement of this size, within the date window.
        $near = $candidates->where('source', '!=', 'fee_transfer')->filter(fn ($m) => abs($date->diffInDays($m->expected_date, false)) <= $m->tolerance_days
            && abs($this->remaining($m) - abs($amount)) <= $this->tolerance($this->remaining($m)))
            ->sortBy(fn ($m) => [abs($this->remaining($m) - abs($amount)), abs($date->diffInDays($m->expected_date, false))])->values();
        if ($near->isNotEmpty()) {
            $exact = $near->filter(fn ($m) => $this->remaining($m) === abs($amount));
            $best = $near->first();
            $plan = $this->compose($line, collect([$best]), 'amount_date',
                ($exact->isNotEmpty() ? 'Same amount' : 'Amount within tolerance').', expected '.$best->expected_date->format('d M Y').($near->count() > 1 ? " ({$near->count()} candidates)" : ''),
                false, $exact->count() === 1 && $near->count() === 1 ? 96 : ($exact->isNotEmpty() ? 78 : ($near->count() === 1 ? 88 : 70)));
            if ($plan) {
                return $plan;
            }
        }

        // 4. Learned rules: narratives a person has already explained once.
        foreach (BankMatchRule::where('active', true)->orderByDesc('hits')->get() as $rule) {
            if (($rule->direction === null || $rule->direction === ($amount > 0 ? 'in' : 'out')) && $this->named($text, $rule->pattern, 3)) {
                return [
                    'method' => 'rule', 'confidence' => 96, 'reason' => "Rule: \"{$rule->pattern}\"", 'rule_id' => $rule->id, 'parts' => [], 'variances' => [],
                    'explanations' => [['category' => $rule->category, 'amount' => $amount, 'gl_account' => $rule->gl_account, 'note' => $rule->note ?: "Rule: {$rule->pattern}"]],
                ];
            }
        }

        // 5. A transfer between two of our own accounts shows as the same amount, opposite sign, on the other statement.
        $other = BankLine::where('bank_account_id', '!=', $line->bank_account_id)->where('status', '!=', 'matched')->whereNotNull('bank_account_id')
            ->where('amount', Money::decimal(-$amount))->whereDate('booked_on', '>=', $date->subDays(3)->toDateString())->whereDate('booked_on', '<=', $date->addDays(3)->toDateString())
            ->whereHas('cycle', fn ($q) => $q->where('status', '!=', 'locked'))->orderBy('booked_on')->first();
        if ($other) {
            return ['method' => 'transfer', 'confidence' => 95, 'reason' => "Same amount on {$other->account->name} on ".$other->booked_on->format('d M Y'), 'parts' => [], 'variances' => [], 'explanations' => [], 'transfer_line_id' => $other->id];
        }

        // 6. AI: a suggestion only, never confirmed on its own.
        if ($this->ai->enabled() && $candidates->isNotEmpty()) {
            $shortlist = $candidates->sortBy(fn ($m) => abs($this->remaining($m) - abs($amount)))->take(15)->values();
            $pick = $this->ai->suggestMatch(
                ['date' => $line->bankDate(), 'amount' => Money::decimal($amount), 'reference' => $line->reference, 'description' => $line->description],
                $shortlist->map(fn ($m) => ['key' => $m->key, 'description' => $m->description, 'reference' => $m->reference, 'amount' => Money::decimal($this->signed($m)), 'expected_date' => $m->expected_date->toDateString()])->all(),
            );
            if ($pick && ($match = $shortlist->firstWhere('key', $pick['key']))) {
                return $this->compose($line, collect([$match]), 'ai', 'AI: '.$pick['reason'], true, min(94, $pick['confidence']));
            }
        }

        return null;
    }

    /** Turn a set of expected movements into a plan that adds up to the line: parts, plus variances for any difference. */
    private function compose(BankLine $line, Collection $movements, string $method, string $reason, bool $allowLargeDifference, int $confidence = 99): ?array
    {
        $amount = Money::fils($line->amount);
        $sign = $amount > 0 ? 1 : -1;
        $parts = $variances = [];
        $total = 0;

        foreach ($movements as $m) {
            // The part is what the ledger expects; a payout report that says otherwise becomes a variance on that reservation.
            $ledger = Money::fils($m->expected_net) - Money::fils($m->matched_amount);
            $parts[] = ['expected_id' => $m->id, 'amount' => $sign * $ledger];
            $total += $sign * $ledger;
            if ($m->reported_net !== null && ! $m->estimate && Money::fils($m->reported_net) !== Money::fils($m->expected_net)) {
                $difference = Money::fils($m->reported_net) - Money::fils($m->expected_net);
                $variances[] = ['category' => 'ota_adjustment', 'amount' => $sign * $difference, 'expected_id' => $m->id, 'note' => 'Payout report differs from the amount expected'];
                $total += $sign * $difference;
            }
        }

        $difference = $amount - $total;
        if ($difference !== 0) {
            $estimate = $movements->first(fn ($m) => $m->estimate && $m->source === 'channel_payout');
            $partial = $movements->count() === 1 && ! in_array($movements->first()->source, self::WHOLE, true) && abs($amount) < abs($total);

            if ($estimate) {
                // No ledger receivable yet: the receipt is taken as it is, as an advance.
                $parts = array_map(fn ($p) => $p['expected_id'] === $estimate->id ? ['amount' => $p['amount'] + $difference] + $p : $p, $parts);
            } elseif ($partial) {
                $parts[0]['amount'] = $amount; // part payment: the rest stays expected
                $reason .= ', part payment';
                $confidence = min($confidence, 80);
            } else {
                if (! $allowLargeDifference && abs($difference) > $this->tolerance(abs($total))) {
                    return null;
                }
                $first = $movements->first();
                $variances[] = [
                    'category' => match (true) {
                        $line->account->currency !== 'AED' => 'fx_difference',
                        $first->source === 'channel_payout' => $difference * $sign < 0 ? 'short_payment' : 'over_payment',
                        default => 'bank_charges',
                    },
                    'amount' => $difference, 'expected_id' => $movements->count() === 1 || $first->source === 'channel_payout' ? $first->id : null, 'note' => '',
                ];
                $confidence = min($confidence, abs($difference) <= $this->tolerance(abs($total)) ? 88 : 70);
            }
        }

        return ['method' => $method, 'confidence' => $confidence, 'reason' => $reason, 'parts' => $parts, 'variances' => $variances, 'explanations' => []];
    }

    /** Open expected movements this line could settle: right direction, right kind of account. */
    public function candidates(BankLine $line): Collection
    {
        return ExpectedMovement::open()->where('direction', Money::fils($line->amount) > 0 ? 'in' : 'out')
            ->whereIn('account_type', $line->account->expectedTypes())
            ->orderBy('expected_date')->get();
    }

    /** Subsets of two or more payouts that add up to exactly the amount (at most two are returned). */
    private function subsets(Collection $pool, int $target): array
    {
        $items = $pool->map(fn ($m) => [$m, $this->remaining($m)])->sortByDesc(fn ($i) => $i[1])->values()->all();
        $found = [];
        $walk = function (int $i, int $left, array $picked) use (&$walk, &$found, $items) {
            if (count($found) >= 2) {
                return;
            }
            if ($left === 0 && count($picked) >= 2) {
                $found[] = $picked;

                return;
            }
            for ($j = $i; $j < count($items); $j++) {
                if ($items[$j][1] <= $left) {
                    $walk($j + 1, $left - $items[$j][1], [...$picked, $items[$j][0]]);
                }
            }
        };
        $walk(0, $target, []);

        return $found;
    }

    private function named(string $text, ?string $reference, int $minimum = 5): bool
    {
        $key = BankMatchRule::normalise($reference);

        return strlen($key) >= $minimum && str_contains($text, $key);
    }

    /** What is still expected on the bank, in fils (unsigned). */
    private function remaining(ExpectedMovement $m): int
    {
        return Money::fils($m->bankAmount()) - Money::fils($m->matched_amount);
    }

    private function signed(ExpectedMovement $m): int
    {
        return ($m->direction === 'in' ? 1 : -1) * $this->remaining($m);
    }

    public function tolerance(int $amount): int
    {
        return max(Money::fils($this->settings->get('bank_match_tolerance_amount')), (int) round(abs($amount) * (float) $this->settings->get('bank_match_tolerance_percent') / 100));
    }

    // =============================================================================================
    // Confirming
    // =============================================================================================

    /**
     * Confirm a match. With no plan given, the line's own suggestion is confirmed.
     *
     * @param  array{parts?: list<array{expected_id: int, amount: mixed}>, variances?: list<array<string, mixed>>, explanations?: list<array<string, mixed>>, transfer_line_id?: ?int, transfer_account_id?: ?int}|null  $plan
     *                                                                                                                                                                                                                          amounts are signed: fils (int) or a decimal string
     */
    public function confirm(BankLine $line, ?array $plan, User $by): BankLine
    {
        $suggested = $plan === null;
        $plan ??= $line->suggestion;
        if (! $plan) {
            throw ValidationException::withMessages(['line' => 'There is nothing to confirm for this line yet. Choose what it is first.']);
        }

        DB::transaction(function () use ($line, $plan, $by, $suggested) {
            $line = BankLine::whereKey($line->id)->lockForUpdate()->firstOrFail();
            $account = $line->account;
            $amount = Money::fils($line->amount);

            if ($line->status === 'matched') {
                throw ValidationException::withMessages(['line' => 'This line is already matched. Unmatch it first.']);
            }
            $this->cycles->assertOpen($account, $line->booked_on->toDateString());

            $fils = fn ($value) => is_int($value) ? $value : Money::fils((string) $value);
            $parts = collect($plan['parts'] ?? [])->map(fn ($p) => ['expected_id' => (int) $p['expected_id'], 'amount' => $fils($p['amount'])])->filter(fn ($p) => $p['amount'] !== 0)->values();
            $variances = collect($plan['variances'] ?? [])->map(fn ($v) => ['amount' => $fils($v['amount'])] + $v)->filter(fn ($v) => $v['amount'] !== 0)->values();
            $explanations = collect($plan['explanations'] ?? [])->map(fn ($e) => ['amount' => $fils($e['amount'] ?? $amount)] + $e)->filter(fn ($e) => $e['amount'] !== 0)->values();
            $transfer = filled($plan['transfer_line_id'] ?? null) || filled($plan['transfer_account_id'] ?? null);

            $total = $parts->sum('amount') + $variances->sum('amount') + $explanations->sum('amount') + ($transfer ? $amount : 0);
            if ($total !== $amount) {
                throw ValidationException::withMessages(['line' => 'The match does not add up: the bank line is '.Money::format(Money::decimal($amount)).' and the parts come to '.Money::format(Money::decimal($total)).'. The difference of '.Money::format(Money::decimal($amount - $total)).' needs a variance or another part.']);
            }

            $movements = ExpectedMovement::whereIn('id', $parts->pluck('expected_id')->merge($variances->pluck('expected_id'))->filter())->lockForUpdate()->get()->keyBy('id');

            foreach ($parts as $part) {
                $m = $movements->get($part['expected_id']) ?? throw ValidationException::withMessages(['line' => 'An expected movement in this match no longer exists.']);
                $tied = $variances->where('expected_id', $m->id)->sum('amount');
                $this->settle($line, $m, $part['amount'], $tied, $by);
            }
            foreach ($variances as $variance) {
                $this->variance($line, $variance, $movements->get($variance['expected_id'] ?? null), $by);
            }
            foreach ($explanations as $explanation) {
                $this->explain($line, $explanation, $by);
            }
            if ($transfer) {
                $this->transfer($line, $plan, $by);
            }

            if (isset($plan['rule_id'])) {
                BankMatchRule::whereKey($plan['rule_id'])->increment('hits');
            }

            $line->update([
                'status' => 'matched', 'matched_at' => now(), 'matched_by' => $by->id,
                'match_method' => $suggested ? ($plan['method'] ?? 'manual') : 'manual', 'confidence' => $suggested ? ($plan['confidence'] ?? null) : null,
            ]);
            AuditLog::record('bank_line.matched', $line, [], ['account' => $account->name, 'date' => $line->bankDate(), 'amount' => Money::decimal($amount), 'method' => $line->match_method]);
        });

        $line->refresh();
        $this->cycles->refresh($line->cycle);

        return $line;
    }

    /**
     * Confirm the suggestions of many lines at once. A line that cannot be confirmed is reported, the rest go through.
     *
     * @param  iterable<BankLine>  $lines
     * @return array{confirmed: int, failed: array<int, string>}
     */
    public function confirmMany(iterable $lines, User $by): array
    {
        $confirmed = 0;
        $failed = [];
        foreach ($lines as $line) {
            try {
                $this->confirm($line, null, $by);
                $confirmed++;
            } catch (ValidationException $e) {
                $failed[$line->id] = collect($e->errors())->flatten()->first();
            }
        }

        return compact('confirmed', 'failed');
    }

    /** One expected movement settled (in full or in part) by this line. */
    private function settle(BankLine $line, ExpectedMovement $m, int $amount, int $tiedVariance, User $by): void
    {
        $account = $line->account;
        $gl = $account->glCode();
        $date = $line->bankDate();
        $reference = mb_substr($line->reference ?: ($line->description ?: "BANK-{$line->id}"), 0, 100);

        if (! $m->isOpen()) {
            throw ValidationException::withMessages(['line' => "\"{$m->description}\" is no longer open."]);
        }
        if (($amount > 0) !== ($m->direction === 'in')) {
            throw ValidationException::withMessages(['line' => "\"{$m->description}\" is money ".($m->direction === 'in' ? 'in' : 'out').', the bank line is the other way.']);
        }
        // [RULE] Client money and Gala's own money never cross.
        if (! in_array($m->account_type, $account->expectedTypes(), true)) {
            throw ValidationException::withMessages(['line' => $account->holdsClientMoney()
                ? "{$account->name} is a client money account: it only takes landlord-money movements. \"{$m->description}\" is Gala Guests' own."
                : "{$account->name} is not a client money account. \"{$m->description}\" is landlords' money and belongs on the client money account."]);
        }

        $open = Money::fils($m->expected_net) - Money::fils($m->matched_amount);
        // An OTA pays a reservation in one go. A guest paying Gala directly can pay in instalments (several transfers,
        // several payment-link charges), so a person may settle a direct / agent / other booking in parts.
        $guestPays = $m->source === 'channel_payout' && in_array(Channel::find($m->channel_id)?->kind, [Channel::DIRECT, Channel::AGENT, Channel::OTHER], true);
        $whole = (in_array($m->source, self::WHOLE, true) && ! $guestPays) || $m->journal_entry_id !== null;
        $advance = $m->source === 'channel_payout' && $m->journal_entry_id === null
            && ! JournalEntry::standing()->posted()->where('reservation_id', $m->reservation_id)->where('stage', 'S2')->where('book', Account::GALA)->exists();

        if ($whole && ! $advance && abs($amount) !== $open) {
            throw ValidationException::withMessages(['line' => "\"{$m->description}\" is ".Money::format(Money::decimal($open)).' in the books. Match that amount and record the difference as a variance.']);
        }
        if (abs($amount) > $open && ! $advance) {
            throw ValidationException::withMessages(['line' => "\"{$m->description}\" has only ".Money::format(Money::decimal($open)).' left to match.']);
        }
        $instalment = $guestPays && ! $advance && (abs($amount) < $open || Money::fils($m->matched_amount) > 0);
        if ($advance && $tiedVariance !== 0) {
            throw ValidationException::withMessages(['line' => 'This reservation has not reached its date of supply, so there is nothing to measure a variance against yet. Take the whole receipt as the advance.']);
        }

        $details = [];
        $posted = true;

        if ($m->journal_entry_id !== null) {
            // Already recorded by a person (with its proof): link, do not post again.
            $entry = JournalEntry::findOrFail($m->journal_entry_id);
            $recorded = $this->impact($entry, $account);
            if ($recorded !== $amount) {
                throw ValidationException::withMessages(['line' => "{$entry->ref} moved ".Money::format(Money::decimal($recorded))." through {$account->name} in the ledger, not ".Money::format(Money::decimal($amount)).'. Check that it was recorded on the right bank account.']);
            }
            $posted = false;
        } else {
            $entry = match ($m->source) {
                'channel_payout' => match (true) {
                    $advance => $this->journals->postGala($date, 'S4', "Channel payout received before the date of supply, reservation {$m->reference}", [
                        J::dr($gl, $amount), J::cr('1100', $amount, ['channel_id' => $m->channel_id]),
                    ], ['reservation_id' => $m->reservation_id, 'source_type' => 'bank', 'details' => ['bank_reference' => $reference, 'advance' => true]]),
                    $instalment => $this->instalment($m, $amount, $date, $reference, $gl),
                    default => $this->money->channelPayoutReceived(Reservation::findOrFail($m->reservation_id), $amount, $date, $reference, $gl),
                },
                'owner_payout' => $this->payOut($line, $m, abs($amount), $reference, $details),
                'agent_commission' => $this->journals->postGala($date, 'AGT', "Commission paid: {$m->description}", [
                    J::dr('2450', abs($amount), ['channel_id' => $m->channel_id]), J::cr($gl, abs($amount)),
                ], ['reservation_id' => $m->reservation_id, 'source_type' => 'bank', 'details' => ['bank_reference' => $reference]]),
                'supplier_bill' => JournalEntry::findOrFail($this->expenses->pay(CompanyExpense::findOrFail($details['expense_id'] = $m->details['expense_id']), $date, $reference, $gl)->payment_entry_id),
                'vat_payment' => JournalEntry::findOrFail($this->vat->recordPayment(VatReturn::findOrFail($details['vat_return_id'] = $m->details['vat_return_id']),
                    ['payment_reference' => $reference, 'paid_on' => $date, 'amount' => Money::decimal(abs($amount)), 'bank' => $gl], null, $by)->payment_journal_entry_id),
                'govt_fees' => $this->money->govtFeesRemitted(abs($amount), $date, $reference, $gl),
                'manual' => $this->post($line, ['category' => $m->details['category'] ?? 'other', 'gl_account' => $m->details['gl_account'] ?? null,
                    'landlord_id' => $m->landlord_id, 'channel_id' => $m->channel_id, 'note' => $m->description], $amount),
                default => throw ValidationException::withMessages(['line' => "\"{$m->description}\" is matched as a transfer between accounts, not as a single line."]),
            };
        }

        BankLineMatch::create([
            'bank_line_id' => $line->id, 'expected_movement_id' => $m->id, 'kind' => BankLineMatch::EXPECTED, 'amount' => Money::decimal($amount),
            'journal_entry_id' => $entry->id, 'posted' => $posted, 'details' => $details ?: null, 'created_by' => $by->id,
        ]);

        $matched = Money::fils($m->matched_amount) + abs($amount);
        $m->update([
            'matched_amount' => Money::decimal($matched),
            'status' => $whole || $matched >= Money::fils($m->expected_net) || ($advance && $matched >= Money::fils($m->bankAmount())) ? ExpectedMovement::MATCHED : ExpectedMovement::PARTIAL,
        ]);
    }

    /** One instalment of a stay: the receivable comes down by what arrived, the rest stays expected. */
    private function instalment(ExpectedMovement $m, int $amount, string $date, string $reference, string $gl): JournalEntry
    {
        $reservation = Reservation::findOrFail($m->reservation_id);
        $entry = $this->journals->postGala($date, 'S4', "Part payment received, reservation {$reservation->hostaway_reservation_id}", [
            J::dr($gl, $amount), J::cr('1100', $amount, ['channel_id' => $m->channel_id]),
        ], ['reservation_id' => $reservation->id, 'source_type' => 'bank', 'details' => ['bank_reference' => $reference, 'instalment' => true]]);

        $supply = JournalEntry::standing()->posted()->where('reservation_id', $reservation->id)->where('stage', 'S2')->where('book', Account::GALA)->latest('id')->first();
        if ($landlord = $supply?->lines->firstWhere('landlord_id')?->landlord) {
            $this->journals->memo(Account::LANDLORD, $landlord, $date, 'S4', "Part of the funds for reservation {$reservation->hostaway_reservation_id} received by the agent",
                ['reservation_id' => $reservation->id, 'amount' => $amount]);
        }

        return $entry;
    }

    /** A payout the bank shows before anyone recorded it: recorded now, with the statement itself as the proof of transfer. */
    private function payOut(BankLine $line, ExpectedMovement $m, int $amount, string $reference, array &$details): JournalEntry
    {
        $import = $line->import;
        $proof = new UploadedFile(Storage::disk('local')->path($import->path), $import->original_name, null, null, true);
        $payout = $this->payouts->record(Landlord::findOrFail($m->landlord_id), [
            'amount' => Money::decimal($amount), 'paid_on' => $line->bankDate(), 'bank_reference' => $reference, 'bank' => $line->account->glCode(),
        ], $proof);
        $details['payout_id'] = $payout->id;

        return JournalEntry::where('pair_id', $payout->pair_id)->where('book', Account::GALA)->firstOrFail();
    }

    /**
     * A payout to a landlord that nobody recorded before it left the bank: recorded now as a payout, with the
     * statement as the proof, so it shows on the owner statement and the payout cycle like any other payout.
     */
    private function payoutFromLine(BankLine $line, array $e, int $amount, ?int &$payoutId): JournalEntry
    {
        $landlord = Landlord::find($e['landlord_id'] ?? null);
        if (! $line->account->holdsClientMoney() || $amount >= 0 || ! $landlord) {
            throw ValidationException::withMessages(['line' => 'A payout to a landlord is money out of a client money account, for a named landlord.']);
        }
        $import = $line->import;
        $proof = new UploadedFile(Storage::disk('local')->path($import->path), $import->original_name, null, null, true);
        $payout = $this->payouts->record($landlord, [
            'amount' => Money::decimal(-$amount), 'paid_on' => $line->bankDate(), 'bank' => $line->account->glCode(), 'bank_line_id' => $line->id,
            'bank_reference' => mb_substr($line->reference ?: ($line->description ?: "BANK-{$line->id}"), 0, 100),
        ], $proof);
        $payoutId = $payout->id;

        return JournalEntry::where('pair_id', $payout->pair_id)->where('book', Account::GALA)->firstOrFail();
    }

    /** A difference between what was expected and what the bank shows: its own category, note and journal. */
    private function variance(BankLine $line, array $v, ?ExpectedMovement $m, User $by): void
    {
        $category = $v['category'] ?? '';
        if (! isset(BankLineMatch::VARIANCES[$category])) {
            throw ValidationException::withMessages(['line' => 'Choose a category for the variance.']);
        }
        if (blank($v['note'] ?? null)) {
            throw ValidationException::withMessages(['line' => 'A variance needs a note: say what the '.strtolower(BankLineMatch::VARIANCES[$category]).' of '.Money::format(Money::decimal($v['amount'])).' is.']);
        }

        [$code, $dimension] = match ($category) {
            'bank_charges' => ['6080', []],
            'fx_difference' => ['6810', []],
            'guest_surcharge' => ['2470', []],
            'processing_fee' => ['6080', []],
            default => ['6900', ['channel_id' => $m?->channel_id ?? ($v['channel_id'] ?? null)]],
        };
        if ($code === '6900' && empty($dimension['channel_id'])) {
            throw ValidationException::withMessages(['line' => 'Say which channel this '.strtolower(BankLineMatch::VARIANCES[$category]).' belongs to.']);
        }

        $label = BankLineMatch::VARIANCES[$category];
        $entry = $this->journals->postGala($line->bankDate(), 'BNK', mb_substr("{$label}: {$v['note']}", 0, 255), [
            J::dr($line->account->glCode(), $v['amount']), J::dr($code, -$v['amount'], $dimension),
        ], ['reservation_id' => $m?->reservation_id, 'source_type' => 'bank_line', 'source_id' => $line->id, 'details' => ['category' => $category, 'note' => $v['note']]]);

        $match = BankLineMatch::create([
            'bank_line_id' => $line->id, 'expected_movement_id' => $m?->id, 'kind' => BankLineMatch::VARIANCE, 'category' => $category,
            'amount' => Money::decimal($v['amount']), 'journal_entry_id' => $entry->id, 'posted' => true, 'note' => mb_substr($v['note'], 0, 255), 'created_by' => $by->id,
        ]);
        if (($v['attachment'] ?? null) instanceof UploadedFile) {
            $this->attachments->store($v['attachment'], $match, AttachmentType::Other);
        }
    }

    /** A line nothing was expecting, explained by a person. */
    private function explain(BankLine $line, array $e, User $by): void
    {
        $category = $e['category'] ?? '';
        if (! isset(BankLineMatch::EXPLANATIONS[$category]) || $category === 'transfer') {
            throw ValidationException::withMessages(['line' => 'Choose what this line is.']);
        }
        if (blank($e['note'] ?? null) && ! in_array($category, ['bank_charges', 'owner_payment', 'owner_payout'], true)) {
            throw ValidationException::withMessages(['line' => 'Add a note saying what this line is.']);
        }

        $payoutId = null;
        $entry = $category === 'owner_payout' ? $this->payoutFromLine($line, $e, $e['amount'], $payoutId) : $this->post($line, $e, $e['amount']);
        $match = BankLineMatch::create([
            'bank_line_id' => $line->id, 'kind' => BankLineMatch::EXPLAINED, 'category' => $category, 'amount' => Money::decimal($e['amount']),
            'journal_entry_id' => $entry->id, 'posted' => true, 'note' => mb_substr((string) ($e['note'] ?? ''), 0, 255) ?: null,
            'details' => array_filter(['gl_account' => $e['gl_account'] ?? null, 'landlord_id' => $e['landlord_id'] ?? null, 'property_id' => $e['property_id'] ?? null, 'channel_id' => $e['channel_id'] ?? null, 'payout_id' => $payoutId]) ?: null,
            'created_by' => $by->id,
        ]);
        if (($e['attachment'] ?? null) instanceof UploadedFile) {
            $this->attachments->store($e['attachment'], $match, AttachmentType::Other);
        }
        if (filled($e['save_rule'] ?? null)) {
            $this->saveRule(['pattern' => $e['save_rule'], 'direction' => $e['amount'] > 0 ? 'in' : 'out', 'category' => $category, 'gl_account' => $e['gl_account'] ?? null, 'note' => $e['note'] ?? null], $by);
        }
    }

    /** The journal for an explained line, by category. */
    private function post(BankLine $line, array $e, int $amount): JournalEntry
    {
        $account = $line->account;
        $gl = $account->glCode();
        $date = $line->bankDate();
        $category = $e['category'];
        $note = trim((string) ($e['note'] ?? '')) ?: BankLineMatch::EXPLANATIONS[$category];
        $context = ['source_type' => 'bank_line', 'source_id' => $line->id, 'details' => ['category' => $category, 'bank_reference' => $line->reference]];

        if ($category === 'owner_contribution') {
            $landlord = Landlord::find($e['landlord_id'] ?? null);
            if (! $account->holdsClientMoney() || $amount <= 0 || ! $landlord) {
                throw ValidationException::withMessages(['line' => 'Money paid in by a landlord is money in, on a client money account, for a named landlord.']);
            }

            return $this->journals->postPair($landlord, $date, 'BNK', "Paid in by {$landlord->code}: {$note}", [
                J::dr($gl, $amount), J::cr(Account::CLIENT_MONEY, $amount, ['landlord_id' => $landlord->id]),
            ], [J::dr(Account::DUE_FROM_GALA, $amount), J::cr('3500', $amount)], $context)['gala'];
        }

        if ($category === 'owner_payment') {
            return $this->ownerPayment($line, $e, $amount, $note, $context);
        }

        $code = match ($category) {
            'bank_charges' => '6080',
            'suspense' => '1900',
            'refund' => '1100',
            default => (string) ($e['gl_account'] ?? ''),
        };
        $target = Account::where('book', Account::GALA)->where('code', $code)->first();

        if (! $target || $target->dimension === 'landlord' || BankAccount::where('account_id', $target->id)->exists()) {
            throw ValidationException::withMessages(['line' => 'Choose a ledger account for this line (not a bank account and not Client Money).']);
        }
        // [RULE] Gala's own costs and income do not go through a client money account.
        if ($account->holdsClientMoney() && ! $account->isMixed() && $category === 'other') {
            throw ValidationException::withMessages(['line' => "{$account->name} is a client money account: it only takes landlord-money movements. Record this on the operating account, as a transfer, or park it in suspense until the money is moved back."]);
        }
        if ($target->dimension === 'channel' && empty($e['channel_id'])) {
            throw ValidationException::withMessages(['line' => "{$target->name} needs a channel."]);
        }

        return $this->journals->postGala($date, $category === 'suspense' ? 'SUSP' : 'BNK', mb_substr(BankLineMatch::EXPLANATIONS[$category].": {$note}", 0, 255), [
            J::dr($gl, $amount), J::dr($code, -$amount, $target->dimension === 'channel' ? ['channel_id' => $e['channel_id']] : []),
        ], $context);
    }

    /**
     * [RULE] A cost paid out of client money for an owner (one unit's share of a bulk payment): the owner's
     * client money goes down on Gala's book, and the owner's book shows it as a property cost against what
     * Gala owes them. One part per unit, so a bulk payment for several units lands on each owner by unit.
     */
    private function ownerPayment(BankLine $line, array $e, int $amount, string $note, array $context): JournalEntry
    {
        $account = $line->account;
        $property = Property::find($e['property_id'] ?? null);
        $landlord = $property?->landlord ?? Landlord::find($e['landlord_id'] ?? null);
        if (! $account->holdsClientMoney() || $amount >= 0) {
            throw ValidationException::withMessages(['line' => 'A payment for an owner is money out of a client money account.']);
        }
        if (! $landlord) {
            throw ValidationException::withMessages(['line' => 'Choose the unit (or owner) each part of this payment was for.']);
        }
        $value = -$amount;
        $label = $property ? $property->official_name : $landlord->code;
        $context['details']['property_id'] = $property?->id;

        return $this->journals->postPair($landlord, $line->bankDate(), 'BNK', mb_substr("Paid for {$landlord->code}, {$label}: {$note}", 0, 255), [
            J::dr(Account::CLIENT_MONEY, $value, ['landlord_id' => $landlord->id]), J::cr($account->glCode(), $value),
        ], [J::dr('5800', $value), J::cr(Account::DUE_FROM_GALA, $value)], $context)['gala'];
    }

    /**
     * A bulk amount shared between units by their size (square feet), the way a building splits its general fund.
     * Rounding goes to the largest unit so the parts add up to the fils. The invoice's own figures win when given.
     *
     * @param  list<int>  $propertyIds
     * @return array<int, int> property id → fils
     */
    public static function splitBySize(int $total, array $propertyIds): array
    {
        $sizes = Property::whereIn('id', $propertyIds)->pluck('size_sqft', 'id')->map(fn ($s) => (int) round((float) $s * 100));
        $missing = collect($propertyIds)->reject(fn ($id) => ($sizes[$id] ?? 0) > 0);
        if ($propertyIds === [] || $missing->isNotEmpty()) {
            throw ValidationException::withMessages(['line' => 'To split by size every unit needs its size (sq ft) on the property. Missing: '.Property::whereIn('id', $missing)->pluck('official_name')->implode(', ').'. Or type each unit\'s amount from the invoice.']);
        }
        $sum = $sizes->only($propertyIds)->sum();
        $parts = collect($propertyIds)->mapWithKeys(fn ($id) => [$id => intdiv($total * $sizes[$id], $sum)])->all();
        $largest = collect($propertyIds)->sortByDesc(fn ($id) => $sizes[$id])->first();
        $parts[$largest] += $total - array_sum($parts);

        return $parts;
    }

    /** A transfer between two of our accounts: one journal, linked to the line on each statement. */
    private function transfer(BankLine $line, array $plan, User $by): void
    {
        $amount = Money::fils($line->amount);
        $other = filled($plan['transfer_line_id'] ?? null) ? BankLine::whereKey($plan['transfer_line_id'])->lockForUpdate()->first() : null;
        $otherAccount = $other?->account ?? BankAccount::find($plan['transfer_account_id'] ?? null);

        if (! $otherAccount || $otherAccount->id === $line->bank_account_id) {
            throw ValidationException::withMessages(['line' => 'Choose the other bank account of this transfer.']);
        }
        if ($other && ($other->status === 'matched' || Money::fils($other->amount) !== -$amount)) {
            throw ValidationException::withMessages(['line' => 'The other side of this transfer has to be an unmatched line of the same amount, the other way round.']);
        }
        if ($other) {
            $this->cycles->assertOpen($otherAccount, $other->booked_on->toDateString());
        }

        [$from, $to] = $amount < 0 ? [$line->account, $otherAccount] : [$otherAccount, $line->account];
        $value = abs($amount);

        // [RULE] What is held for landlords stays in the client money account: only Gala's own share may leave it.
        if ($from->holdsClientMoney() && ! $to->holdsClientMoney()) {
            $held = Landlord::all()->sum(fn (Landlord $l) => max(0, $this->reports->clientMoney($l)));
            $balance = $this->reports->balance(Account::GALA, $from->glCode());
            if ($balance - $value < $held) {
                throw ValidationException::withMessages(['line' => "This transfer would leave {$from->name} with ".Money::format(Money::decimal($balance - $value)).' while '.Money::format(Money::decimal($held)).' is held for landlords. Match the receipts first, or check the transfer.']);
            }
        }

        $entry = $this->journals->postGala($line->bankDate(), 'TRF', "Transfer from {$from->name} to {$to->name}", [
            J::dr($to->glCode(), $value), J::cr($from->glCode(), $value),
        ], ['source_type' => 'bank_line', 'source_id' => $line->id, 'amount' => $value, 'details' => ['bank_reference' => $line->reference]]);

        $link = fn (BankLine $l) => BankLineMatch::create([
            'bank_line_id' => $l->id, 'kind' => BankLineMatch::EXPLAINED, 'category' => 'transfer', 'amount' => $l->amount, 'journal_entry_id' => $entry->id,
            'posted' => $l->id === $line->id, 'note' => "Transfer from {$from->name} to {$to->name}", 'details' => ['transfer_line_id' => $l->id === $line->id ? $other?->id : $line->id], 'created_by' => $by->id,
        ]);
        $link($line);

        if ($other) {
            $link($other);
            $other->update(['status' => 'matched', 'matched_at' => now(), 'matched_by' => $by->id, 'match_method' => 'transfer', 'suggestion' => null]);
            $this->cycles->refresh($other->cycle);
        } else {
            // The other statement is not in yet: its line will be linked to this entry when it arrives.
            ExpectedMovement::create([
                'key' => "trf:{$entry->id}", 'source' => 'manual', 'direction' => $amount < 0 ? 'in' : 'out',
                'account_type' => $otherAccount->holdsClientMoney() ? BankAccount::CLIENT_MONEY : BankAccount::OPERATING,
                'reference' => $line->reference, 'description' => "Transfer from {$from->name} to {$to->name}", 'gross' => Money::decimal($value), 'deductions' => '0.00',
                'expected_net' => Money::decimal($value), 'currency' => 'AED', 'expected_date' => $line->bankDate(), 'tolerance_days' => 5,
                'overdue_on' => CarbonImmutable::parse($line->bankDate())->addDays(10)->toDateString(), 'status' => ExpectedMovement::DUE, 'matched_amount' => '0.00', 'journal_entry_id' => $entry->id,
            ]);
        }

        // Gala's fees leaving the client money account settle the month's fee transfer, oldest first.
        if ($from->holdsClientMoney() && ! $to->holdsClientMoney()) {
            $left = $value;
            foreach (ExpectedMovement::open()->where('source', 'fee_transfer')->orderBy('expected_date')->lockForUpdate()->get() as $fee) {
                if ($left <= 0) {
                    break;
                }
                $take = min($left, Money::fils($fee->expected_net) - Money::fils($fee->matched_amount));
                $left -= $take;
                $matched = Money::fils($fee->matched_amount) + $take;
                $fee->update(['matched_amount' => Money::decimal($matched), 'status' => $matched >= Money::fils($fee->expected_net) - $this->tolerance(Money::fils($fee->expected_net)) ? ExpectedMovement::MATCHED : ExpectedMovement::PARTIAL,
                    'details' => ($fee->details ?? []) + ['transfers' => [...($fee->details['transfers'] ?? []), ['entry' => $entry->id, 'amount' => $take]]]]);
            }
        }
    }

    /** What a journal entry moved through the account's ledger account, signed like a bank line. */
    private function impact(JournalEntry $entry, BankAccount $account): int
    {
        return (int) $entry->lines->where('account_id', $account->account_id)->sum(fn ($l) => Money::fils($l->debit) - Money::fils($l->credit));
    }

    // =============================================================================================
    // Unmatching, rules, expectations from a line
    // =============================================================================================

    /** Undo a match: every journal it posted is reversed, the match is kept as history, the line is open again. */
    public function unmatch(BankLine $line, ?string $reason, User $by): BankLine
    {
        if (blank($reason)) {
            throw ValidationException::withMessages(['reason' => 'Say why this match is being undone.']);
        }

        $touched = DB::transaction(function () use ($line, $reason, $by) {
            $line = BankLine::whereKey($line->id)->lockForUpdate()->firstOrFail();
            if ($line->status !== 'matched') {
                throw ValidationException::withMessages(['reason' => 'This line is not matched.']);
            }

            $matches = $line->matches()->get();
            // A transfer is one journal on two statements: both lines open again.
            $partners = BankLineMatch::whereNull('reversed_at')->where('category', 'transfer')->whereIn('journal_entry_id', $matches->where('category', 'transfer')->pluck('journal_entry_id'))
                ->where('bank_line_id', '!=', $line->id)->get();
            $lines = collect([$line])->merge(BankLine::whereIn('id', $partners->pluck('bank_line_id'))->lockForUpdate()->get());
            $lines->each(fn (BankLine $l) => $this->cycles->assertOpen($l->account, $l->booked_on->toDateString()));

            $reversed = [];
            foreach ($matches->merge($partners) as $match) {
                if ($match->posted && $match->journal_entry_id && ! isset($reversed[$match->journal_entry_id])) {
                    $this->reverse($match, $reason);
                    $reversed[$match->journal_entry_id] = true;
                }
                if ($match->category === 'transfer') {
                    ExpectedMovement::where('key', "trf:{$match->journal_entry_id}")->whereDoesntHave('matches')->delete();
                }
                $match->update(['reversed_at' => now(), 'reversed_by' => $by->id, 'reverse_reason' => mb_substr($reason, 0, 255)]);

                if ($match->kind === BankLineMatch::EXPECTED && ($m = $match->expected)) {
                    $m->update(['matched_amount' => Money::decimal(max(0, Money::fils($m->matched_amount) - abs(Money::fils($match->amount)))), 'status' => ExpectedMovement::DUE]);
                }
            }

            $lines->each(function (BankLine $l) use ($reason) {
                $l->update(['status' => 'unmatched', 'suggestion' => null, 'confidence' => null, 'match_method' => null, 'matched_at' => null, 'matched_by' => null]);
                AuditLog::record('bank_line.unmatched', $l, [], ['account' => $l->account->name, 'date' => $l->bankDate(), 'amount' => $l->amount, 'reason' => $reason]);
            });

            return $lines;
        });

        $this->expected->sync();
        $touched->each(fn (BankLine $l) => $this->cycles->refresh($l->fresh()->cycle));

        return $line->fresh();
    }

    private function reverse(BankLineMatch $match, string $reason): void
    {
        $entry = JournalEntry::findOrFail($match->journal_entry_id);
        $text = mb_substr("Bank match undone: {$reason}", 0, 255);
        $details = $match->details ?? [];

        if (isset($details['payout_id'])) {
            $this->payouts->reverse(Payout::findOrFail($details['payout_id']), "Bank match undone: {$reason}");

            return;
        }

        $this->journals->reverse($entry, $entry->entry_date->toDateString(), $entry->stage, $text, ['details' => ['reason' => $reason]]);

        if (isset($details['expense_id'])) {
            CompanyExpense::whereKey($details['expense_id'])->update(['paid_on' => null, 'payment_reference' => null, 'payment_entry_id' => null]);
        }
        if (isset($details['vat_return_id'])) {
            $return = VatReturn::findOrFail($details['vat_return_id']);
            $return->update(['status' => VatReturn::FILED, 'paid_by' => null, 'paid_at' => null, 'paid_on' => null, 'paid_amount' => null, 'payment_reference' => null, 'payment_journal_entry_id' => null]);
            AuditLog::record('vat_return.payment_undone', $return, meta: ['period' => $return->period, 'reason' => $reason]);
        }
    }

    public function saveRule(array $input, User $by): BankMatchRule
    {
        $pattern = trim((string) ($input['pattern'] ?? ''));
        if (strlen(BankMatchRule::normalise($pattern)) < 3) {
            throw ValidationException::withMessages(['pattern' => 'A rule needs at least three letters or digits of the narrative to look for.']);
        }
        if (! isset(BankLineMatch::EXPLANATIONS[$input['category'] ?? '']) || in_array($input['category'], ['transfer', 'owner_contribution', 'owner_payment', 'owner_payout'], true)) {
            throw ValidationException::withMessages(['category' => 'A rule can explain bank charges, a ledger account of your choice, a refund or suspense.']);
        }

        $rule = BankMatchRule::updateOrCreate(['pattern' => mb_substr($pattern, 0, 100), 'direction' => $input['direction'] ?? null], [
            'category' => $input['category'], 'gl_account' => $input['gl_account'] ?? null, 'note' => mb_substr((string) ($input['note'] ?? ''), 0, 255) ?: null,
            'active' => true, 'created_by' => $by->id,
        ]);
        AuditLog::record('bank_rule.saved', $rule, [], ['pattern' => $rule->pattern, 'category' => $rule->category]);

        return $rule;
    }

    /** An unexpected line that should have been expected: add it to the register, ready to be matched to the line. */
    public function toggleRule(BankMatchRule $rule): BankMatchRule
    {
        $rule->update(['active' => ! $rule->active]);
        AuditLog::record('bank_rule.'.($rule->active ? 'enabled' : 'disabled'), $rule, [], ['pattern' => $rule->pattern]);

        return $rule;
    }

    public function createExpectedFromLine(BankLine $line, array $input, User $by): ExpectedMovement
    {
        $amount = Money::fils($line->amount);

        return $this->expected->createManual([
            'direction' => $amount > 0 ? 'in' : 'out',
            'account_type' => $line->account->holdsClientMoney() ? BankAccount::CLIENT_MONEY : BankAccount::OPERATING,
            'description' => $input['description'] ?? ($line->description ?: 'Bank line '.$line->bankDate()),
            'reference' => $line->reference, 'amount' => Money::decimal(abs($amount)), 'expected_date' => $line->bankDate(),
            'category' => $input['category'] ?? 'other', 'gl_account' => $input['gl_account'] ?? null,
            'landlord_id' => $input['landlord_id'] ?? null, 'channel_id' => $input['channel_id'] ?? null,
        ], $by);
    }
}
