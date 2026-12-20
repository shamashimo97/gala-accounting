<?php

namespace App\Services\Reconciliation;

use App\Enums\DiscrepancyStatus;
use App\Enums\DocumentType;
use App\Enums\ReservationStatus;
use App\Models\Channel;
use App\Models\Account;
use App\Models\BankAccount;
use App\Models\BankLine;
use App\Models\BankLineMatch;
use App\Models\ChannelPayoutLine;
use App\Models\CompanyExpense;
use App\Models\Discrepancy;
use App\Models\Document;
use App\Models\ExpectedMovement;
use App\Models\JournalEntry;
use App\Models\Landlord;
use App\Models\Payout;
use App\Models\ReconciliationRun;
use App\Models\Reservation;
use App\Models\Statement;
use App\Models\User;
use App\Services\Bank\BankCycles;
use App\Services\Bank\ExpectedMovements;
use App\Services\DiscrepancyService;
use App\Services\Documents\DocumentVerifier;
use App\Services\Hostaway\BreakdownDeriver;
use App\Services\Hostaway\ReservationImporter;
use App\Services\Ledger\LedgerReports;
use App\Services\Settings;
use App\Services\Statements\StatementService;
use App\Services\Vat\VatReturnBuilder;
use App\Support\AuditContext;
use App\Support\Dubai;
use App\Support\Money;
use Carbon\CarbonImmutable;
use LogicException;
use Throwable;

/**
 * The eight reconciliation checks. Run every night and on demand.
 *
 * A check never changes money or documents. It raises a discrepancy for each thing that does not
 * tie, refreshes the ones already open, and closes the ones that now pass. A discrepancy a person
 * has accepted is not raised again.
 */
class ReconciliationRunner
{
    public const CHECKS = [
        'breakdown' => 'Breakdown integrity',
        'hostaway' => 'Hostaway against the system',
        'channel_payouts' => 'Channel payouts against expected',
        'bank' => 'Bank against payouts',
        'serials' => 'Serial audit',
        'ledger' => 'Ledger integrity',
        'vat' => 'VAT tie-out',
        'statements' => 'Statement tie-out',
    ];

    /** The discrepancy types each check raises, and therefore may close again by itself. */
    public const OWNED = [
        'breakdown' => [...ReservationImporter::BREAKDOWN_CHECKS, 'breakdown_stale'],
        'hostaway' => ['hostaway_drift', 'ledger_behind_hostaway'],
        'channel_payouts' => ['payout_missing', 'payout_partial', 'payout_overpaid', 'payout_duplicate', 'payout_late', 'payout_unmatched_line'],
        'bank' => ['bank_unmatched', 'payout_not_in_bank', 'receipt_not_in_bank', 'missing_money', 'bank_cycle_overdue'],
        'serials' => ['serial_problem', 'serial_date_order', 'converted_without_invoice', 'invoice_without_reservation'],
        'ledger' => ['ledger_problem', 'mirror_broken'],
        'vat' => ['vat_tie_out'],
        'statements' => ['statement_tie_out', 'statement_stale'],
    ];

    /** @var array<string, list<int>> discrepancy ids flagged in this run, per check */
    private array $flagged = [];

    private int $raised = 0;

    /** First month of the books (Y-m), from the earliest bank account opening date. */
    private ?string $booksStart = null;

    public function __construct(
        private DiscrepancyService $discrepancies,
        private BreakdownDeriver $deriver,
        private ReservationImporter $importer,
        private DocumentVerifier $verifier,
        private LedgerReports $reports,
        private VatReturnBuilder $vat,
        private StatementService $statements,
        private BankMatcher $matcher,
        private Settings $settings,
    ) {}

    public function run(?User $by = null): ReconciliationRun
    {
        $run = ReconciliationRun::create(['started_at' => now(), 'source' => app(AuditContext::class)->source()->value, 'triggered_by' => $by?->id]);
        $this->flagged = array_fill_keys(array_keys(self::CHECKS), []);
        $this->raised = 0;
        $opening = BankAccount::where('active', true)->whereNotNull('opening_date')->min('opening_date');
        $this->booksStart = $opening ? substr((string) $opening, 0, 7) : null;
        $results = [];
        $cleared = 0;

        // Payout statement lines whose reservation arrived later (or is stored under another form of its code).
        app(StatementImporter::class)->relinkUnmatched();

        foreach (self::CHECKS as $check => $label) {
            try {
                $outcome = $this->{'check'.str_replace(' ', '', ucwords(str_replace('_', ' ', $check)))}();
                $cleared += $this->settle($check);
                $open = Discrepancy::active()->where('check_code', $check)->count();
                $results[$check] = ['label' => $label, 'status' => $open === 0 ? 'ok' : 'problems', 'open' => $open] + $outcome;
            } catch (Throwable $e) {
                report($e);
                $results[$check] = ['label' => $label, 'status' => 'error', 'checked' => 0, 'open' => Discrepancy::active()->where('check_code', $check)->count(),
                    'note' => 'The check could not run: '.mb_substr($e->getMessage(), 0, 200)];
            }
        }

        $run->update(['finished_at' => now(), 'results' => $results, 'raised' => $this->raised, 'cleared' => $cleared, 'active_after' => Discrepancy::active()->count()]);

        return $run;
    }

    // ---- 1. Breakdown integrity ---------------------------------------------------------------

    /** Components add up to the total the guest paid; OTA deductions tie to the expected payout. */
    private function checkBreakdown(): array
    {
        $checked = 0;

        Reservation::whereNotNull('latest_snapshot_id')->with('latestSnapshot')->chunkById(200, function ($reservations) use (&$checked) {
            foreach ($reservations as $reservation) {
                $checked++;
                $result = $this->deriver->derive($reservation->latestSnapshot->data());

                foreach (ReservationImporter::BREAKDOWN_CHECKS as $type) {
                    if (isset($result['issues'][$type])) {
                        $this->flag('breakdown', $type, Discrepancy::HIGH, $this->importer->summary($type, $result['issues'][$type]),
                            ['reservation' => $reservation, 'details' => $result['issues'][$type] + ['snapshot_id' => $reservation->latest_snapshot_id]]);
                    }
                }

                if (Money::decimal($result['total']) !== $reservation->total_guest_paid || Money::decimal($result['expected_payout']) !== $reservation->expected_payout) {
                    $this->flag('breakdown', 'breakdown_stale', Discrepancy::MEDIUM,
                        "Reservation {$reservation->hostaway_reservation_id}: the stored totals differ from its latest Hostaway snapshot.",
                        ['reservation' => $reservation, 'details' => ['stored_total' => $reservation->total_guest_paid, 'snapshot_total' => Money::decimal($result['total']),
                            'stored_payout' => $reservation->expected_payout, 'snapshot_payout' => Money::decimal($result['expected_payout'])]]);
                }
            }
        });

        return ['checked' => $checked];
    }

    // ---- 2. Hostaway against the system -------------------------------------------------------

    /** What was invoiced and posted still agrees with the latest Hostaway snapshot. */
    private function checkHostaway(): array
    {
        $checked = 0;
        $longStay = (int) $this->settings->get('long_stay_threshold_nights');
        $handled = Discrepancy::whereIn('status', [DiscrepancyStatus::Open, DiscrepancyStatus::Investigating, DiscrepancyStatus::Accepted])
            ->where('type', 'changed_after_conversion')->pluck('reservation_id')->flip();
        $supply = $this->supplyEntries();

        $guestDocs = Document::whereIn('type', [DocumentType::ProFormaGuest, DocumentType::TaxInvoiceGuest])->withCount('creditNotes')->get()->groupBy('reservation_id');

        foreach (Reservation::whereIn('id', $guestDocs->keys()->filter())->get() as $reservation) {
            $checked++;
            $documents = $guestDocs[$reservation->id];
            $invoices = $documents->filter(fn (Document $d) => $d->type === DocumentType::TaxInvoiceGuest && $d->credit_notes_count === 0);
            $proForma = $documents->first(fn (Document $d) => $d->type === DocumentType::ProFormaGuest && $d->status === Document::CURRENT);
            $cancelled = $reservation->status === ReservationStatus::Cancelled;
            $total = Money::fils($reservation->total_guest_paid);

            if ($invoices->isNotEmpty() && ! isset($handled[$reservation->id])) {
                $invoiced = $invoices->sum(fn (Document $d) => Money::fils($d->gross));
                $whole = $invoices->count() === 1 && (int) $reservation->nights < $longStay;

                if ($cancelled) {
                    $this->flag('hostaway', 'hostaway_drift', Discrepancy::HIGH,
                        "Reservation {$reservation->hostaway_reservation_id} is cancelled in Hostaway but tax invoice {$invoices->first()->serial} has not been credited.",
                        ['reservation' => $reservation, 'subject' => 'cancelled', 'details' => ['invoice' => $invoices->first()->serial]]);
                } elseif ($whole && $invoiced !== $total) {
                    $this->flag('hostaway', 'hostaway_drift', Discrepancy::HIGH,
                        sprintf('Reservation %s: tax invoice %s is for %s but Hostaway now shows %s.', $reservation->hostaway_reservation_id, $invoices->first()->serial, Money::decimal($invoiced), Money::decimal($total)),
                        ['reservation' => $reservation, 'subject' => 'invoice', 'details' => ['invoice' => $invoices->first()->serial, 'invoiced' => Money::decimal($invoiced), 'hostaway' => Money::decimal($total)]]);
                }
            } elseif ($invoices->isEmpty() && $proForma && ! $cancelled && Money::fils($proForma->gross) !== $total && (int) $reservation->nights < $longStay) {
                $this->flag('hostaway', 'hostaway_drift', Discrepancy::MEDIUM,
                    sprintf('Reservation %s: pro forma %s is for %s but Hostaway now shows %s.', $reservation->hostaway_reservation_id, $proForma->serial, $proForma->gross, Money::decimal($total)),
                    ['reservation' => $reservation, 'subject' => 'proforma', 'details' => ['pro_forma' => $proForma->serial, 'pro_forma_gross' => $proForma->gross, 'hostaway' => Money::decimal($total)]]);
            }

            // The amount owed by the channel in the ledger still equals Hostaway's expected payout.
            if (isset($supply[$reservation->id]) && ! $cancelled && ! isset($handled[$reservation->id]) && $supply[$reservation->id]['expected'] !== Money::fils($reservation->expected_payout)
                && (int) $reservation->nights < $longStay) {
                $this->flag('hostaway', 'ledger_behind_hostaway', Discrepancy::MEDIUM,
                    sprintf('Reservation %s: the ledger expects %s from the channel but Hostaway now shows %s.', $reservation->hostaway_reservation_id,
                        Money::decimal($supply[$reservation->id]['expected']), $reservation->expected_payout),
                    ['reservation' => $reservation, 'details' => ['ledger' => Money::decimal($supply[$reservation->id]['expected']), 'hostaway' => $reservation->expected_payout, 'entry' => $supply[$reservation->id]['ref']]]);
            }
        }

        return ['checked' => $checked];
    }

    // ---- 3. Channel payouts against expected --------------------------------------------------

    /** Every stay that has reached its date of supply is paid by its channel: in full, once, on time. */
    private function checkChannelPayouts(): array
    {
        $today = Dubai::today();
        $tolerance = Money::fils($this->settings->get('payout_tolerance'));
        $comparison = app(PayoutComparison::class);
        // A payout in the bank-matching window after its due date is on time (weekends and bank clearing).
        $grace = (int) $this->settings->get('bank_match_days');
        // Where the Bank module expects the payout, money that has not come is reported once there, as missing money.
        $tracked = ExpectedMovement::where('source', 'channel_payout')->pluck('key')->flip();
        $supply = $this->supplyEntries();
        // Money can land on any of our money accounts (8981, the payment link, cash, crypto), and a direct guest can pay in instalments.
        $bank = BankAccount::pluck('account_id')->push(Account::of(Account::GALA, '1000')->id)->filter()->unique()->all();

        $lines = ChannelPayoutLine::whereNotNull('reservation_id')->get()->groupBy('reservation_id');
        $receipts = JournalEntry::standing()->posted()->where('book', Account::GALA)->where('stage', 'S4')->whereIn('reservation_id', array_keys($supply))->with('lines')->orderBy('entry_date')->get()->groupBy('reservation_id');
        $reservations = Reservation::whereIn('id', array_keys($supply))->where('status', ReservationStatus::Confirmed)->with(['channel', 'lines'])->get();

        foreach ($reservations as $reservation) {
            $expected = $supply[$reservation->id]['expected'];
            if ($expected <= 0) {
                continue;
            }
            // The channel's VAT on its own commission and payment fee is not in Hostaway's breakdown: it is explained, not short.
            $channelVat = $comparison->channelVat($reservation);

            $own = $lines->get($reservation->id, collect());
            $receipt = $receipts->get($reservation->id);
            $due = Channel::payoutDueFor($reservation->channel, $reservation->check_in, $reservation->check_out);
            $context = ['reservation' => $reservation];

            if ($own->isEmpty() && $receipt === null) {
                if ($today->toDateString() > $due->toDateString() && ! $tracked->has("res:{$reservation->id}")) {
                    $this->flag('channel_payouts', 'payout_missing', Discrepancy::MEDIUM,
                        sprintf('Reservation %s: no payout from %s. %s was due by %s.', $reservation->hostaway_reservation_id, $reservation->channel?->name ?? 'the channel', Money::decimal($expected), $due->format('d M Y')),
                        $context + ['details' => ['expected' => Money::decimal($expected), 'due' => $due->toDateString()]]);
                }

                continue;
            }

            $received = $own->isNotEmpty()
                ? $own->sum(fn (ChannelPayoutLine $l) => Money::fils($l->amount))
                : (int) $receipt->sum(fn (JournalEntry $e) => $e->lines->whereIn('account_id', $bank)->sum(fn ($l) => Money::fils($l->debit) - Money::fils($l->credit)));
            $paidOn = $own->isNotEmpty() ? $own->min('payout_date')->format('Y-m-d') : $receipt->first()->entry_date->format('Y-m-d');
            $details = ['expected' => Money::decimal($expected), 'received' => Money::decimal($received), 'difference' => Money::decimal($received - $expected)];

            // The same amount in the same payout twice is a duplicate; equal monthly instalments of a long stay are not.
            $repeats = $own->filter(fn (ChannelPayoutLine $l) => Money::fils($l->amount) > 0)
                ->groupBy(fn (ChannelPayoutLine $l) => $l->amount.'|'.($l->payout_reference ?? $l->payout_date->format('Y-m-d')))->filter(fn ($g) => $g->count() > 1);
            if ($repeats->isNotEmpty()) {
                $this->flag('channel_payouts', 'payout_duplicate', Discrepancy::MEDIUM,
                    sprintf('Reservation %s: the same payout of %s appears %d times on channel statements.', $reservation->hostaway_reservation_id, $repeats->first()->first()->amount, $repeats->first()->count()),
                    $context + ['details' => $details + ['line_ids' => $repeats->first()->pluck('id')->all()]]);
            } elseif ($received < $expected - $tolerance && abs($expected - $channelVat - $received) > $tolerance
                // Hostaway is the source of truth: a payout equal to its current expected payout (with the channel's fee VAT taken off
                // since 18 Dec) is not short, even where the date-of-supply entry was booked before that rule. The ledger side shows as ledger_behind_hostaway.
                && abs(Money::fils($reservation->expected_payout) - $received) > $tolerance
                && $reservation->check_out->format('Y-m-d') < $today->toDateString()) {
                // A long stay still in progress is paid in instalments (Airbnb pays monthly): short only once it has ended.
                $this->flag('channel_payouts', 'payout_partial', Discrepancy::MEDIUM,
                    sprintf('Reservation %s: %s received of %s expected (%s short).', $reservation->hostaway_reservation_id, Money::decimal($received), Money::decimal($expected), Money::decimal($expected - $received)),
                    $context + ['details' => $details]);
            } elseif ($received > $expected + $tolerance) {
                $this->flag('channel_payouts', 'payout_overpaid', Discrepancy::MEDIUM,
                    sprintf('Reservation %s: %s received but only %s expected.', $reservation->hostaway_reservation_id, Money::decimal($received), Money::decimal($expected)),
                    $context + ['details' => $details]);
            }

            if ($paidOn > $due->addDays($grace)->toDateString()) {
                $this->flag('channel_payouts', 'payout_late', Discrepancy::LOW,
                    sprintf('Reservation %s: paid on %s, due by %s.', $reservation->hostaway_reservation_id, CarbonImmutable::parse($paidOn)->format('d M Y'), $due->format('d M Y')),
                    $context + ['details' => ['paid_on' => $paidOn, 'due' => $due->toDateString()]]);
            }
        }

        foreach (ChannelPayoutLine::whereNull('reservation_id')->with('channel')->get() as $line) {
            $this->flag('channel_payouts', 'payout_unmatched_line', Discrepancy::MEDIUM,
                "{$line->channel->name} statement line \"{$line->reference}\" for {$line->amount} on {$line->payout_date->format('d M Y')} matches no reservation.",
                ['subject' => "payout-line:{$line->id}", 'period' => $line->payout_date->format('Y-m'), 'link' => route('reconciliation.imports.show', $line->statement_import_id, false)]);
        }

        return ['checked' => $reservations->count()];
    }

    // ---- 4. Bank against payouts --------------------------------------------------------------

    /** Every bank movement is explained, and every recorded payout and receipt is in the bank. */
    private function checkBank(): array
    {
        $this->matcher->matchAll();

        $module = $this->checkBankModule();

        if (BankLine::legacy()->count() === 0) {
            return $module > 0 || BankAccount::exists() ? ['checked' => $module] : ['checked' => 0, 'note' => 'No bank statement has been imported yet.'];
        }

        // Journals the Bank module has tied to a bank line are on the bank by definition.
        $tied = BankLineMatch::whereNull('reversed_at')->whereNotNull('journal_entry_id')->pluck('journal_entry_id')->all();

        foreach (BankLine::legacy()->whereNull('match_type')->get() as $line) {
            $this->flag('bank', 'bank_unmatched', Discrepancy::MEDIUM,
                sprintf('Bank movement of %s on %s (%s) matches nothing in the system.', $line->amount, $line->booked_on->format('d M Y'), mb_substr(trim($line->reference.' '.$line->description), 0, 80) ?: 'no description'),
                ['subject' => "bank:{$line->id}", 'period' => $line->booked_on->format('Y-m'), 'link' => route('reconciliation.imports.show', $line->statement_import_id, false)]);
        }

        // Only judge what the imported statements cover, leaving a few days for a transfer to clear.
        $from = BankLine::legacy()->min('booked_on');
        $to = CarbonImmutable::parse(BankLine::legacy()->max('booked_on'));
        $matched = fn (string $type) => BankLine::legacy()->where('match_type', $type)->pluck('match_id')->all();

        $payouts = Payout::where('status', 'recorded')->whereBetween('paid_on', [$from, $to->subDays(BankMatcher::PAYMENT_DAYS)->toDateString().' 23:59:59'])
            ->whereNotIn('id', $matched('landlord_payout'))
            ->whereNotIn('pair_id', JournalEntry::whereIn('id', $tied)->whereNotNull('pair_id')->pluck('pair_id'))->with('landlord')->get();

        foreach ($payouts as $payout) {
            $this->flag('bank', 'payout_not_in_bank', Discrepancy::HIGH,
                "Payout {$payout->ref} of {$payout->amount} to {$payout->landlord->code} on {$payout->paid_on->format('d M Y')} is not on the bank statement.",
                ['subject' => "payout:{$payout->id}", 'landlord_id' => $payout->landlord_id, 'period' => $payout->paid_on->format('Y-m'), 'link' => route('payouts.index', [], false)]);
        }

        $batches = BankLine::legacy()->where('match_type', 'channel_batch')->pluck('match_ref')->all();
        $viaLines = ChannelPayoutLine::whereNotNull('journal_entry_id')
            ->where(fn ($q) => $q->whereIn('id', $matched('channel_payout'))->orWhereIn('payout_reference', $batches))->pluck('journal_entry_id')->all();

        $receipts = JournalEntry::standing()->posted()->where('book', Account::GALA)->where('stage', 'S4')
            ->whereBetween('entry_date', [$from, $to->subDays(BankMatcher::CHANNEL_DAYS)->toDateString().' 23:59:59'])
            ->whereNotIn('id', array_merge($matched('ledger_receipt'), $viaLines, $tied))->with('reservation')->get();

        foreach ($receipts as $entry) {
            $this->flag('bank', 'receipt_not_in_bank', Discrepancy::MEDIUM,
                "{$entry->ref}: the channel payout recorded on {$entry->entry_date->format('d M Y')} is not on the bank statement.",
                ['reservation' => $entry->reservation, 'subject' => "entry:{$entry->id}", 'period' => $entry->entry_date->format('Y-m'), 'link' => route('ledger.entry', $entry->id, false)]);
        }

        return ['checked' => BankLine::legacy()->count() + $module];
    }

    /**
     * The Bank module's side of the check: lines left unexplained, money that has not arrived, payouts
     * recorded that the statements do not show, and statements that were never uploaded.
     */
    private function checkBankModule(): int
    {
        if (! BankAccount::exists()) {
            return 0;
        }
        app(ExpectedMovements::class)->sync();
        $cycles = app(BankCycles::class);

        foreach (BankLine::whereNotNull('bank_account_id')->where('status', '!=', 'matched')->where('created_at', '<', now()->subDays(2))->with('account')->get() as $line) {
            $this->flag('bank', 'bank_unmatched', Discrepancy::MEDIUM,
                sprintf('%s: bank movement of %s on %s (%s) has not been matched or explained.', $line->account->name, $line->amount, $line->booked_on->format('d M Y'), mb_substr($line->narrative(), 0, 80) ?: 'no description'),
                ['subject' => "bank:{$line->id}", 'period' => $line->booked_on->format('Y-m'), 'link' => route('bank.review', ['queue' => 'all', 'line' => $line->id], false)]);
        }

        foreach (ExpectedMovement::where('status', ExpectedMovement::OVERDUE)->with(['reservation', 'channel'])->get() as $m) {
            if ($m->direction === 'in') {
                $this->flag('bank', 'missing_money', Discrepancy::MEDIUM,
                    sprintf('%s of %s expected on %s has not reached the bank and has not been recorded as cash or crypto.', $m->description, Money::decimal(Money::fils($m->bankAmount()) - Money::fils($m->matched_amount)), $m->expected_date->format('d M Y')),
                    ['reservation' => $m->reservation, 'subject' => "expected:{$m->id}", 'landlord_id' => $m->landlord_id, 'period' => $m->expected_date->format('Y-m'), 'link' => route('bank.missing', [], false)]);
            } elseif ($m->source === 'owner_payout' && $m->journal_entry_id
                && BankLine::whereNotNull('bank_account_id')->whereDate('booked_on', '>=', $m->expected_date->toDateString())->whereHas('account', fn ($q) => $q->whereIn('type', [BankAccount::CLIENT_MONEY, BankAccount::COMBINED]))->exists()) {
                $this->flag('bank', 'payout_not_in_bank', Discrepancy::HIGH,
                    "{$m->description}, recorded on {$m->expected_date->format('d M Y')}, is not on the bank statement.",
                    ['subject' => "expected:{$m->id}", 'landlord_id' => $m->landlord_id, 'period' => $m->expected_date->format('Y-m'), 'link' => route('bank.expected', [], false)]);
            }
        }

        foreach ($cycles->due()->where('overdue', true) as $cycle) {
            $this->flag('bank', 'bank_cycle_overdue', Discrepancy::MEDIUM,
                "{$cycle->account->name} {$cycle->label()}: no statement uploaded {$cycle->days_late} days after the cycle ended.",
                ['subject' => "cycle:{$cycle->id}", 'period' => $cycle->period, 'link' => route('bank.cycles.show', $cycle->id, false)]);
        }

        return BankLine::whereNotNull('bank_account_id')->count() + ExpectedMovement::count();
    }

    // ---- 5. Serial audit ----------------------------------------------------------------------

    /** No gaps, duplicates or out-of-order dates; every PDF and hash chain intact; invoices and reservations pair up. */
    private function checkSerials(): array
    {
        $result = $this->verifier->verify();

        foreach ($result['problems'] as $problem) {
            $this->flag('serials', 'serial_problem', Discrepancy::HIGH, $problem, ['subject' => mb_substr($problem, 0, 160), 'link' => route('documents.index', [], false)]);
        }

        $previous = [];
        foreach (Document::tax()->orderBy('series')->orderBy('number')->get(['id', 'series', 'serial', 'issue_date']) as $document) {
            $last = $previous[$document->series] ?? null;
            if ($last && $document->issue_date->format('Y-m-d') < $last->issue_date->format('Y-m-d')) {
                $this->flag('serials', 'serial_date_order', Discrepancy::HIGH,
                    "{$document->serial} is dated {$document->issue_date->format('d M Y')}, before {$last->serial} ({$last->issue_date->format('d M Y')}) which comes earlier in the series.",
                    ['subject' => $document->serial, 'period' => $document->issue_date->format('Y-m'), 'link' => route('documents.show', $document->id, false)]);
            }
            $previous[$document->series] = $document;
        }

        $issuedFrom = Document::tax()->whereNotNull('pro_forma_id')->pluck('pro_forma_id');
        $orphans = Document::whereIn('type', [DocumentType::ProFormaGuest, DocumentType::ProFormaFee])->where('status', Document::CONVERTED)->whereNotIn('id', $issuedFrom)->with('reservation')->get();

        foreach ($orphans as $proForma) {
            $this->flag('serials', 'converted_without_invoice', Discrepancy::HIGH, "Pro forma {$proForma->serial} is marked converted but no tax invoice was issued from it.",
                ['reservation' => $proForma->reservation, 'subject' => $proForma->serial, 'link' => route('documents.show', $proForma->id, false)]);
        }

        foreach (Document::tax()->where(fn ($q) => $q->whereNull('reservation_id')->orWhereDoesntHave('reservation'))->get() as $document) {
            $this->flag('serials', 'invoice_without_reservation', Discrepancy::HIGH, "{$document->serial} is not linked to a reservation.",
                ['subject' => $document->serial, 'landlord_id' => $document->landlord_id, 'period' => $document->issue_date->format('Y-m'), 'link' => route('documents.show', $document->id, false)]);
        }

        return ['checked' => $result['documents'], 'note' => "{$result['series']} series"];
    }

    // ---- 6. Ledger integrity ------------------------------------------------------------------

    /** Every journal balances, every entity's trial balance balances, client money equals the landlords' balances. */
    private function checkLedger(): array
    {
        foreach ($this->reports->integrityProblems() as $problem) {
            $this->flag('ledger', 'ledger_problem', Discrepancy::HIGH, $problem, ['subject' => mb_substr($problem, 0, 160), 'link' => route('ledger.index', [], false)]);
        }

        $tb = $this->reports->trialBalance(Account::GALA);
        if ($tb['debit'] !== $tb['credit']) {
            $this->flag('ledger', 'ledger_problem', Discrepancy::HIGH, "Gala Guests' trial balance does not balance: debits {$tb['debit']}, credits {$tb['credit']}.", ['subject' => 'tb:gala']);
        }

        $landlords = Landlord::all();
        $held = 0;

        foreach ($landlords as $landlord) {
            $tb = $this->reports->trialBalance(Account::LANDLORD, $landlord->id);
            if ($tb['debit'] !== $tb['credit']) {
                $this->flag('ledger', 'ledger_problem', Discrepancy::HIGH, "{$landlord->code}'s trial balance does not balance: debits {$tb['debit']}, credits {$tb['credit']}.",
                    ['subject' => "tb:{$landlord->id}", 'landlord_id' => $landlord->id, 'link' => route('ledger.landlord', $landlord->id, false)]);
            }

            $mirror = $this->reports->mirror($landlord);
            $held += $this->reports->clientMoney($landlord);
            if (! $mirror['ok']) {
                $this->flag('ledger', 'mirror_broken', Discrepancy::HIGH,
                    "{$landlord->code}: Gala Guests holds {$mirror['client_money']} for this landlord but the landlord's ledger says {$mirror['due_from_gala']}.",
                    ['subject' => "landlord:{$landlord->id}", 'landlord_id' => $landlord->id, 'details' => $mirror, 'link' => route('ledger.landlord', $landlord->id, false)]);
            }
        }

        // Client money liability in Gala's books = the sum of what is held for each landlord.
        $liability = -$this->reports->balance(Account::GALA, Account::CLIENT_MONEY);
        if ($liability !== $held) {
            $this->flag('ledger', 'ledger_problem', Discrepancy::HIGH,
                'Client money in Gala Guests\' books ('.Money::decimal($liability).') is not the sum of the landlords\' balances ('.Money::decimal($held).').', ['subject' => 'client-money-total']);
        }

        return ['checked' => JournalEntry::posted()->count(), 'note' => $landlords->count().' landlords'];
    }

    // ---- 7. VAT tie-out -----------------------------------------------------------------------

    /** Each quarter's VAT201 figures equal the VAT accounts in the ledger. */
    private function checkVat(): array
    {
        $first = collect([
            Document::whereIn('type', [DocumentType::TaxInvoiceFee, DocumentType::CreditNoteFee])->min('issue_date'),
            CompanyExpense::whereNotNull('posted_on')->min('posted_on'),
        ])->filter()->min();

        if ($first === null) {
            return ['checked' => 0, 'note' => 'Nothing to report yet.'];
        }

        $period = $this->vat->periodFor(substr((string) $first, 0, 10));
        $last = $this->vat->periodFor();
        $checked = 0;

        while (true) {
            $return = $this->vat->build($period);
            $checked++;

            foreach ($return['tie_out'] as $tie) {
                if (! $tie['ok']) {
                    $this->flag('vat', 'vat_tie_out', Discrepancy::HIGH,
                        "VAT return {$period}: \"{$tie['label']}\" fails".($tie['return'] !== null ? " (return {$tie['return']}, ledger {$tie['ledger']})." : ': '.mb_substr(implode('; ', $tie['problems']), 0, 150).'.'),
                        ['subject' => "gala:{$period}:{$tie['key']}", 'period' => substr($return['to'], 0, 7), 'details' => $tie, 'link' => route('vat.gala', $period, false)]);
                }
            }

            if ($period === $last) {
                break;
            }
            $period = $this->vat->periodFor(CarbonImmutable::parse($return['to'], 'UTC')->addDay());
        }

        return ['checked' => $checked, 'note' => $checked === 1 ? '1 quarter' : "{$checked} quarters"];
    }

    // ---- 8. Statement tie-out -----------------------------------------------------------------

    /** For every landlord-month: statement = sub-ledger = payouts + closing balance. */
    private function checkStatements(): array
    {
        $checked = 0;
        $current = Dubai::today()->format('Y-m');

        foreach (Landlord::all() as $landlord) {
            $first = JournalEntry::posted()->where('book', Account::LANDLORD)->where('landlord_id', $landlord->id)->min('entry_date');
            if ($first === null) {
                continue;
            }

            for ($month = CarbonImmutable::parse(substr((string) $first, 0, 7).'-01', 'UTC'); $month->format('Y-m') <= $current; $month = $month->addMonth()) {
                $period = $month->format('Y-m');
                $checked++;
                $context = ['subject' => "{$landlord->id}:{$period}", 'landlord_id' => $landlord->id, 'period' => $period, 'link' => route('statements.show', [$landlord->id, $period], false)];

                try {
                    $statement = $this->statements->build($landlord, $period);
                } catch (LogicException $e) {
                    $this->flag('statements', 'statement_tie_out', Discrepancy::HIGH, "{$landlord->code} {$period}: ".$e->getMessage(), $context);

                    continue;
                }

                $end = $month->endOfMonth()->toDateString();
                $closing = Money::fils($statement['closing']);
                if ($closing !== $this->reports->dueFromGala($landlord, $end) || $closing !== $this->reports->clientMoney($landlord, $end)) {
                    $this->flag('statements', 'statement_tie_out', Discrepancy::HIGH,
                        "{$landlord->code} {$period}: the statement closes at {$statement['closing']} but the ledgers do not agree with it.", $context);
                }
            }
        }

        foreach (Statement::whereIn('status', [Statement::FINAL, Statement::LOCKED])->with('landlord')->get() as $statement) {
            if (! $this->statements->matchesLedger($statement)) {
                $this->flag('statements', 'statement_stale', $statement->status === Statement::LOCKED ? Discrepancy::HIGH : Discrepancy::MEDIUM,
                    "{$statement->number} was finalised, and the ledger for that month has changed since.",
                    ['subject' => $statement->number, 'landlord_id' => $statement->landlord_id, 'period' => $statement->period, 'link' => route('statements.show', [$statement->landlord_id, $statement->period], false)]);
            }
        }

        return ['checked' => $checked, 'note' => 'landlord-months'];
    }

    // ---- Helpers ------------------------------------------------------------------------------

    /**
     * What each reservation's channel owes according to the ledger: the standing date-of-supply entry.
     *
     * @return array<int, array{expected: int, ref: string}>
     */
    private function supplyEntries(): array
    {
        $receivable = Account::of(Account::GALA, '1100')->id;
        $out = [];

        foreach (JournalEntry::standing()->posted()->where('book', Account::GALA)->where('stage', 'S2')->whereNotNull('reservation_id')->with('lines')->get() as $entry) {
            $out[$entry->reservation_id] = [
                'expected' => (int) $entry->lines->where('account_id', $receivable)->sum(fn ($l) => Money::fils($l->debit) - Money::fils($l->credit)),
                'ref' => $entry->ref,
            ];
        }

        return $out;
    }

    private function flag(string $check, string $type, string $severity, string $summary, array $options = []): void
    {
        // The books start on the first bank statement (1 Oct 2026): what belongs before it is out of scope,
        // so it is not raised (and anything raised earlier clears on this run).
        $period = $options['period'] ?? (($stay = $options['reservation'] ?? null) ? ($stay->check_out ?? $stay->check_in)?->format('Y-m') : null);
        if ($this->booksStart !== null && $period !== null && $period < $this->booksStart) {
            return;
        }

        $before = Discrepancy::count();
        $discrepancy = $this->discrepancies->flag($check, $type, $severity, $summary, $options);

        if ($discrepancy) {
            $this->flagged[$check][] = $discrepancy->id;
            $this->raised += Discrepancy::count() - $before;
        }
    }

    /** Close what this check raised earlier and no longer finds. */
    private function settle(string $check): int
    {
        return Discrepancy::active()->where('check_code', $check)->whereIn('type', self::OWNED[$check])->whereNotIn('id', $this->flagged[$check])->get()
            ->each(fn (Discrepancy $d) => $d->update([
                'status' => DiscrepancyStatus::Resolved, 'resolved_at' => now(),
                'resolution_note' => 'Cleared automatically: the check passed on '.Dubai::today()->format('d M Y').'.',
            ]))->count();
    }
}
