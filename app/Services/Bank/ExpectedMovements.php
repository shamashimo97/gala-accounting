<?php

namespace App\Services\Bank;

use App\Models\Channel;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\BankAccount;
use App\Models\BankLineMatch;
use App\Models\ChannelPayoutLine;
use App\Models\CompanyExpense;
use App\Models\ExpectedMovement;
use App\Models\JournalEntry;
use App\Models\Landlord;
use App\Models\Payout;
use App\Models\Reservation;
use App\Models\Statement;
use App\Models\User;
use App\Models\VatReturn;
use App\Services\Ledger\JournalPairService as J;
use App\Services\Ledger\LedgerReports;
use App\Services\Settings;
use App\Support\Dubai;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The register of every bank movement the business expects, built from what the system already knows.
 *
 * Each row has a stable key, so syncing is repeatable: open rows are refreshed, matched and written-off
 * rows are left exactly as they were. A row with a journal entry is something a person already
 * recorded (a payout with its proof, a paid bill): a bank line is then linked to it, not posted again.
 */
class ExpectedMovements
{
    public function __construct(private LedgerReports $reports, private Settings $settings, private J $journals) {}

    public function sync(): void
    {
        $rows = collect()
            ->merge($this->channelPayouts())
            ->merge($this->agentCommissions())
            ->merge($this->ownerPayouts())
            ->merge($this->feeTransfers())
            ->merge($this->supplierBills())
            ->merge($this->govtFees())
            ->merge($this->vatPayments())
            ->keyBy('key');

        // The books start on the first bank statement (1 Oct 2026): money due before it is outside their scope
        // and in the opening balance, so expecting it would only ever show it as missing.
        $coverageStart = BankAccount::where('active', true)->whereNotNull('opening_date')->min('opening_date');
        if ($coverageStart) {
            $cutoff = CarbonImmutable::parse($coverageStart)->toDateString();
            $rows = $rows->reject(fn (array $row) => isset($row['expected_date'])
                && CarbonImmutable::parse($row['expected_date'])->toDateString() < $cutoff);
        }

        $existing = ExpectedMovement::where('source', '!=', 'manual')->get()->keyBy('key');
        $today = Dubai::today()->toDateString();

        foreach ($rows as $key => $row) {
            $current = $existing->get($key);
            if ($current && ! $current->isOpen()) {
                continue; // matched or written off: history is not rewritten
            }
            if ($current && $current->status === ExpectedMovement::PARTIAL) {
                $row = array_intersect_key($row, array_flip(['journal_entry_id', 'reported_net', 'batch_reference', 'overdue_on']));
            }
            $row['tolerance_days'] ??= (int) $this->settings->get('bank_match_days');
            $row['overdue_on'] ??= CarbonImmutable::parse($row['expected_date'] ?? $current->expected_date->toDateString())->addDays((int) $this->settings->get('missing_money_days'))->toDateString();

            $current ? $current->update($row) : ExpectedMovement::create($row + ['status' => ExpectedMovement::EXPECTED, 'matched_amount' => '0.00', 'currency' => 'AED']);
        }

        // What is no longer expected (a cancelled booking, a reversed bill) leaves the register if nothing was ever matched to it.
        // One with only undone matches keeps that history, so it is written off instead of deleted.
        $existing->reject(fn ($m, $key) => $rows->has($key))->filter(fn (ExpectedMovement $m) => $m->isOpen() && $m->status !== ExpectedMovement::PARTIAL)
            ->each(function (ExpectedMovement $m) {
                if ($m->matches()->exists()) {
                    return;
                }
                BankLineMatch::where('expected_movement_id', $m->id)->exists() ? $m->update(['status' => ExpectedMovement::WRITTEN_OFF]) : $m->delete();
            });

        foreach (ExpectedMovement::whereIn('status', [ExpectedMovement::EXPECTED, ExpectedMovement::DUE, ExpectedMovement::OVERDUE])->get() as $m) {
            $status = match (true) {
                $m->overdue_on && $today > $m->overdue_on->toDateString() => ExpectedMovement::OVERDUE,
                $today >= $m->expected_date->toDateString() => ExpectedMovement::DUE,
                default => ExpectedMovement::EXPECTED,
            };
            if ($status !== $m->status) {
                $m->update(['status' => $status]);
            }
        }
    }

    /** Add an expectation by hand: something a person knows is coming that the system cannot derive. */
    public function createManual(array $input, User $by): ExpectedMovement
    {
        $data = Validator::make($input, [
            'direction' => ['required', Rule::in(['in', 'out'])],
            'account_type' => ['required', Rule::in([BankAccount::CLIENT_MONEY, BankAccount::OPERATING])],
            'description' => ['required', 'string', 'max:255'],
            'reference' => ['nullable', 'string', 'max:100'],
            'amount' => ['required', 'regex:/^\d{1,11}(\.\d{1,2})?$/'],
            'expected_date' => ['required', 'date_format:Y-m-d'],
            'category' => ['required', Rule::in(array_keys(BankLineMatch::EXPLANATIONS))],
            'gl_account' => ['nullable', 'string', 'max:10'],
            'landlord_id' => ['nullable', 'exists:landlords,id'],
            'channel_id' => ['nullable', 'exists:channels,id'],
        ])->validate();

        $movement = ExpectedMovement::create([
            'key' => 'manual:'.now()->format('YmdHis').':'.bin2hex(random_bytes(4)), 'source' => 'manual', 'direction' => $data['direction'],
            'account_type' => $data['account_type'], 'description' => $data['description'], 'reference' => $data['reference'] ?? null,
            'landlord_id' => $data['landlord_id'] ?? null, 'channel_id' => $data['channel_id'] ?? null,
            'gross' => $data['amount'], 'deductions' => '0.00', 'expected_net' => $data['amount'], 'currency' => 'AED',
            'expected_date' => $data['expected_date'], 'tolerance_days' => (int) $this->settings->get('bank_match_days'),
            'overdue_on' => CarbonImmutable::parse($data['expected_date'])->addDays((int) $this->settings->get('missing_money_days'))->toDateString(),
            'status' => ExpectedMovement::EXPECTED, 'matched_amount' => '0.00',
            'details' => ['category' => $data['category'], 'gl_account' => $data['gl_account'] ?? null, 'created_by' => $by->id],
        ]);
        AuditLog::record('expected_movement.created', $movement, [], ['description' => $movement->description, 'amount' => $movement->expected_net]);
        $this->sync();

        return $movement->fresh();
    }

    /**
     * Give up on money that is not coming. For a channel payout the receivable is written off to OTA Variance.
     * VAT is not touched: any relief on a bad debt is a tax decision for the accountant.
     */
    public function writeOff(ExpectedMovement $movement, ?string $reason, User $by): ExpectedMovement
    {
        if (! $movement->isOpen()) {
            throw ValidationException::withMessages(['reason' => 'Only an open expected movement can be written off.']);
        }
        if (blank($reason)) {
            throw ValidationException::withMessages(['reason' => 'Say why this money is being written off.']);
        }

        return DB::transaction(function () use ($movement, $reason, $by) {
            $remaining = Money::fils($movement->bankAmount()) - Money::fils($movement->matched_amount);
            $entry = null;

            if ($movement->source === 'channel_payout' && ! $movement->estimate && $movement->journal_entry_id === null && $remaining > 0) {
                $channel = ['channel_id' => $movement->channel_id];
                $entry = $this->journals->postGala(Dubai::today()->toDateString(), 'BNK', "Channel payout written off: {$movement->description}", [
                    J::dr('6900', $remaining, $channel), J::cr('1100', $remaining, $channel),
                ], ['reservation_id' => $movement->reservation_id, 'source_type' => 'expected_movement', 'source_id' => $movement->id, 'details' => ['reason' => $reason]]);
            }

            $movement->update([
                'status' => ExpectedMovement::WRITTEN_OFF, 'written_off_at' => now(), 'written_off_by' => $by->id, 'write_off_reason' => mb_substr($reason, 0, 255),
                'details' => ($movement->details ?? []) + ['write_off_entry' => $entry?->ref],
            ]);
            AuditLog::record('expected_movement.written_off', $movement, [], ['description' => $movement->description, 'amount' => Money::decimal($remaining), 'reason' => $reason]);

            return $movement;
        });
    }

    // ---- Sources --------------------------------------------------------------------------------

    /** OTA and direct payouts: one per reservation. Exact once the date-of-supply entry or a payout report exists. */
    private function channelPayouts(): Collection
    {
        $receivable = Account::of(Account::GALA, '1100')->id;
        $supplies = JournalEntry::standing()->posted()->where('book', Account::GALA)->where('stage', 'S2')->whereNotNull('reservation_id')->with('lines')->get()->keyBy('reservation_id');
        // Receipts a person recorded by hand. What the bank module posted itself (advances, instalments) is already on its bank line.
        $receipts = JournalEntry::standing()->posted()->where('book', Account::GALA)->where('stage', 'S4')->whereNotNull('reservation_id')
            ->whereNotIn('id', BankLineMatch::whereNotNull('journal_entry_id')->select('journal_entry_id'))->pluck('id', 'reservation_id');
        $reported = ChannelPayoutLine::whereNotNull('reservation_id')->orderBy('id')->get()->groupBy('reservation_id');
        $expediaDays = (int) $this->settings->get('missing_money_days_expedia');
        $otherDays = (int) $this->settings->get('missing_money_days');

        return Reservation::with('channel')->invoiceable()->whereNull('cancelled_on')
            ->where(fn ($q) => $q->whereIn('id', $supplies->keys())->orWhere('expected_payout', '>', 0))->get()->toBase()
            ->map(function (Reservation $r) use ($supplies, $receipts, $reported, $receivable, $expediaDays, $otherDays) {
                $supply = $supplies->get($r->id);
                $net = $supply
                    ? (int) $supply->lines->where('account_id', $receivable)->sum(fn ($l) => Money::fils($l->debit) - Money::fils($l->credit))
                    : Money::fils($r->expected_payout);
                if ($net <= 0) {
                    return null;
                }

                $lines = $reported->get($r->id, collect());
                $basis = CarbonImmutable::parse((($r->channel?->payout_basis ?? 'check_out') === 'check_in' ? $r->check_in : $r->check_out)->format('Y-m-d'));
                $due = CarbonImmutable::parse(Channel::payoutDueFor($r->channel, $r->check_in, $r->check_out)->toDateString());
                $expedia = str_contains(strtolower((string) $r->channel?->code.$r->channel?->name), 'expedia');
                $gross = max(Money::fils($r->total_guest_paid), $net);

                return [
                    'key' => "res:{$r->id}", 'source' => 'channel_payout', 'direction' => 'in', 'account_type' => BankAccount::CLIENT_MONEY,
                    'channel_id' => $r->channel_id, 'reservation_id' => $r->id, 'landlord_id' => $supply?->lines->firstWhere('landlord_id')?->landlord_id,
                    'reference' => $r->channel_confirmation_code ?: (string) $r->hostaway_reservation_id,
                    'batch_reference' => $lines->pluck('payout_reference')->filter()->first(),
                    'description' => trim(($r->channel?->name ?? 'Channel').' payout, reservation '.$r->hostaway_reservation_id.' '.$r->guest_name),
                    'gross' => Money::decimal($gross), 'deductions' => Money::decimal($gross - $net), 'expected_net' => Money::decimal($net),
                    'reported_net' => $lines->isEmpty() ? null : Money::decimal($lines->sum(fn ($l) => Money::fils($l->amount))),
                    'expected_date' => ($lines->first()?->payout_date?->toDateString()) ?? $due->toDateString(),
                    // Expedia pays about 30 days after check-out and is chased after 35; the others after 10 days late.
                    'overdue_on' => $expedia ? $basis->addDays($expediaDays)->toDateString() : $due->addDays($otherDays)->toDateString(),
                    'estimate' => $supply === null, 'journal_entry_id' => $receipts->get($r->id),
                ];
            })->filter()->values();
    }

    /**
     * What Gala owes a booking agent, one per reservation, from the date-of-supply entry. The guest paid Gala in
     * full, so Gala pays the agent their cut afterwards: expected a week after check-in.
     */
    private function agentCommissions(): Collection
    {
        $payable = Account::of(Account::GALA, '2450')->id;

        return JournalEntry::standing()->posted()->where('book', Account::GALA)->where('stage', 'S2')->whereNotNull('reservation_id')
            ->whereHas('lines', fn ($q) => $q->where('account_id', $payable))->with(['lines', 'reservation.channel'])->get()->toBase()
            ->map(function (JournalEntry $e) use ($payable) {
                $r = $e->reservation;
                $amount = (int) $e->lines->where('account_id', $payable)->sum(fn ($l) => Money::fils($l->credit) - Money::fils($l->debit));
                if ($r === null || $r->cancelled_on !== null || $amount <= 0) {
                    return null;
                }
                $channel = $r->channel;

                return [
                    'key' => "agent:{$r->id}", 'source' => 'agent_commission', 'direction' => 'out', 'account_type' => 'any',
                    'channel_id' => $r->channel_id, 'reservation_id' => $r->id, 'landlord_id' => $e->lines->firstWhere('landlord_id')?->landlord_id,
                    'reference' => $r->channel_confirmation_code ?: (string) $r->hostaway_reservation_id,
                    'description' => trim(($channel?->name ?? 'Agent').' commission, reservation '.$r->hostaway_reservation_id.' '.$r->guest_name),
                    'gross' => Money::decimal($amount), 'deductions' => '0.00', 'expected_net' => Money::decimal($amount),
                    'expected_date' => CarbonImmutable::parse($r->check_in->format('Y-m-d'))->addDays(7)->toDateString(),
                    'details' => ['payee' => $channel?->agent_payee],
                ];
            })->filter()->values();
    }

    /** Payouts already recorded (with their proof), and what a finalised statement says is still owed. */
    private function ownerPayouts(): Collection
    {
        // A payout read off the statement is already on the bank: nothing more to expect.
        $fromBank = BankLineMatch::whereNull('reversed_at')->where('category', 'owner_payout')->get()->pluck('details.payout_id')->filter()->all();
        $recorded = Payout::where('status', Payout::RECORDED)->whereNotIn('id', $fromBank)->with('landlord')->get()->toBase()->map(fn (Payout $p) => [
            'key' => "payout:{$p->id}", 'source' => 'owner_payout', 'direction' => 'out', 'account_type' => BankAccount::CLIENT_MONEY,
            'landlord_id' => $p->landlord_id, 'reference' => $p->bank_reference, 'description' => "Payout {$p->ref} to {$p->landlord->code}",
            'gross' => $p->amount, 'deductions' => '0.00', 'expected_net' => $p->amount, 'expected_date' => $p->paid_on->toDateString(),
            'journal_entry_id' => JournalEntry::where('pair_id', $p->pair_id)->where('book', Account::GALA)->value('id'),
            'details' => ['payout_id' => $p->id],
        ]);

        $owed = Statement::whereIn('status', [Statement::FINAL, Statement::LOCKED])->with('landlord')->orderBy('period')->get()->toBase()
            ->groupBy('landlord_id')->map(function ($statements) {
                $latest = $statements->last();
                $held = $this->reports->clientMoney($latest->landlord);
                $amount = min(Money::fils($latest->closing), $held);
                $from = CarbonImmutable::parse($latest->period.'-01')->addMonth();

                return $amount <= 0 ? null : [
                    'key' => "owed:{$latest->landlord_id}:{$latest->period}", 'source' => 'owner_payout', 'direction' => 'out', 'account_type' => BankAccount::CLIENT_MONEY,
                    'landlord_id' => $latest->landlord_id, 'reference' => $latest->number, 'description' => "Payout due to {$latest->landlord->code}, statement {$latest->number}",
                    'gross' => Money::decimal($amount), 'deductions' => '0.00', 'expected_net' => Money::decimal($amount),
                    'expected_date' => ($latest->finalised_at ? CarbonImmutable::parse($latest->finalised_at)->max($from) : $from)->toDateString(),
                ];
            })->filter()->values();

        return $recorded->merge($owed);
    }

    /**
     * Gala's own fees and the VAT on them leave the client money account for the operating account once a month.
     * With one combined account (no separate client money and operating accounts) the fees never move, so nothing is expected.
     */
    private function feeTransfers(): Collection
    {
        $active = BankAccount::where('active', true)->pluck('type');
        if (! $active->contains(BankAccount::CLIENT_MONEY) || ! $active->contains(BankAccount::OPERATING)) {
            return collect();
        }

        $accounts = Account::where('book', Account::GALA)->whereIn('code', ['4000', '4100', '2200', '2210'])->pluck('id');
        $thisMonth = Dubai::today()->format('Y-m');

        return DB::table('journal_lines')->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
            ->where('journal_entries.kind', JournalEntry::POSTED)->where('journal_entries.book', Account::GALA)->whereIn('journal_lines.account_id', $accounts)
            ->get(['journal_entries.entry_date', 'journal_lines.debit', 'journal_lines.credit'])
            ->groupBy(fn ($l) => substr((string) $l->entry_date, 0, 7))
            ->map(function ($lines, $period) use ($thisMonth) {
                $amount = $lines->sum(fn ($l) => Money::fils($l->credit) - Money::fils($l->debit));
                $next = CarbonImmutable::parse($period.'-01')->addMonth();

                return $amount <= 0 || $period >= $thisMonth ? null : [
                    'key' => "fee:{$period}", 'source' => 'fee_transfer', 'direction' => 'out', 'account_type' => BankAccount::CLIENT_MONEY,
                    'reference' => "FEES {$period}", 'description' => "Gala Guests management fees and VAT for {$period}, to the operating account",
                    'gross' => Money::decimal($amount), 'deductions' => '0.00', 'expected_net' => Money::decimal($amount),
                    'expected_date' => $next->addDays(4)->toDateString(), 'estimate' => true,
                ];
            })->filter()->values();
    }

    private function supplierBills(): Collection
    {
        // A recurring bill is expected on its due date, and found on the statement by the words its rule names.
        return CompanyExpense::where('status', CompanyExpense::POSTED)->with(['supplier', 'recurringRule'])->get()->toBase()->map(fn (CompanyExpense $e) => [
            'key' => "exp:{$e->id}", 'source' => 'supplier_bill', 'direction' => 'out', 'account_type' => BankAccount::OPERATING,
            'reference' => $e->payment_reference ?: ($e->recurringRule?->bank_pattern ?: ($e->supplier->bank_pattern ?: ($e->supplier_invoice_no ?: $e->ref))), 'description' => "{$e->supplier->name}, {$e->ref}",
            'gross' => $e->gross, 'deductions' => '0.00', 'expected_net' => $e->gross,
            'expected_date' => ($e->paid_on ?? ($e->recurringRule ? $e->invoice_date : null) ?? CarbonImmutable::parse(($e->invoice_date ?? $e->posted_on)->toDateString())->addDays(30))->toDateString(),
            'journal_entry_id' => $e->payment_entry_id, 'details' => ['expense_id' => $e->id],
        ]);
    }

    /** Tourism Dirham and govt fees collected for the authority: what is held now, by the month it was collected. */
    private function govtFees(): Collection
    {
        $account = Account::of(Account::GALA, '2100')->id;
        $linked = BankLineMatch::whereNull('reversed_at')->whereNotNull('journal_entry_id')->pluck('journal_entry_id');

        $recorded = JournalEntry::standing()->posted()->where('book', Account::GALA)->where('stage', 'S6')->whereNotIn('id', $linked)->with('lines')->get()->toBase()
            ->map(fn (JournalEntry $e) => [
                'key' => "s6:{$e->id}", 'source' => 'govt_fees', 'direction' => 'out', 'account_type' => 'any',
                'reference' => $e->details['bank_reference'] ?? $e->ref, 'description' => "Govt fees remitted, {$e->ref}",
                'gross' => Money::decimal($amount = (int) $e->lines->where('account_id', $account)->sum(fn ($l) => Money::fils($l->debit))),
                'deductions' => '0.00', 'expected_net' => Money::decimal($amount), 'expected_date' => $e->entry_date->toDateString(), 'journal_entry_id' => $e->id,
            ]);

        $held = -$this->reports->balance(Account::GALA, '2100');
        $months = DB::table('journal_lines')->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
            ->where('journal_entries.kind', JournalEntry::POSTED)->where('journal_entries.book', Account::GALA)->where('journal_lines.account_id', $account)
            ->where('journal_lines.credit', '>', 0)->get(['journal_entries.entry_date', 'journal_lines.credit'])
            ->groupBy(fn ($l) => substr((string) $l->entry_date, 0, 7))->map(fn ($g) => $g->sum(fn ($l) => Money::fils($l->credit)))->sortKeysDesc();

        $due = collect();
        foreach ($months as $period => $collected) {
            $amount = min($collected, max(0, $held));
            $held -= $amount;
            if ($amount > 0) {
                $due->push([
                    'key' => "dtcm:{$period}", 'source' => 'govt_fees', 'direction' => 'out', 'account_type' => 'any',
                    'reference' => "DTCM {$period}", 'description' => "Tourism Dirham and govt fees collected in {$period}",
                    'gross' => Money::decimal($amount), 'deductions' => '0.00', 'expected_net' => Money::decimal($amount),
                    'expected_date' => CarbonImmutable::parse($period.'-01')->addMonth()->addDays(14)->toDateString(),
                ]);
            }
        }

        return $recorded->merge($due);
    }

    private function vatPayments(): Collection
    {
        return VatReturn::where('entity_type', VatReturn::GALA)->whereIn('status', [VatReturn::FILED, VatReturn::PAID])->where('payable', '>', 0)->get()->toBase()
            ->map(fn (VatReturn $r) => [
                'key' => "vat:{$r->id}", 'source' => 'vat_payment', 'direction' => 'out', 'account_type' => BankAccount::OPERATING,
                'reference' => $r->payment_reference ?: ($r->fta_reference ?: "VAT {$r->period}"), 'description' => "VAT return {$r->period} payable to the FTA",
                'gross' => $r->paid_amount ?? $r->payable, 'deductions' => '0.00', 'expected_net' => $r->paid_amount ?? $r->payable,
                'expected_date' => ($r->paid_on ?? $r->due_date)->toDateString(), 'journal_entry_id' => $r->payment_journal_entry_id,
                'details' => ['vat_return_id' => $r->id],
            ]);
    }

    public function landlordFor(ExpectedMovement $movement): ?Landlord
    {
        return $movement->landlord_id ? Landlord::find($movement->landlord_id) : null;
    }
}
