<?php

namespace App\Services\Statements;

use App\Enums\BreakdownCode;
use App\Enums\DiscrepancyStatus;
use App\Enums\DocumentType;
use App\Enums\ReservationStatus;
use App\Models\Account;
use App\Models\Discrepancy;
use App\Models\Document;
use App\Models\JournalEntry;
use App\Models\Property;
use App\Models\PropertyStatement;
use App\Models\Reservation;
use App\Models\User;
use App\Services\DiscrepancyService;
use App\Services\Documents\DocumentPdf;
use App\Services\Hostaway\HostawayClient;
use App\Services\Hostaway\HostawaySync;
use App\Support\Dubai;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Monthly owner statement per property, calendar month (1st to the last day).
 *
 * [RULE] Every reservation whose stay touches the month is listed, cancelled ones included, with its full
 * figures and the share that falls in the month pro rata by night (check-out night not counted). Nights
 * after the month are carried forward into "still to come", together with stays booked by month end that
 * start later. Figures come from the reservation's latest Hostaway breakdown (re-pulled before the
 * statement is generated) and the management fee from its fee document (tax invoice, else pro forma).
 *
 * [RULE] Owner share = rental revenue + guest VAT − OTA charges − management fee (incl. VAT). Gala keeps the
 * cleaning fee and passes government fees to DTCM, so neither reaches the owner; both are shown.
 *
 * The owner's account (opening, payouts, closing) is the landlord-level statement for the same month, so a
 * property statement always links back to its owner. Owner expenses and extras (Hostaway "Expenses &
 * Extras", or entered on the Owner expenses tab) are allocated to the statement only: net to owner = owner
 * share + extras − expenses. They never reach the ledger, VAT or invoices.
 *
 * All amounts in the built array are decimal strings.
 */
class PropertyStatementService
{
    private const COLUMNS = ['guest_total', 'revenue', 'cleaning', 'govt_fees', 'vat', 'ota_charges', 'management_fee', 'owner_share'];

    /** @var array<string, array> expense pulls already made in this run, by month */
    private array $expensePulls = [];

    private const REVENUE = [BreakdownCode::Accommodation, BreakdownCode::Discount, BreakdownCode::ExtraGuestFee, BreakdownCode::PetFee, BreakdownCode::OtherGuestFee];

    public function __construct(
        private StatementService $owners,
        private HostawaySync $sync,
        private HostawayClient $client,
        private DiscrepancyService $discrepancies,
        private DocumentPdf $pdf,
        private OwnerExpenseService $expenses,
        private OwnerBalance $balances,
    ) {}

    /** The statement for a property-month, from the data as it stands now. */
    public function build(Property $property, string $period, bool $withBalance = true): array
    {
        [$from, $to] = $this->window($period);
        $nextDay = $to->addDay()->toDateString();
        $listingIds = $property->listings()->pluck('hostaway_listing_id')->all();

        $touching = Reservation::whereIn('hostaway_listing_id', $listingIds ?: [0])
            ->where(fn ($q) => $q
                ->where(fn ($q) => $q->where('check_in', '<', $nextDay)->where('check_out', '>', $from->toDateString()))
                ->orWhereBetween('cancelled_on', [$from->toDateString(), $to->toDateString()]))
            ->whereIn('status', [ReservationStatus::Confirmed, ReservationStatus::Cancelled, ReservationStatus::OwnerStay])
            ->with(['lines', 'channel'])->withCount(['snapshots as changed_snapshots_count' => fn ($q) => $q->whereNotNull('changes')])->orderBy('check_in')->orderBy('id')->get();

        $later = Reservation::whereIn('hostaway_listing_id', $listingIds ?: [0])
            ->where('check_in', '>=', $nextDay)->where('status', ReservationStatus::Confirmed)
            ->where(fn ($q) => $q->whereNull('booked_at')->orWhere('booked_at', '<', CarbonImmutable::parse($nextDay, config('gala.timezone'))->utc()))
            ->with(['lines', 'channel'])->orderBy('check_in')->orderBy('id')->get();

        $documents = Document::whereIn('reservation_id', $touching->pluck('id')->merge($later->pluck('id')))->orderBy('id')->get()->groupBy('reservation_id');

        $rows = [];
        $month = array_fill_keys(self::COLUMNS, 0);
        $full = $month;
        $future = [];
        $futureTotals = ['nights' => 0, 'revenue' => 0, 'owner_share' => 0];
        $nightsSold = 0;
        $cancelled = 0;

        foreach ($touching as $reservation) {
            $figures = $this->figures($reservation, $documents[$reservation->id] ?? collect());
            [$before, $in, $after] = $this->nights($reservation, $from, $to);
            $counts = $figures['counts'];

            $share = [];
            foreach (self::COLUMNS as $column) {
                $value = $counts ? $figures['amounts'][$column] : 0;
                $share[$column] = $this->split($value, [$before, $in, $after]);
                $month[$column] += $share[$column][1];
                $full[$column] += $value;
            }

            if ($reservation->status === ReservationStatus::Cancelled) {
                $cancelled++;
            } elseif ($counts) {
                $nightsSold += $in;
            }

            $changes = (int) $reservation->changed_snapshots_count;

            $rows[] = [
                'reservation_id' => $reservation->id,
                'hostaway_reservation_id' => $reservation->hostaway_reservation_id,
                'channel' => $reservation->channel?->name,
                'status' => $reservation->status->value,
                'status_label' => $reservation->status->label(),
                'booked_on' => $reservation->booked_at ? Dubai::format($reservation->booked_at, 'Y-m-d') : null,
                'cancelled_on' => $reservation->cancelled_on?->format('Y-m-d'),
                'check_in' => $reservation->check_in->format('Y-m-d'),
                'check_out' => $reservation->check_out->format('Y-m-d'),
                'nights' => $before + $in + $after,
                'nights_before' => $before,
                'nights_in_month' => $in,
                'nights_after' => $after,
                'modifications' => $changes,
                'counts' => $counts,
                'note' => $figures['note'],
                'invoiced' => $figures['invoiced'],
                'guest_document' => $figures['guest_document'],
                'fee_document' => $figures['fee_document'],
                'full' => $this->decimals($counts ? $figures['amounts'] : array_fill_keys(self::COLUMNS, 0)),
                'hostaway' => $this->decimals($figures['amounts']),
                'month' => $this->decimals(array_map(fn ($s) => $s[1], $share)),
            ];

            if ($counts && $after > 0 && $reservation->status === ReservationStatus::Confirmed) {
                $future[] = $this->futureRow($reservation, $after, $share['revenue'][2], $share['owner_share'][2], 'Nights after month end');
                $futureTotals['nights'] += $after;
                $futureTotals['revenue'] += $share['revenue'][2];
                $futureTotals['owner_share'] += $share['owner_share'][2];
            }
        }

        foreach ($later as $reservation) {
            $figures = $this->figures($reservation, $documents[$reservation->id] ?? collect());
            if (! $figures['counts']) {
                continue;
            }
            $future[] = $this->futureRow($reservation, $reservation->nights ?: 0, $figures['amounts']['revenue'], $figures['amounts']['owner_share'], 'Booked, stay starts later');
            $futureTotals['nights'] += $reservation->nights ?: 0;
            $futureTotals['revenue'] += $figures['amounts']['revenue'];
            $futureTotals['owner_share'] += $figures['amounts']['owner_share'];
        }

        $expenses = $this->expenses->forStatement($property, $from->toDateString(), $to->toDateString());
        $expensesTotal = array_sum(array_column($expenses, 'amount'));

        $days = $from->daysInMonth;
        $landlord = $property->landlord;

        // The owner balance carried between statements (brought forward, adjustments to earlier statements).
        $balance = $withBalance ? $this->balances->forLandlord($landlord, $period, $this) : null;
        $adjustments = $balance ? array_values(array_filter($balance['adjustments'], fn ($a) => $a['property_id'] === $property->id)) : [];
        $adjustmentsTotal = array_sum(array_map(fn ($a) => Money::fils($a['amount']), $adjustments));

        return [
            'schema' => 'gala.property_statement.v1',
            'number' => PropertyStatement::numberFor($property, $period),
            'period' => $period,
            'period_label' => $from->format('F Y'),
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'property' => ['id' => $property->id, 'name' => $property->official_name, 'building' => $property->building, 'unit_no' => $property->unit_no],
            'landlord' => ['id' => $landlord->id, 'code' => $landlord->code, 'legal_name' => $landlord->legal_name, 'vat_registered' => (bool) $landlord->vat_registered, 'trn' => $landlord->trn],
            'fee_agreement' => $property->feeAgreements->first(fn ($a) => $a->coversDate($to->toDateString()))?->summary(),
            'reservations' => $rows,
            'totals' => $this->decimals($month),
            'totals_full' => $this->decimals($full),
            'kpis' => [
                'reservations' => count($rows),
                'cancelled' => $cancelled,
                'nights_sold' => $nightsSold,
                'nights_available' => $days,
                'occupancy' => $days ? round($nightsSold * 100 / $days, 1) : 0,
                'adr' => $nightsSold ? Money::decimal(intdiv($month['revenue'], $nightsSold)) : '0.00',
            ],
            'future' => $future,
            'future_totals' => ['nights' => $futureTotals['nights'], 'revenue' => Money::decimal($futureTotals['revenue']), 'owner_share' => Money::decimal($futureTotals['owner_share'])],
            'posted' => $this->posted($property, $period),
            'owner_account' => $this->ownerAccount($property, $period),
            'expenses' => array_map(fn ($e) => ['amount' => Money::decimal($e['amount'])] + $e, $expenses),
            'expenses_total' => Money::decimal($expensesTotal),
            'net_to_owner' => Money::decimal($month['owner_share'] + $expensesTotal),
            'adjustments' => array_map(fn ($a) => array_diff_key($a, array_flip(['property_id', 'property'])), $adjustments),
            'adjustments_total' => Money::decimal($adjustmentsTotal),
            'net_with_adjustments' => Money::decimal($month['owner_share'] + $expensesTotal + $adjustmentsTotal),
            'owner_balance' => $balance,
        ];
    }

    /** The statement record for a property-month, created as a draft on first use. */
    public function open(Property $property, string $period): PropertyStatement
    {
        $this->ownerBuilds = []; // the ledger may change from here: no shared owner build
        $this->balances->forget();
        $this->window($period);

        return PropertyStatement::firstOrCreate(['property_id' => $property->id, 'period' => $period], [
            'landlord_id' => $property->landlord_id, 'number' => PropertyStatement::numberFor($property, $period), 'status' => PropertyStatement::DRAFT,
        ]);
    }

    /**
     * The reconciliation point: re-pull every Hostaway reservation on the property's listings that touches
     * the month, then compare Hostaway with the books. Differences are listed on the statement and raised
     * as discrepancies.
     */
    public function reconcile(PropertyStatement $statement, string $source = 'sync', ?int $userId = null, bool $pull = true): PropertyStatement
    {
        $this->ownerBuilds = []; // the ledger may change from here: no shared owner build
        $this->balances->forget();
        $property = $statement->property;
        [$from, $to] = $this->window($statement->period);
        $listingIds = $property->listings()->pluck('hostaway_listing_id')->all();
        $result = ['pulled' => false, 'pull_error' => null, 'sync_run_id' => null, 'counts' => [], 'missing_in_hostaway' => [], 'differences' => []];

        if ($pull && $listingIds !== [] && $this->client->isConfigured()) {
            $seen = [];
            $missing = [];
            try {
                $run = $this->sync->listingsWindow($listingIds, $from->toDateString(), $to->toDateString(), $source, $userId, $seen, $missing);
                $result['pulled'] = true;
                $result['sync_run_id'] = $run->id;
                $result['counts'] = array_intersect_key($run->counts ?? [], array_flip(['fetched', 'created', 'updated', 'unchanged']));
                $result['missing_in_hostaway'] = $missing;
            } catch (Throwable $e) {
                $result['pull_error'] = mb_substr($e->getMessage(), 0, 300);
            }
        } elseif ($pull) {
            $result['pull_error'] = $listingIds === [] ? 'No Hostaway listing is mapped to this property.' : 'Hostaway is not configured.';
        }

        // Owner expenses and extras from Hostaway "Expenses & Extras" for the month.
        if ($pull && $this->client->isConfigured()) {
            try {
                // One pull per month per run, however many properties are generated.
                $key = $from->toDateString();
                $result['expenses'] = $this->expensePulls[$key] ??= $this->expenses->pull($from->toDateString(), $to->toDateString());
            } catch (Throwable $e) {
                $result['expenses_error'] = mb_substr($e->getMessage(), 0, 300);
            }
        }

        $data = $this->build($property, $statement->period);
        $result['differences'] = $this->differences($property, $data, $result['missing_in_hostaway']);

        foreach ($result['differences'] as $difference) {
            $this->discrepancies->flag('statements', 'property_statement_difference', Discrepancy::MEDIUM,
                "{$statement->number}: {$difference['summary']}", [
                    'reservation' => isset($difference['reservation_id']) ? Reservation::find($difference['reservation_id']) : null,
                    'subject' => $statement->number.':'.$difference['code'],
                    'landlord_id' => $property->landlord_id,
                    'period' => $statement->period,
                    'link' => route('property-statements.show', [$property, $statement->period], false),
                    'details' => $difference,
                ]);
        }

        // A difference found last time and gone now is closed, saying so.
        $current = array_map(fn ($d) => $statement->number.':'.$d['code'], $result['differences']);
        Discrepancy::active()->where('type', 'property_statement_difference')->where('subject', 'like', $statement->number.':%')
            ->whereNotIn('subject', $current ?: [''])->get()
            ->each(fn (Discrepancy $d) => $d->update(['status' => DiscrepancyStatus::Resolved, 'resolution_note' => 'Gone at the next Hostaway re-pull for '.$statement->number, 'resolved_at' => now()]));

        $statement->update([
            'reconciliation' => $result, 'reconciled_at' => now(), 'differences' => count($result['differences']),
            'owner_share' => $data['totals']['owner_share'], 'future_owner_share' => $data['future_totals']['owner_share'],
        ]);

        return $statement->fresh();
    }

    /**
     * Month-end run for one property: open, re-pull and compare, then finalise when the month has ended,
     * Hostaway answered and nothing differs. Otherwise it stays a draft with its differences listed.
     */
    public function generate(Property $property, string $period, string $source = 'scheduler', ?User $by = null, bool $pull = true): PropertyStatement
    {
        $this->ownerBuilds = []; // the ledger may change from here: no shared owner build
        $this->balances->forget();
        $statement = $this->open($property, $period);

        if ($statement->status === PropertyStatement::FINAL) {
            return $statement;
        }

        $statement = $this->reconcile($statement, $source, $by?->id, $pull);
        $clean = $statement->differences === 0 && ($statement->reconciliation['pulled'] ?? false);

        if ($clean && $this->ended($period)) {
            $statement = $this->finalise($statement, $by, $source);
        }

        return $statement;
    }

    /** Draft → final: figures frozen, hashed, PDF stored. Only once the month has ended (Dubai time). */
    public function finalise(PropertyStatement $statement, ?User $by, string $source = 'user'): PropertyStatement
    {
        $this->ownerBuilds = []; // the ledger may change from here: no shared owner build
        $this->balances->forget();
        return DB::transaction(function () use ($statement, $by, $source) {
            $statement = PropertyStatement::whereKey($statement->id)->lockForUpdate()->firstOrFail();

            if ($statement->status !== PropertyStatement::DRAFT) {
                throw ValidationException::withMessages(['statement' => "{$statement->number} is already {$statement->status}."]);
            }
            if (! $this->ended($statement->period)) {
                throw ValidationException::withMessages(['statement' => 'A statement can be finalised once its month has ended (Dubai time).']);
            }

            $data = $this->build($statement->property, $statement->period) + [
                'reconciliation' => $statement->reconciliation, 'reconciled_at' => $statement->reconciled_at?->toIso8601String(),
                'finalised_on' => Dubai::today()->toDateString(),
            ];
            $payload = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $hash = hash('sha256', $payload);

            $path = "statements/{$statement->number}-".substr($hash, 0, 12).'.pdf';
            Storage::disk('documents')->put($path, $this->pdf->renderHtml(view('property-statements.pdf', ['s' => $data, 'hash' => $hash])->render()));

            $statement->update([
                'status' => PropertyStatement::FINAL, 'payload' => $payload, 'content_hash' => $hash, 'pdf_path' => $path,
                'owner_share' => $data['totals']['owner_share'], 'future_owner_share' => $data['future_totals']['owner_share'],
                'finalised_at' => now(), 'finalised_by' => $by?->id, 'finalised_source' => $source,
            ]);

            return $statement;
        });
    }

    /** Final → draft, with a reason (for instance a late Hostaway change). The old PDF is kept. */
    public function reopen(PropertyStatement $statement, ?string $reason): PropertyStatement
    {
        $this->ownerBuilds = []; // the ledger may change from here: no shared owner build
        $this->balances->forget();
        if (blank($reason)) {
            throw ValidationException::withMessages(['reason' => 'Say why the statement is being reopened.']);
        }
        if ($statement->status !== PropertyStatement::FINAL) {
            throw ValidationException::withMessages(['reason' => 'Only a final statement can be reopened.']);
        }

        $statement->update(['status' => PropertyStatement::DRAFT, 'payload' => null, 'content_hash' => null, 'finalised_at' => null, 'finalised_by' => null, 'finalised_source' => null]);

        return $statement;
    }

    /** Properties that need a statement for the month: active ones, plus any with a stay touching it. */
    public function propertiesFor(string $period): Collection
    {
        [$from, $to] = $this->window($period);
        $withStays = Reservation::where('check_in', '<=', $to->toDateString())->where('check_out', '>', $from->toDateString())
            ->select('hostaway_listing_id');

        return Property::with(['landlord', 'listings', 'feeAgreements'])
            ->where(fn ($q) => $q->where('status', 'active')
                ->orWhereHas('listings', fn ($l) => $l->whereIn('hostaway_listing_id', $withStays)))
            ->orderBy('official_name')->get();
    }

    /**
     * Each reservation's and owner expense's share of the net to owner, month by month from $fromPeriod to
     * $toPeriod, exactly as each month's statement computes it (same reservations, same pro rata split).
     *
     * @return array<string, array{meta: array, months: array<string, int>}> keyed "r:<id>" / "e:<id>", fils
     */
    public function monthlyShares(Property $property, string $fromPeriod, string $toPeriod): array
    {
        [$start] = $this->window($fromPeriod);
        [, $end] = $this->window($toPeriod);
        $listingIds = $property->listings()->pluck('hostaway_listing_id')->all();
        $out = [];

        if ($toPeriod < $fromPeriod) {
            return $out;
        }

        $reservations = Reservation::whereIn('hostaway_listing_id', $listingIds ?: [0])
            ->where(fn ($q) => $q
                ->where(fn ($q) => $q->where('check_in', '<', $end->addDay()->toDateString())->where('check_out', '>', $start->toDateString()))
                ->orWhereBetween('cancelled_on', [$start->toDateString(), $end->toDateString()]))
            ->whereIn('status', [ReservationStatus::Confirmed, ReservationStatus::Cancelled, ReservationStatus::OwnerStay])
            ->with('lines')->orderBy('check_in')->orderBy('id')->get();
        $documents = Document::whereIn('reservation_id', $reservations->pluck('id'))->orderBy('id')->get()->groupBy('reservation_id');

        foreach ($reservations as $reservation) {
            $figures = $this->figures($reservation, $documents[$reservation->id] ?? collect());
            $months = [];
            for ($m = $start; $m <= $end; $m = $m->addMonthNoOverflow()) {
                $mFrom = $m->startOfMonth();
                $mTo = $mFrom->endOfMonth()->startOfDay();
                $touches = ($reservation->check_in->toDateString() < $mTo->addDay()->toDateString() && $reservation->check_out->toDateString() > $mFrom->toDateString())
                    || ($reservation->cancelled_on && $reservation->cancelled_on->toDateString() >= $mFrom->toDateString() && $reservation->cancelled_on->toDateString() <= $mTo->toDateString());
                if (! $touches || ! $figures['counts']) {
                    continue;
                }
                $months[$mFrom->format('Y-m')] = $this->split($figures['amounts']['owner_share'], $this->nights($reservation, $mFrom, $mTo))[1];
            }
            $out['r:'.$reservation->id] = [
                'meta' => ['label' => 'Reservation '.$reservation->hostaway_reservation_id.' ('.$reservation->check_in->format('d M').' to '.$reservation->check_out->format('d M Y').')',
                    'hostaway_reservation_id' => $reservation->hostaway_reservation_id, 'status' => $reservation->status->value],
                'months' => $months,
            ];
        }

        foreach ($this->expenses->forStatement($property, $start->toDateString(), $end->toDateString()) as $e) {
            $out['e:'.$e['id']] = [
                'meta' => ['label' => $e['concept'].' ('.$e['date'].')', 'kind' => 'expense'],
                'months' => [substr($e['date'], 0, 7) => $e['amount']],
            ];
        }

        return $out;
    }

    public function ended(string $period): bool
    {
        return $period < Dubai::today()->format('Y-m');
    }

    // ------------------------------------------------------------------------------------------

    /** @return array{0: CarbonImmutable, 1: CarbonImmutable} */
    private function window(string $period): array
    {
        if (! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $period)) {
            throw ValidationException::withMessages(['period' => 'Period must be a month in YYYY-MM format.']);
        }
        $from = CarbonImmutable::parse($period.'-01');

        return [$from, $from->endOfMonth()->startOfDay()];
    }

    /** Nights before, in and after the month. The check-out night is not a night stayed. */
    private function nights(Reservation $reservation, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $in = $reservation->check_in->toImmutable()->startOfDay();
        $out = $reservation->check_out->toImmutable()->startOfDay();
        $end = $to->addDay();
        $total = max(0, (int) $in->diffInDays($out));

        $before = max(0, (int) $in->diffInDays(min($out, $from), false));
        $after = max(0, (int) max($in, $end)->diffInDays($out, false));

        return [$before, max(0, $total - $before - $after), $after];
    }

    /** Split an amount by nights so the parts add back to it exactly. */
    private function split(int $fils, array $weights): array
    {
        if (array_sum($weights) === 0) {
            return [0, $fils, 0];
        }
        $parts = Money::allocate(abs($fils), $weights);

        return $fils < 0 ? array_map(fn ($p) => -$p, $parts) : $parts;
    }

    /** Full figures for one reservation in fils, and whether it reaches the owner's account. */
    private function figures(Reservation $reservation, Collection $docs): array
    {
        $sum = fn (BreakdownCode ...$codes) => (int) $reservation->lines->filter(fn ($l) => in_array($l->code, $codes, true))->sum(fn ($l) => Money::fils($l->amount));

        $live = fn (DocumentType $type) => $docs->last(fn (Document $d) => $d->type === $type && $d->status === Document::ISSUED
            && ! $docs->contains(fn (Document $c) => $c->credits_document_id === $d->id));
        $current = fn (DocumentType $type) => $docs->last(fn (Document $d) => $d->type === $type && $d->status === Document::CURRENT);

        $guest = $live(DocumentType::TaxInvoiceGuest) ?? $current(DocumentType::ProFormaGuest);
        $fee = $live(DocumentType::TaxInvoiceFee) ?? $current(DocumentType::ProFormaFee);

        $amounts = [
            'revenue' => $sum(...self::REVENUE),
            'cleaning' => $sum(BreakdownCode::CleaningFee),
            'govt_fees' => $sum(BreakdownCode::TourismDirham, BreakdownCode::MunicipalityFee),
            'vat' => $sum(BreakdownCode::VatCollected),
            'ota_charges' => abs($sum(BreakdownCode::OtaHostCommission, BreakdownCode::OtaPaymentProcessing, BreakdownCode::OtaResolution, BreakdownCode::AgentCommission)),
            'management_fee' => $fee ? Money::fils($fee->gross) : 0,
        ];
        $amounts['guest_total'] = $amounts['revenue'] + $amounts['cleaning'] + $amounts['govt_fees'] + $amounts['vat'];
        $amounts['owner_share'] = $amounts['revenue'] + $amounts['vat'] - $amounts['ota_charges'] - $amounts['management_fee'];

        $note = match (true) {
            $guest !== null => null,
            $reservation->status === ReservationStatus::Cancelled => 'Cancelled: nothing due to the owner',
            $reservation->status === ReservationStatus::OwnerStay => 'Owner stay',
            default => 'Not in the books yet (no invoice or pro forma)',
        };

        return [
            'counts' => $guest !== null,
            'amounts' => array_merge(array_fill_keys(self::COLUMNS, 0), $amounts),
            'note' => $note,
            'invoiced' => $guest?->type === DocumentType::TaxInvoiceGuest,
            'guest_document' => $guest?->serial,
            'fee_document' => $fee?->serial,
            'guest_document_gross' => $guest ? Money::fils($guest->gross) : null,
        ];
    }

    private function futureRow(Reservation $reservation, int $nights, int $revenue, int $ownerShare, string $basis): array
    {
        return [
            'reservation_id' => $reservation->id,
            'hostaway_reservation_id' => $reservation->hostaway_reservation_id,
            'channel' => $reservation->channel?->name,
            'check_in' => $reservation->check_in->format('Y-m-d'),
            'check_out' => $reservation->check_out->format('Y-m-d'),
            'nights' => $nights,
            'basis' => $basis,
            'revenue' => Money::decimal($revenue),
            'owner_share' => Money::decimal($ownerShare),
        ];
    }

    /** What the landlord's ledger shows for this property in the month (date-of-supply basis). */
    /** @var array<string, array|Throwable> One owner statement build per landlord and month, shared by all their properties. */
    private array $ownerBuilds = [];

    private function ownerBuild(Property $property, string $period): array
    {
        $key = $property->landlord_id.'|'.$period;
        if (! array_key_exists($key, $this->ownerBuilds)) {
            try {
                $this->ownerBuilds[$key] = $this->owners->build($property->landlord, $period);
            } catch (Throwable $e) {
                $this->ownerBuilds[$key] = $e;
            }
        }
        if ($this->ownerBuilds[$key] instanceof Throwable) {
            throw $this->ownerBuilds[$key];
        }

        return $this->ownerBuilds[$key];
    }

    private function posted(Property $property, string $period): ?array
    {
        try {
            $owner = $this->ownerBuild($property, $period);
        } catch (Throwable) {
            return null;
        }

        foreach ($owner['properties'] as $group) {
            if ($group['property_id'] === $property->id) {
                return ['reservations' => count($group['reservations'])] + $group['totals'];
            }
        }

        return ['reservations' => 0, 'owner_share' => '0.00'];
    }

    /** The owner's account for the month, across all their properties. */
    private function ownerAccount(Property $property, string $period): ?array
    {
        try {
            $owner = $this->ownerBuild($property, $period);
        } catch (Throwable $e) {
            return ['error' => 'The owner statement for this month does not tie to the ledger: '.mb_substr($e->getMessage(), 0, 200)];
        }

        return [
            'opening' => $owner['opening'], 'owner_share' => $owner['totals']['owner_share'], 'adjustments' => $owner['adjustments_total'],
            'paid_out' => $owner['paid_out'], 'closing' => $owner['closing'], 'properties' => count($owner['properties']),
            'payouts' => array_map(fn ($p) => ['date' => $p['date'], 'amount' => $p['amount'], 'bank_reference' => $p['bank_reference']], $owner['payouts']),
        ];
    }

    /** Hostaway (as just re-pulled) against the books, reservation by reservation. */
    private function differences(Property $property, array $data, array $missing): array
    {
        $out = [];
        foreach ($missing as $id) {
            $reservation = Reservation::where('hostaway_reservation_id', $id)->first();
            $out[] = ['code' => "missing:{$id}", 'reservation_id' => $reservation?->id, 'hostaway_reservation_id' => $id,
                'summary' => "Reservation {$id} is in the books but Hostaway no longer returns it."];
        }

        $ids = array_column($data['reservations'], 'reservation_id');
        $docs = Document::whereIn('reservation_id', $ids ?: [0])->orderBy('id')->get()->groupBy('reservation_id');
        $reservations = Reservation::whereIn('id', $ids ?: [0])->with('lines')->get()->keyBy('id');

        foreach ($data['reservations'] as $row) {
            $reservation = $reservations[$row['reservation_id']];
            $figures = $this->figures($reservation, $docs[$reservation->id] ?? collect());
            $id = $row['hostaway_reservation_id'];

            if ($row['status'] === ReservationStatus::Confirmed->value && ! $row['counts'] && $row['check_in'] <= Dubai::today()->toDateString()) {
                $out[] = ['code' => "not_in_books:{$id}", 'reservation_id' => $reservation->id, 'hostaway_reservation_id' => $id,
                    'summary' => "Confirmed stay {$id} has no invoice or pro forma, so it is not in the owner's books."];

                continue;
            }

            if (! $row['counts']) {
                continue;
            }

            $hostaway = $figures['amounts']['guest_total'];
            if ($figures['guest_document_gross'] !== null && abs($figures['guest_document_gross'] - $hostaway) > 1) {
                $out[] = ['code' => "amount:{$id}", 'reservation_id' => $reservation->id, 'hostaway_reservation_id' => $id,
                    'hostaway' => Money::decimal($hostaway), 'books' => Money::decimal($figures['guest_document_gross']),
                    'summary' => "{$id}: Hostaway now shows ".Money::decimal($hostaway).' but '.($figures['guest_document'] ?? 'the document').' says '.Money::decimal($figures['guest_document_gross']).'.'];
            }

            // Once the date of supply has been posted, the owner's ledger revenue must equal Hostaway's.
            $posted = JournalEntry::posted()->where('book', Account::LANDLORD)->where('reservation_id', $reservation->id)->with('lines.account')->get();
            if ($posted->isNotEmpty()) {
                $ledgerRevenue = (int) $posted->flatMap->lines->filter(fn ($l) => in_array($l->account->code, ['4500', '4520'], true))
                    ->sum(fn ($l) => Money::fils($l->credit) - Money::fils($l->debit));
                if ($ledgerRevenue !== 0 && abs($ledgerRevenue - $figures['amounts']['revenue']) > 1) {
                    $out[] = ['code' => "ledger:{$id}", 'reservation_id' => $reservation->id, 'hostaway_reservation_id' => $id,
                        'hostaway' => Money::decimal($figures['amounts']['revenue']), 'books' => Money::decimal($ledgerRevenue),
                        'summary' => "{$id}: owner's ledger revenue ".Money::decimal($ledgerRevenue).' differs from Hostaway '.Money::decimal($figures['amounts']['revenue']).'.'];
                }
            }
        }

        return $out;
    }

    private function decimals(array $fils): array
    {
        return array_map(fn (int $value) => Money::decimal($value), $fils);
    }
}
