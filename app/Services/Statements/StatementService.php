<?php

namespace App\Services\Statements;

use App\Enums\DocumentType;
use App\Models\Account;
use App\Models\Document;
use App\Models\JournalEntry;
use App\Models\Landlord;
use App\Models\PeriodLock;
use App\Models\Property;
use App\Models\Reservation;
use App\Models\Statement;
use App\Models\User;
use App\Services\Documents\DocumentPdf;
use App\Services\Ledger\JournalPairService;
use App\Services\Ledger\LedgerReports;
use App\Services\PeriodLocks;
use App\Support\Dubai;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use LogicException;

/**
 * Owner statements: one per landlord per calendar month, draft → final → locked.
 *
 * [RULE] A statement is built from the landlord's ledger and nothing else. Every figure is the sum of
 * journal lines dated in the month, so opening + movements = closing equals the ledger exactly; build()
 * refuses to return a statement that does not tie. After Follow-up 5 a statement shows reservations,
 * OTA charges, government fees, the management fee and the owner's share. There are no expenses.
 *
 * All amounts in the built array are decimal strings.
 */
class StatementService
{
    /** Landlord accounts → statement column, with the sign that makes the column positive. */
    private const COLUMNS = [
        '4500' => ['revenue', -1], '4510' => ['revenue', -1], '4520' => ['revenue', -1],
        '2610' => ['vat_collected', -1], '2600' => ['vat_collected', -1],
        '5500' => ['ota_charges', 1], '5510' => ['ota_charges', 1], '5520' => ['ota_charges', 1], '5530' => ['ota_charges', 1],
        '5600' => ['management_fee', 1],
        '5610' => ['management_fee_vat', 1], '1600' => ['management_fee_vat', 1],
        '5700' => ['cleaning', 1],
    ];

    private const EMPTY_ROW = [
        'revenue' => 0, 'vat_collected' => 0, 'govt_fees_collected' => 0, 'ota_charges' => 0,
        'management_fee' => 0, 'management_fee_vat' => 0, 'cleaning' => 0, 'govt_fees_transferred' => 0, 'owner_share' => 0,
    ];

    public function __construct(
        private LedgerReports $reports,
        private PayableBalance $payable,
        private JournalPairService $journals,
        private PeriodLocks $locks,
        private DocumentPdf $pdf,
    ) {}

    /** The statement for a landlord-month, straight from the ledger as it stands now. */
    public function build(Landlord $landlord, string $period): array
    {
        if (! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $period)) {
            throw ValidationException::withMessages(['period' => 'Period must be a month in YYYY-MM format.']);
        }

        $from = CarbonImmutable::parse($period.'-01');
        $to = $from->endOfMonth()->toDateString();
        $due = Account::of(Account::LANDLORD, Account::DUE_FROM_GALA)->id;

        $opening = $this->reports->dueFromGala($landlord, $from->subDay()->toDateString());
        $closing = $this->reports->dueFromGala($landlord, $to);

        $entries = JournalEntry::posted()->where('book', Account::LANDLORD)->where('landlord_id', $landlord->id)
            ->whereBetween('entry_date', [$from->toDateString(), $to.' 23:59:59'])
            ->with(['lines.account', 'reverses'])->orderBy('entry_date')->orderBy('id')->get();

        $rows = [];
        $payouts = [];
        $adjustments = [];

        foreach ($entries as $entry) {
            $stage = $entry->reverses?->stage ?? $entry->stage; // a reversal belongs with what it reverses
            $movement = (int) $entry->lines->where('account_id', $due)->sum(fn ($l) => Money::fils($l->debit) - Money::fils($l->credit));

            if ($entry->reservation_id === null) {
                $item = ['ref' => $entry->ref, 'entry_id' => $entry->id, 'date' => $entry->entry_date->format('Y-m-d'), 'description' => $entry->description, 'amount' => $movement];

                if ($movement !== 0) {
                    $stage === 'S8' ? $payouts[] = ['amount' => -$movement, 'bank_reference' => $entry->details['bank_reference'] ?? null] + $item : $adjustments[] = $item;
                }

                continue;
            }

            $row = &$rows[$entry->reservation_id];
            $row ??= self::EMPTY_ROW + ['stages' => []];
            $row['owner_share'] += $movement;
            $row['stages'][$entry->stage] = true;

            foreach ($entry->lines as $line) {
                $net = Money::fils($line->debit) - Money::fils($line->credit);
                $code = $line->account->code;

                if (isset(self::COLUMNS[$code])) {
                    [$column, $sign] = self::COLUMNS[$code];
                    $row[$column] += $sign * $net;
                } elseif ($code === '2500') {
                    // Government fees: collected from the guest at supply, handed to Gala to remit at conversion.
                    $stage === 'S3d' ? $row['govt_fees_transferred'] += $net : $row['govt_fees_collected'] -= $net;
                }
            }
            unset($row);
        }

        $reservations = Reservation::whereIn('id', array_keys($rows))->with('channel')->get()->keyBy('id');
        $documents = Document::whereIn('reservation_id', array_keys($rows))->orderBy('id')->get()->groupBy('reservation_id');
        $properties = Property::whereIn('id', $documents->flatten()->pluck('property_id')->unique())->get()->keyBy('id');
        $byProperty = [];

        foreach ($rows as $reservationId => $row) {
            $reservation = $reservations[$reservationId];
            $docs = $documents[$reservationId] ?? collect();
            $property = $properties[$docs->last()?->property_id] ?? null;
            $reference = $this->reference($docs);

            // The row must add up on its own: what the landlord earned less what came off.
            $check = $row['revenue'] + $row['vat_collected'] + $row['govt_fees_collected'] - $row['ota_charges']
                - $row['management_fee'] - $row['management_fee_vat'] - $row['cleaning'] - $row['govt_fees_transferred'];
            if ($check !== $row['owner_share']) {
                throw new LogicException("Statement line for reservation {$reservation->hostaway_reservation_id} does not add up to its ledger movement.");
            }

            $key = $property?->id ?? 0;
            $byProperty[$key] ??= ['property_id' => $property?->id, 'property' => $property?->official_name ?? 'Unassigned', 'reservations' => [], 'totals' => self::EMPTY_ROW];

            foreach (array_keys(self::EMPTY_ROW) as $column) {
                $byProperty[$key]['totals'][$column] += $row[$column];
            }

            $byProperty[$key]['reservations'][] = [
                'reservation_id' => $reservationId,
                'hostaway_reservation_id' => $reservation->hostaway_reservation_id,
                'channel' => $reservation->channel?->name,
                'check_in' => $reservation->check_in?->format('Y-m-d'),
                'check_out' => $reservation->check_out?->format('Y-m-d'),
                'stages' => array_keys($row['stages']),
            ] + $reference + $this->decimals(array_intersect_key($row, self::EMPTY_ROW));
        }

        $totals = self::EMPTY_ROW;
        foreach ($byProperty as &$group) {
            foreach ($totals as $column => $_) {
                $totals[$column] += $group['totals'][$column];
            }
            $group['totals'] = $this->decimals($group['totals']);
        }
        unset($group);

        $paidOut = array_sum(array_column($payouts, 'amount'));
        $adjusted = array_sum(array_column($adjustments, 'amount'));

        // [RULE] The statement equals the landlord's ledger for the month, exactly.
        if ($opening + $totals['owner_share'] + $adjusted - $paidOut !== $closing) {
            throw new LogicException("Statement for {$landlord->code} {$period} does not tie to the ledger.");
        }

        usort($byProperty, fn ($a, $b) => strcmp($a['property'], $b['property']));
        $amount = fn (array $items) => array_map(fn ($i) => ['amount' => Money::decimal($i['amount'])] + $i, $items);

        return [
            'schema' => 'gala.statement.v1',
            'landlord' => ['id' => $landlord->id, 'code' => $landlord->code, 'legal_name' => $landlord->legal_name, 'vat_registered' => (bool) $landlord->vat_registered, 'trn' => $landlord->trn],
            'period' => $period,
            'period_label' => $from->format('F Y'),
            'opening' => Money::decimal($opening),
            'properties' => $byProperty,
            'totals' => $this->decimals($totals),
            'adjustments' => $amount($adjustments),
            'adjustments_total' => Money::decimal($adjusted),
            'payouts' => $amount($payouts),
            'paid_out' => Money::decimal($paidOut),
            'closing' => Money::decimal($closing),
        ];
    }

    /** The closing balance split into what is payable and what is kept back for stays not yet invoiced. As of now. */
    public function position(Landlord $landlord): array
    {
        $balance = $this->payable->for($landlord);

        return [
            'held' => Money::decimal($balance['held']), 'hold_back' => Money::decimal($balance['hold_back']), 'payable' => Money::decimal($balance['payable']),
            'items' => array_map(fn ($i) => ['management_fee' => Money::decimal($i['management_fee']), 'cleaning' => Money::decimal($i['cleaning']),
                'govt_fees' => Money::decimal($i['govt_fees']), 'total' => Money::decimal($i['total'])] + $i, $balance['items']),
        ];
    }

    /** The statement record for a landlord-month, created as a draft on first use. */
    public function open(Landlord $landlord, string $period): Statement
    {
        $this->build($landlord, $period); // validates the period

        return Statement::firstOrCreate(['landlord_id' => $landlord->id, 'period' => $period], [
            'number' => "ST-{$landlord->code}-{$period}", 'status' => Statement::DRAFT,
        ]);
    }

    /** Draft → final: the figures are frozen, hashed and recorded as an S7 memo in both books. */
    public function finalise(Statement $statement, User $by): Statement
    {
        return DB::transaction(function () use ($statement, $by) {
            $statement = Statement::whereKey($statement->id)->lockForUpdate()->firstOrFail();
            $landlord = $statement->landlord;

            if ($statement->status !== Statement::DRAFT) {
                throw ValidationException::withMessages(['statement' => "{$statement->number} is already {$statement->status}."]);
            }
            if ($statement->period >= Dubai::today()->format('Y-m')) {
                throw ValidationException::withMessages(['statement' => 'A statement can be finalised once its month has ended (Dubai time).']);
            }
            if (! $this->reports->mirror($landlord)['ok']) {
                throw ValidationException::withMessages(['statement' => "Statements for {$landlord->code} are on hold: its client money does not match the landlord's ledger (mirror check)."]);
            }

            $data = $this->build($landlord, $statement->period) + ['number' => $statement->number, 'position_at_finalisation' => $this->position($landlord), 'finalised_on' => Dubai::today()->toDateString()];
            $payload = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $hash = hash('sha256', $payload);

            $path = "statements/{$statement->number}-".substr($hash, 0, 12).'.pdf';
            Storage::disk('documents')->put($path, $this->pdf->renderHtml(view('statements.pdf', ['s' => $data, 'hash' => $hash])->render()));

            $text = "Statement {$statement->number} finalised: closing balance {$data['closing']}, hash ".substr($hash, 0, 16);
            $this->journals->memoPair($landlord, Dubai::today()->toDateString(), 'S7', $text, $text, [
                'source_type' => 'statement', 'source_id' => $statement->id, 'gala_amount' => $data['closing'], 'landlord_amount' => $data['closing'],
                'details' => ['statement' => $statement->number, 'content_hash' => $hash, 'closing' => $data['closing']],
            ]);

            $statement->update([
                'status' => Statement::FINAL, 'opening' => $data['opening'], 'closing' => $data['closing'], 'paid_out' => $data['paid_out'],
                'payload' => $payload, 'content_hash' => $hash, 'pdf_path' => $path, 'finalised_at' => now(), 'finalised_by' => $by->id,
            ]);

            return $statement;
        });
    }

    /** Final → draft, when the ledger changed after finalisation. The S7 memo is reversed; the old PDF is kept. */
    public function reopen(Statement $statement, ?string $reason): Statement
    {
        if (blank($reason)) {
            throw ValidationException::withMessages(['reason' => 'Say why the statement is being reopened.']);
        }

        return DB::transaction(function () use ($statement, $reason) {
            $statement = Statement::whereKey($statement->id)->lockForUpdate()->firstOrFail();

            if ($statement->status !== Statement::FINAL) {
                throw ValidationException::withMessages(['reason' => $statement->status === Statement::LOCKED
                    ? 'A locked statement cannot be reopened. Corrections go into the next open month.'
                    : 'Only a final statement can be reopened.']);
            }

            $memo = JournalEntry::standing()->where('stage', 'S7')->where('source_type', 'statement')->where('source_id', $statement->id)->first();
            if ($memo) {
                $this->journals->reverse($memo, Dubai::today()->toDateString(), 'S7', "Statement {$statement->number} reopened: {$reason}");
            }

            $statement->update(['status' => Statement::DRAFT, 'payload' => null, 'content_hash' => null, 'finalised_at' => null, 'finalised_by' => null]);

            return $statement;
        });
    }

    /** Final → locked. [RULE] Locking a statement locks that landlord-month. */
    public function lock(Statement $statement, User $by): Statement
    {
        return DB::transaction(function () use ($statement, $by) {
            $statement = Statement::whereKey($statement->id)->lockForUpdate()->firstOrFail();

            if ($statement->status !== Statement::FINAL) {
                throw ValidationException::withMessages(['statement' => 'Only a final statement can be locked.']);
            }
            if (! $this->matchesLedger($statement)) {
                throw ValidationException::withMessages(['statement' => "The ledger for {$statement->period} has changed since {$statement->number} was finalised. Reopen it and finalise it again before locking."]);
            }

            if (! $this->locks->isLocked($statement->period.'-01', PeriodLock::ENTITY_LANDLORD, $statement->landlord_id)) {
                $this->locks->lock($statement->period, $by, "Statement {$statement->number} locked", PeriodLock::ENTITY_LANDLORD, $statement->landlord_id);
            }

            $statement->update(['status' => Statement::LOCKED, 'locked_at' => now(), 'locked_by' => $by->id]);

            return $statement;
        });
    }

    /** Does a finalised statement still equal the ledger? (Tie-out: snapshot == ledger.) */
    public function matchesLedger(Statement $statement): bool
    {
        $snapshot = $statement->data();

        if ($snapshot === null) {
            return true;
        }

        $live = $this->build($statement->landlord, $statement->period);

        foreach (['opening', 'closing', 'paid_out', 'totals', 'adjustments_total'] as $key) {
            if ($snapshot[$key] !== $live[$key]) {
                return false;
            }
        }

        return true;
    }

    // ------------------------------------------------------------------------------------------

    /** [RULE] Every reservation line references its tax invoice, or its pro forma clearly marked as such. */
    private function reference($documents): array
    {
        $live = fn (DocumentType $type) => $documents->last(fn (Document $d) => $d->type === $type && $d->status === Document::ISSUED
            && ! $documents->contains(fn (Document $c) => $c->credits_document_id === $d->id));
        $current = fn (DocumentType $type) => $documents->last(fn (Document $d) => $d->type === $type && $d->status === Document::CURRENT);

        $guest = $live(DocumentType::TaxInvoiceGuest);
        $fee = $live(DocumentType::TaxInvoiceFee);
        $proForma = $guest ? null : $current(DocumentType::ProFormaGuest);

        return [
            'invoiced' => $guest !== null,
            'guest_document' => $guest?->serial ?? $proForma?->serial,
            'guest_document_id' => $guest?->id ?? $proForma?->id,
            'fee_document' => $fee?->serial ?? ($guest ? null : $current(DocumentType::ProFormaFee)?->serial),
            'fee_document_id' => $fee?->id ?? ($guest ? null : $current(DocumentType::ProFormaFee)?->id),
            'credit_notes' => $documents->filter(fn (Document $d) => $d->type->isCreditNote())->pluck('serial')->values()->all(),
        ];
    }

    private function decimals(array $fils): array
    {
        return array_map(fn (int $value) => Money::decimal($value), $fils);
    }
}
