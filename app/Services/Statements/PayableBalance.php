<?php

namespace App\Services\Statements;

use App\Enums\DocumentType;
use App\Models\Account;
use App\Models\Document;
use App\Models\JournalEntry;
use App\Models\Landlord;
use App\Services\Ledger\LedgerReports;
use App\Services\Settings;
use App\Support\Money;

/**
 * What can be paid to a landlord right now.
 *
 * A stay's rent reaches the landlord's balance on the date of supply, but the management fee, the
 * cleaning recovery and the government fees only come off at conversion, 14 days later. Until then
 * those expected deductions are held back (confirmed by Mazen, 2026-12-12), so a landlord is never
 * overpaid:
 *
 *   payable = client money held − expected deductions of stays not yet invoiced
 */
class PayableBalance
{
    private const PASS_THROUGH = ['tourism_dirham', 'municipality_fee'];

    public function __construct(private LedgerReports $reports, private Settings $settings) {}

    /**
     * @return array{held: int, hold_back: int, payable: int, items: list<array<string, mixed>>} amounts in fils
     */
    public function for(Landlord $landlord): array
    {
        $held = $this->reports->clientMoney($landlord);
        $clientMoney = Account::of(Account::GALA, Account::CLIENT_MONEY)->id;

        // Stays whose date-of-supply entry stands for this landlord…
        $supplied = JournalEntry::standing()->posted()->where('book', Account::GALA)->where('stage', 'S2')
            ->whereHas('lines', fn ($q) => $q->where('account_id', $clientMoney)->where('landlord_id', $landlord->id))
            ->pluck('reservation_id')->filter()->unique();

        // …that are still on a pro forma.
        $proFormas = Document::currentProForma()->whereIn('reservation_id', $supplied)->with('reservation')->get()->groupBy('reservation_id');
        $recoverCleaning = $this->settings->get('cleaning_fee_treatment') === 'gala_recovers';
        $items = [];

        foreach ($proFormas as $documents) {
            $guest = $documents->first(fn (Document $d) => $d->type === DocumentType::ProFormaGuest);
            $fee = $documents->first(fn (Document $d) => $d->type === DocumentType::ProFormaFee);

            if ($guest === null) {
                continue;
            }

            $lines = collect($guest->data()['lines']);
            $cleaning = $recoverCleaning ? $lines->where('code', 'cleaning_fee')->sum(fn ($l) => Money::fils($l['net'])) : 0;
            $govt = $lines->whereIn('code', self::PASS_THROUGH)->sum(fn ($l) => Money::fils($l['gross']));
            $feeGross = $fee ? Money::fils($fee->gross) : 0;

            $items[] = [
                'reservation_id' => $guest->reservation_id,
                'hostaway_reservation_id' => $guest->reservation->hostaway_reservation_id,
                'pro_forma' => $guest->serial,
                'conversion_due' => $guest->conversion_due_date?->format('Y-m-d'),
                'management_fee' => $feeGross, 'cleaning' => $cleaning, 'govt_fees' => $govt,
                'total' => $feeGross + $cleaning + $govt,
            ];
        }

        $holdBack = array_sum(array_column($items, 'total'));

        return ['held' => $held, 'hold_back' => $holdBack, 'payable' => $held - $holdBack, 'items' => $items];
    }
}
