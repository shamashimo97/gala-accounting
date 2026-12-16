<?php

namespace App\Services\Ledger;

use App\Enums\DocumentType;
use App\Models\Account;
use App\Models\Document;
use App\Models\JournalEntry;
use App\Models\PeriodLock;
use App\Models\Reservation;
use App\Services\Ledger\JournalPairService as J;
use App\Services\PeriodLocks;
use App\Services\Settings;
use App\Support\Dubai;
use App\Support\Money;

/**
 * Posts the journal entries for each stage of a reservation's life (Follow-up 4, as narrowed by
 * Follow-up 5: no landlord expenses, so there is no stage S5).
 *
 * sync() is state-based, not event-based: it looks at where the reservation and its documents are and
 * posts whatever is missing, so a missed run is caught up by the next one and running twice does nothing.
 *
 *   S0  booking confirmed            memo in both books
 *   S1  pro forma issued             memo in both books; reversed when the pro forma is superseded
 *   S2  date of supply               Gala: Dr OTA Receivable, Cr Client Money
 *                                    Landlord: Dr Due from Gala, Dr OTA charges, Cr revenue, Cr govt fees
 *                                    payable, Cr VAT accrued (registered landlords)
 *   S3a guest tax invoice            memo reverses S1; landlord: Dr VAT accrued, Cr Output VAT
 *   S3b management fee tax invoice   Gala: Dr Client Money, Cr fee income, Cr Output VAT; landlord mirrored
 *   S3c cleaning recovery            Gala: Dr Client Money, Cr Cleaning Recovery; landlord mirrored
 *   S3d govt fees transferred        Gala: Dr Client Money, Cr DTCM payable; landlord mirrored
 *   S9  cancelled before supply      memo reversals
 *   S10 changed after supply         reverse S2 today, re-post at the corrected amounts
 *   S11 credit note                  reverse S2 and S3a–d on the credit note date
 */
class ReservationLedger
{
    private const REVENUE = [
        'accommodation' => '4500', 'discount' => '4500', 'cleaning_fee' => '4510',
        'extra_guest_fee' => '4520', 'pet_fee' => '4520', 'other_guest_fee' => '4520',
    ];

    private const PASS_THROUGH = ['tourism_dirham', 'municipality_fee'];

    private const OTA_EXPENSE = ['ota_host_commission' => '5500', 'ota_payment_processing' => '5510', 'ota_resolution' => '5520', 'agent_commission' => '5530'];

    public function __construct(private J $journals, private Settings $settings, private PeriodLocks $locks, private LedgerReports $reports) {}

    /** Bring the reservation's journals in line with its documents. Call inside a transaction. */
    public function sync(Reservation $reservation): void
    {
        $reservation->loadMissing(['lines', 'channel']);

        $documents = Document::where('reservation_id', $reservation->id)->with('landlord')->orderBy('id')->get();
        if ($documents->isEmpty()) {
            return;
        }

        $guestPf = $documents->first(fn (Document $d) => $d->type === DocumentType::ProFormaGuest && $d->status === Document::CURRENT);
        $feePf = $documents->first(fn (Document $d) => $d->type === DocumentType::ProFormaFee && $d->status === Document::CURRENT);
        $invoiced = Document::where('reservation_id', $reservation->id)->liveInvoices()->exists();
        $landlord = $documents->last()->landlord;
        $today = Dubai::today()->toDateString();

        // [RULE] A landlord whose mirror check fails is frozen: nothing more is posted until it is explained.
        if (! $this->reports->mirror($landlord)['ok']) {
            return;
        }

        if ($invoiced) {
            return; // Converted: everything was posted at conversion; changes go through a credit note.
        }

        $s0 = $this->standing($reservation, 'S0', JournalEntry::MEMO);
        $s1 = $this->standing($reservation, 'S1', JournalEntry::MEMO);
        $s2 = $this->standing($reservation, 'S2', JournalEntry::POSTED);

        if ($guestPf === null) {
            // No longer an invoiceable booking: undo whatever stands.
            if ($s2) {
                $this->journals->reverse($s2, $today, 'S10', "Reservation {$reservation->hostaway_reservation_id} cancelled after the date of supply: S2 reversed");
            }
            foreach (array_filter([$s1, $s0]) as $memo) {
                $this->journals->reverse($memo, $today, 'S9', "Reservation {$reservation->hostaway_reservation_id} no longer invoiced: {$memo->ref} reversed");
            }

            return;
        }

        $id = $reservation->hostaway_reservation_id;

        if ($s0 === null) {
            $booked = $reservation->booked_at ? Dubai::format($reservation->booked_at, 'Y-m-d') : $today;

            $this->journals->memoPair($landlord, min($booked, $today), 'S0',
                "Expected booking {$id} via {$reservation->channel->name}", "Expected booking {$id} via {$reservation->channel->name}",
                ['reservation_id' => $reservation->id, 'gala_amount' => $reservation->total_guest_paid, 'landlord_amount' => $reservation->total_guest_paid]);
        }

        // S1 follows the current pro forma versions.
        $versions = ['guest' => $guestPf->id, 'fee' => $feePf?->id];
        if ($s1 === null || ($s1->details['pro_formas'] ?? null) !== $versions) {
            if ($s1) {
                $this->journals->reverse($s1, $today, 'S1', "Pro forma superseded: {$s1->ref} reversed");
            }

            $this->journals->memoPair($landlord, $today, 'S1',
                $feePf ? "Pro forma {$feePf->serial} v{$feePf->version}: expected management fee" : 'No management fee pro forma',
                "Pro forma {$guestPf->serial} v{$guestPf->version}: expected revenue",
                ['reservation_id' => $reservation->id, 'document_id' => $guestPf->id, 'gala_amount' => $feePf?->gross, 'landlord_amount' => $guestPf->gross, 'details' => ['pro_formas' => $versions]]);
        }

        // S2 on the date of supply; S10 if the amounts changed after it was posted.
        if ($guestPf->date_of_supply->format('Y-m-d') <= $today) {
            $this->ensureSupply($reservation, $guestPf, $s2);
        }
    }

    /** Conversion: called inside the issuing transaction, right after the tax invoices are written. */
    public function converted(Reservation $reservation, Document $guestInvoice, ?Document $feeInvoice): void
    {
        $reservation->loadMissing(['lines', 'channel']);
        $landlord = $guestInvoice->landlord;
        $date = $guestInvoice->issue_date->format('Y-m-d');
        $id = $reservation->hostaway_reservation_id;
        $context = ['reservation_id' => $reservation->id];

        $this->ensureSupply($reservation, $guestInvoice, $this->standing($reservation, 'S2', JournalEntry::POSTED), $date);

        // S3a: the pro forma memo is closed and the tax invoice number recorded.
        if ($s1 = $this->standing($reservation, 'S1', JournalEntry::MEMO)) {
            $this->journals->reverse($s1, $date, 'S3a', 'Converted to '.$guestInvoice->serial.($feeInvoice ? ' and '.$feeInvoice->serial : ''), ['document_id' => $guestInvoice->id]);
        }

        // Guest VAT becomes output VAT on the tax invoice date (registered landlords).
        if (($vat = Money::fils($guestInvoice->vat)) !== 0) {
            $this->journals->postLandlord($landlord, $date, 'S3a', "Output VAT on {$guestInvoice->serial}", [
                J::dr('2610', $vat),
                J::cr('2600', $vat, ['tax_code' => 'SR-DXB']),
            ], $context + ['document_id' => $guestInvoice->id]);
        }

        if ($feeInvoice) {
            [$net, $feeVat, $gross] = [Money::fils($feeInvoice->net), Money::fils($feeInvoice->vat), Money::fils($feeInvoice->gross)];

            $this->journals->postPair($landlord, $date, 'S3b', "Management fee {$feeInvoice->serial}, reservation {$id}", [
                J::dr(Account::CLIENT_MONEY, $gross, ['landlord_id' => $landlord->id]),
                J::cr('4000', $net, ['tax_code' => 'SR-DXB']),
                J::cr('2200', $feeVat, ['tax_code' => 'SR-DXB']),
            ], [
                J::dr('5600', $net),
                // Input VAT if the landlord can recover it, otherwise part of the cost.
                J::dr($landlord->vat_registered ? '1600' : '5610', $feeVat, ['tax_code' => $landlord->vat_registered ? 'P-SR' : null]),
                J::cr(Account::DUE_FROM_GALA, $gross),
            ], $context + ['document_id' => $feeInvoice->id]);
        }

        $lines = collect($guestInvoice->data()['lines']);

        $cleaning = $lines->where('code', 'cleaning_fee')->sum(fn ($l) => Money::fils($l['net']));
        if ($cleaning !== 0 && $this->settings->get('cleaning_fee_treatment') === 'gala_recovers') {
            $this->journals->postPair($landlord, $date, 'S3c', "Cleaning recovery, reservation {$id}", [
                J::dr(Account::CLIENT_MONEY, $cleaning, ['landlord_id' => $landlord->id]),
                J::cr('4100', $cleaning),
            ], [
                J::dr('5700', $cleaning),
                J::cr(Account::DUE_FROM_GALA, $cleaning),
            ], $context + ['document_id' => $guestInvoice->id]);
        }

        $fees = $lines->whereIn('code', self::PASS_THROUGH)->sum(fn ($l) => Money::fils($l['gross']));
        if ($fees !== 0) {
            $this->journals->postPair($landlord, $date, 'S3d', "Tourism Dirham and govt fees transferred, reservation {$id}", [
                J::dr(Account::CLIENT_MONEY, $fees, ['landlord_id' => $landlord->id]),
                J::cr('2100', $fees),
            ], [
                J::dr('2500', $fees),
                J::cr(Account::DUE_FROM_GALA, $fees),
            ], $context + ['document_id' => $guestInvoice->id]);
        }
    }

    /**
     * S11: credit notes were issued. Everything posted for the reservation is reversed on the credit
     * note date. (Credit notes credit the whole invoice, so the reversal is in full.)
     *
     * @param  list<Document>  $creditNotes
     */
    public function credited(Reservation $reservation, array $creditNotes): void
    {
        $date = $creditNotes[0]->issue_date->format('Y-m-d');
        $byInvoice = collect($creditNotes)->keyBy('credits_document_id');
        $guestNote = collect($creditNotes)->first(fn (Document $d) => $d->type === DocumentType::CreditNoteGuest) ?? $creditNotes[0];
        $done = [];

        $entries = JournalEntry::standing()->posted()->where('reservation_id', $reservation->id)
            ->whereIn('stage', ['S3d', 'S3c', 'S3b', 'S3a', 'S2'])->orderByDesc('id')->get();

        foreach ($entries as $entry) {
            if ($entry->pair_id !== null && isset($done[$entry->pair_id])) {
                continue;
            }
            $done[$entry->pair_id ?? 'e'.$entry->id] = true;

            $note = $byInvoice->get($entry->document_id) ?? $guestNote;
            $this->journals->reverse($entry, $date, 'S11', "Credit note {$note->serial}: {$entry->ref} reversed", ['document_id' => $note->id]);
        }
    }

    // ------------------------------------------------------------------------------------------

    /** Post S2 if it is missing; reverse and re-post (S10) if it no longer matches the document. */
    private function ensureSupply(Reservation $reservation, Document $guest, ?JournalEntry $standing, ?string $fallbackDate = null): void
    {
        $landlord = $guest->landlord;
        $channel = ['channel_id' => $reservation->channel_id];
        $data = $guest->data();
        $gross = Money::fils($guest->gross);

        $landlordLines = [];
        $payout = $gross;
        $agent = 0;

        foreach ($reservation->lines as $line) {
            if (isset(self::OTA_EXPENSE[$line->code->value])) {
                $amount = Money::fils($line->amount); // negative: a charge
                $payout += $amount;
                $landlordLines[] = J::dr(self::OTA_EXPENSE[$line->code->value], -$amount, $channel);
                if ($line->code->value === 'agent_commission') {
                    $agent -= $amount;
                }
            }
        }

        foreach ($data['lines'] as $line) {
            $landlordLines[] = in_array($line['code'], self::PASS_THROUGH, true)
                ? J::cr('2500', Money::fils($line['gross']), ['description' => $line['description']])
                : J::cr(self::REVENUE[$line['code']] ?? '4520', Money::fils($line['net']), $channel + ['description' => $line['description']]);
        }

        // Guest VAT waits here until the tax invoice is issued.
        $landlordLines[] = J::cr('2610', Money::fils($guest->vat));
        array_unshift($landlordLines, J::dr(Account::DUE_FROM_GALA, $payout));

        // A booking agent's guest pays Gala in full: Gala owes the agent their cut, and the rest is the landlord's.
        $galaLines = array_values(array_filter([
            J::dr('1100', $payout + $agent, $channel),
            J::cr(Account::CLIENT_MONEY, $payout, ['landlord_id' => $landlord->id]),
            $agent !== 0 ? J::cr('2450', $agent, $channel) : null,
        ]));

        $basis = sha1(json_encode([$galaLines, $landlordLines]));
        $fallback = $fallbackDate ?? Dubai::today()->toDateString();
        $id = $reservation->hostaway_reservation_id;

        if ($standing && ($standing->details['basis'] ?? null) === $basis) {
            return;
        }

        if ($standing) {
            $this->journals->reverse($standing, $fallback, 'S10', "Reservation {$id} changed after the date of supply: {$standing->ref} reversed");
        }

        if ($payout === 0) {
            return;
        }

        // The first posting is dated at the date of supply when that period is still open. A re-post, or a
        // posting into a period that has since been locked, is dated today.
        $supply = $guest->date_of_supply->format('Y-m-d');
        $first = ! JournalEntry::where('reservation_id', $reservation->id)->where('stage', 'S2')->exists();
        $date = $first && $this->open($supply, $landlord->id) ? $supply : $fallback;

        $this->journals->postPair($landlord, $date, 'S2', "Date of supply, reservation {$id}", $galaLines, $landlordLines, [
            'reservation_id' => $reservation->id,
            'document_id' => $guest->pro_forma_id ?? $guest->id,
            'details' => ['basis' => $basis, 'date_of_supply' => $supply] + ($standing ? ['reposts' => $standing->ref] : []),
        ]);
    }

    private function open(string $date, int $landlordId): bool
    {
        return ! $this->locks->isLocked($date) && ! $this->locks->isLocked($date, PeriodLock::ENTITY_LANDLORD, $landlordId);
    }

    private function standing(Reservation $reservation, string $stage, string $kind): ?JournalEntry
    {
        return JournalEntry::standing()->where('reservation_id', $reservation->id)->where('stage', $stage)
            ->where('kind', $kind)->where('book', Account::GALA)->orderByDesc('id')->first();
    }
}
