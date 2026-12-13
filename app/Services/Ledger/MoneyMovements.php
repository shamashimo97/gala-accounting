<?php

namespace App\Services\Ledger;

use App\Models\Account;
use App\Models\JournalEntry;
use App\Models\Landlord;
use App\Models\Reservation;
use App\Services\Ledger\JournalPairService as J;
use App\Support\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Journal entries for money that actually moves through Gala's bank: channel payouts in (S4), govt fees
 * out (S6), payouts to landlords (S8). The screens and bank matching that call these arrive in Phase 6;
 * the postings live here so the ledger is complete and testable now.
 */
class MoneyMovements
{
    public function __construct(private J $journals, private LedgerReports $reports) {}

    /**
     * S4: a channel payout for one reservation landed in the bank. A shortfall or excess against what
     * the channel owes goes to OTA Variance. The landlord's claim on Gala does not change: memo only.
     */
    public function channelPayoutReceived(Reservation $reservation, int $received, string $date, ?string $bankReference = null, string $bank = Account::BANK_CLIENT): JournalEntry
    {
        $supply = JournalEntry::standing()->posted()->where('reservation_id', $reservation->id)->where('stage', 'S2')->where('book', Account::GALA)->latest('id')->first();

        if ($supply === null) {
            throw ValidationException::withMessages(['reservation' => 'Nothing is owed by the channel for this reservation yet (no date-of-supply entry).']);
        }

        // A channel payout is recorded once per reservation. A wrong one is reversed, then recorded again.
        if (JournalEntry::standing()->posted()->where('reservation_id', $reservation->id)->where('stage', 'S4')->exists()) {
            throw ValidationException::withMessages(['reservation' => 'A channel payout is already recorded for this reservation.']);
        }
        if ($received < 0) {
            throw ValidationException::withMessages(['amount' => 'The amount received cannot be negative.']);
        }

        $channel = ['channel_id' => $reservation->channel_id];
        $expected = (int) $supply->lines->where('account_id', Account::of(Account::GALA, '1100')->id)->sum(fn ($l) => Money::fils($l->debit) - Money::fils($l->credit));
        $context = ['reservation_id' => $reservation->id, 'source_type' => 'bank', 'details' => array_filter(['bank_reference' => $bankReference, 'expected' => Money::decimal($expected)])];

        return DB::transaction(function () use ($reservation, $received, $expected, $date, $channel, $context, $supply, $bank) {
            $entry = $this->journals->postGala($date, 'S4', "Channel payout received, reservation {$reservation->hostaway_reservation_id}", [
                J::dr($bank, $received),
                J::dr('6900', $expected - $received, $channel),
                J::cr('1100', $expected, $channel),
            ], $context);

            $this->journals->memo(Account::LANDLORD, $supply->lines->firstWhere('landlord_id')->landlord, $date, 'S4',
                "Funds for reservation {$reservation->hostaway_reservation_id} received by the agent", ['reservation_id' => $reservation->id, 'amount' => $received]);

            return $entry;
        });
    }

    /** S6: Tourism Dirham / govt fees paid over to the authority. */
    public function govtFeesRemitted(int $amount, string $date, ?string $bankReference = null, string $bank = Account::BANK_CLIENT): JournalEntry
    {
        $owed = -$this->reports->balance(Account::GALA, '2100');

        if ($amount <= 0 || $amount > $owed) {
            throw ValidationException::withMessages(['amount' => 'The payment must be more than zero and no more than the '.Money::decimal($owed).' of government fees Gala is holding.']);
        }

        return $this->journals->postGala($date, 'S6', 'Tourism Dirham and govt fees remitted', [
            J::dr('2100', $amount),
            J::cr($bank, $amount),
        ], ['source_type' => 'bank', 'details' => array_filter(['bank_reference' => $bankReference])]);
    }

    /**
     * S8: payout to a landlord.
     * [RULE] A payout cannot exceed what Gala holds for the landlord unless an override reason is given.
     *
     * @return array{gala: JournalEntry, landlord: JournalEntry}
     */
    public function landlordPayout(Landlord $landlord, int $amount, string $date, ?string $bankReference = null, ?string $overrideReason = null, string $bank = Account::BANK_CLIENT): array
    {
        $available = $this->reports->clientMoney($landlord);

        if ($amount <= 0) {
            throw ValidationException::withMessages(['amount' => 'A payout must be more than zero.']);
        }
        if ($amount > $available && blank($overrideReason)) {
            throw ValidationException::withMessages(['amount' => 'The payout of '.Money::decimal($amount).' is more than the '.Money::decimal($available)." held for {$landlord->code}."]);
        }

        return $this->journals->postPair($landlord, $date, 'S8', "Payout to {$landlord->code}", [
            J::dr(Account::CLIENT_MONEY, $amount, ['landlord_id' => $landlord->id]),
            J::cr($bank, $amount),
        ], [
            J::dr('1510', $amount),
            J::cr(Account::DUE_FROM_GALA, $amount),
        ], ['source_type' => 'payout', 'details' => array_filter(['bank_reference' => $bankReference, 'override_reason' => $overrideReason])]);
    }
}
