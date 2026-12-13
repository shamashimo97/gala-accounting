<?php

namespace App\Services\Reconciliation;

use App\Models\Account;
use App\Models\BankLine;
use App\Models\ChannelPayoutLine;
use App\Models\CompanyExpense;
use App\Models\JournalEntry;
use App\Models\Payout;
use App\Support\Money;
use Illuminate\Support\Facades\DB;

/**
 * Pairs each bank movement with what the system knows about: a channel payout (one line or a whole
 * batch), a payout to a landlord, government fees paid over, or a supplier payment. Amounts must be
 * equal to the fil; dates may differ by a few days. Nothing is posted here: this only links.
 */
class BankMatcher
{
    public const CHANNEL_DAYS = 7;

    public const PAYMENT_DAYS = 5;

    /** Try every bank line that has no match yet. Returns how many were matched. */
    public function matchAll(): int
    {
        $matched = 0;

        foreach (BankLine::legacy()->whereNull('match_type')->orderBy('booked_on')->orderBy('id')->get() as $line) {
            $match = Money::fils($line->amount) > 0 ? $this->moneyIn($line) : $this->moneyOut($line);

            if ($match) {
                $line->update(['match_type' => $match[0], 'match_id' => $match[1], 'match_ref' => $match[2]]);
                $matched++;
            }
        }

        return $matched;
    }

    /** @return array{0: string, 1: ?int, 2: ?string}|null */
    private function moneyIn(BankLine $line): ?array
    {
        $text = $this->text($line);
        $window = $this->window($line, self::CHANNEL_DAYS);
        $usedBatches = BankLine::legacy()->where('match_type', 'channel_batch')->pluck('match_ref')->all();

        // A whole payout batch: the channel paid several bookings in one transfer.
        // Summed in fils here, not in SQL: databases disagree on how a decimal sum compares to a bound number.
        $batches = ChannelPayoutLine::whereNotNull('payout_reference')->whereNotIn('payout_reference', $usedBatches)->get()
            ->groupBy('payout_reference')
            ->map(fn ($lines, $reference) => (object) [
                'payout_reference' => (string) $reference,
                'total' => $lines->sum(fn (ChannelPayoutLine $l) => Money::fils($l->amount)),
                'paid' => $lines->max(fn (ChannelPayoutLine $l) => $l->payout_date->toDateString()),
            ])
            ->filter(fn ($b) => $b->total === Money::fils($line->amount))->values();

        $batch = $batches->first(fn ($b) => $this->key($b->payout_reference) !== '' && str_contains($text, $this->key($b->payout_reference)))
            ?? $batches->first(fn ($b) => $b->paid >= $window[0] && $b->paid <= $window[1]);

        if ($batch) {
            return ['channel_batch', null, $batch->payout_reference];
        }

        // One booking paid on its own.
        $single = ChannelPayoutLine::whereNull('payout_reference')->where('amount', $line->amount)->whereBetween('payout_date', $window)
            ->whereNotIn('id', $this->used('channel_payout'))->orderBy('payout_date')->first();

        if ($single) {
            return ['channel_payout', $single->id, $single->reference];
        }

        // No statement line, but the receipt was recorded in the ledger by hand.
        $entry = $this->bankEntries('S4', 'debit', $line->amount, $window, 'ledger_receipt')
            ->whereNotIn('id', ChannelPayoutLine::whereNotNull('journal_entry_id')->pluck('journal_entry_id'))->first();

        return $entry ? ['ledger_receipt', $entry->id, $entry->ref] : null;
    }

    /** @return array{0: string, 1: ?int, 2: ?string}|null */
    private function moneyOut(BankLine $line): ?array
    {
        $text = $this->text($line);
        $amount = Money::decimal(abs(Money::fils($line->amount)));
        $window = $this->window($line, self::PAYMENT_DAYS);

        $payouts = Payout::where('status', 'recorded')->where('amount', $amount)->whereBetween('paid_on', $window)
            ->whereNotIn('id', $this->used('landlord_payout'))->orderBy('paid_on')->get();
        $payout = $payouts->first(fn (Payout $p) => $this->key($p->bank_reference) !== '' && str_contains($text, $this->key($p->bank_reference))) ?? $payouts->first();

        if ($payout) {
            return ['landlord_payout', $payout->id, $payout->ref];
        }

        $fees = $this->bankEntries('S6', 'credit', $amount, $window, 'govt_fees')->first();

        if ($fees) {
            return ['govt_fees', $fees->id, $fees->ref];
        }

        $expense = CompanyExpense::where('status', CompanyExpense::POSTED)->whereNotNull('paid_on')->where('gross', $amount)
            ->whereBetween('paid_on', $window)->whereNotIn('id', $this->used('supplier_payment'))->orderBy('paid_on')->first();

        return $expense ? ['supplier_payment', $expense->id, $expense->ref] : null;
    }

    /** Standing ledger entries of a stage that moved exactly this amount through the bank account. */
    private function bankEntries(string $stage, string $side, string $amount, array $window, string $type)
    {
        $bank = Account::of(Account::GALA, '1000')->id;

        return JournalEntry::standing()->posted()->where('book', Account::GALA)->where('stage', $stage)->whereBetween('entry_date', $window)
            ->whereNotIn('id', $this->used($type))->whereHas('lines', fn ($q) => $q->where('account_id', $bank)->where($side, $amount))->orderBy('entry_date');
    }

    /** @return list<int> */
    private function used(string $type): array
    {
        return DB::table('bank_lines')->where('match_type', $type)->whereNotNull('match_id')->pluck('match_id')->all();
    }

    /** @return array{0: string, 1: string} */
    private function window(BankLine $line, int $days): array
    {
        return [$line->booked_on->copy()->subDays($days)->toDateString(), $line->booked_on->copy()->addDays($days)->toDateString()];
    }

    private function text(BankLine $line): string
    {
        return $this->key($line->reference.' '.$line->description);
    }

    private function key(?string $value): string
    {
        return strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string) $value));
    }
}
