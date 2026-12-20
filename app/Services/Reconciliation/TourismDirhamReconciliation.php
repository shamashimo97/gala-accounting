<?php

namespace App\Services\Reconciliation;

use App\Enums\AttachmentType;
use App\Enums\ReservationStatus;
use App\Models\Account;
use App\Models\BankAccount;
use App\Models\DtcmRemittance;
use App\Models\JournalEntry;
use App\Models\Property;
use App\Models\Reservation;
use App\Services\Ledger\JournalPairService as J;
use App\Services\Ledger\LedgerReports;
use App\Services\MasterData\AttachmentService;
use App\Support\Dubai;
use App\Support\Money;
use App\Support\Sequence;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Tourism Dirham reconciliation (Owner, 2026-12-16): what guests paid in Tourism Dirham and municipality
 * fees, month by month and property by property, against the payments made to DTCM (each with its proof).
 *
 *   position = collected − remitted
 *   > 0  surplus: collected and not yet paid to DTCM (owed to DTCM)
 *   < 0  deficit: more paid to DTCM than was collected (overpaid, or collected short from guests)
 *
 * [RULE] Collected comes from each confirmed reservation's latest Hostaway breakdown, on mapped listings that
 * are not internal-only, by the month the guest checked in (DTCM registers guests at check-in). The basis
 * can be switched to the check-out month on the screen.
 *
 * Each DTCM payment is also tied to the ledger: a payment out of the bank that debits 2100 Government Fees
 * Payable. Bank payments with no proof, and proofs with no bank payment, are both listed.
 */
class TourismDirhamReconciliation
{
    public const CODES = ['tourism_dirham', 'municipality_fee'];

    /** How a DTCM payment was made (Owner, 2026-12-19: December is usually paid by credit card). */
    public const METHODS = [
        'bank' => 'From the bank (ties to the bank line)',
        'card' => 'Company card',
        'owner' => 'Owner\'s personal card (owner pays for Gala)',
    ];

    public function __construct(private AttachmentService $attachments, private LedgerReports $reports, private J $journals) {}

    /**
     * @return array{periods: list<array>, properties: array<string, list<array>>, totals: array, unproven: list<array>, unbanked: list<array>, held_in_ledger: int}
     */
    public function report(string $from, string $to, string $basis = 'check_in'): array
    {
        [$start, $end] = [$this->month($from), $this->month($to)->endOfMonth()];
        if ($start->greaterThan($end)) {
            [$start, $end] = [$this->month($to), $this->month($from)->endOfMonth()];
        }
        $basis = $basis === 'check_out' ? 'check_out' : 'check_in';

        $collected = $this->collected($start, $end, $basis);
        $remittances = DtcmRemittance::where('status', DtcmRemittance::RECORDED)
            ->whereBetween('period', [$start->format('Y-m'), $end->format('Y-m')])
            ->with(['property', 'attachments', 'journalEntry'])->orderBy('period')->orderBy('paid_on')->get();

        // Position before the window, so the running position carries.
        $before = $this->collected(CarbonImmutable::parse('2000-01-01'), $start->subDay(), $basis)->sum('total')
            - (int) DtcmRemittance::where('status', DtcmRemittance::RECORDED)->where('period', '<', $start->format('Y-m'))->get()->sum(fn ($r) => Money::fils($r->amount));

        $periods = [];
        $byProperty = [];
        $running = $before;

        for ($month = $start; $month->lessThanOrEqualTo($end); $month = $month->addMonthNoOverflow()) {
            $key = $month->format('Y-m');
            $rows = $collected->where('period', $key);
            $paid = $remittances->where('period', $key)->where('kind', '!=', 'waiver');
            $waiver = $remittances->where('period', $key)->firstWhere('kind', 'waiver');
            $c = ['tourism_dirham' => (int) $rows->sum('tourism_dirham'), 'municipality_fee' => (int) $rows->sum('municipality_fee'), 'total' => (int) $rows->sum('total')];
            $r = (int) $paid->sum(fn ($p) => Money::fils($p->amount));
            $running += $c['total'] - $r;

            $periods[] = [
                'period' => $key, 'label' => $month->format('M Y'), 'reservations' => $rows->count(),
                'collected' => $c, 'remitted' => $r, 'position' => $c['total'] - $r, 'running' => $running,
                'status' => $waiver ? 'waived' : $this->status($c['total'] - $r), 'payments' => $remittances->where('period', $key)->values(), 'waiver' => $waiver,
                'due_by' => $month->addMonthNoOverflow()->day(15)->toDateString(),
            ];

            // Per property: collected against payments made for that property. Payments for "all properties" stay at month level.
            $props = [];
            foreach ($rows->groupBy('property_id') as $propertyId => $group) {
                $props[$propertyId] = ['property_id' => (int) $propertyId, 'property' => $group->first()['property'], 'reservations' => $group->count(),
                    'collected' => (int) $group->sum('total'), 'remitted' => 0, 'lines' => $group->values()->all()];
            }
            foreach ($paid->whereNotNull('property_id') as $p) {
                $props[$p->property_id] ??= ['property_id' => $p->property_id, 'property' => $p->property->official_name, 'reservations' => 0, 'collected' => 0, 'remitted' => 0, 'lines' => []];
                $props[$p->property_id]['remitted'] += Money::fils($p->amount);
            }
            foreach ($props as &$row) {
                $row['position'] = $row['collected'] - $row['remitted'];
            }
            unset($row);
            uasort($props, fn ($a, $b) => strcmp($a['property'], $b['property']));
            $byProperty[$key] = [
                'rows' => array_values($props),
                'unsplit' => (int) $paid->whereNull('property_id')->sum(fn ($p) => Money::fils($p->amount)),
            ];
        }

        $collectedTotal = array_sum(array_map(fn ($p) => $p['collected']['total'], $periods));
        $remittedTotal = array_sum(array_column($periods, 'remitted'));

        return [
            'from' => $start->format('Y-m'), 'to' => $end->format('Y-m'), 'basis' => $basis,
            'opening' => $before,
            'periods' => $periods,
            'properties' => $byProperty,
            'totals' => ['collected' => $collectedTotal, 'remitted' => $remittedTotal, 'position' => $collectedTotal - $remittedTotal, 'closing' => $running],
            'unproven' => $this->unproven(),
            'unbanked' => DtcmRemittance::where('status', DtcmRemittance::RECORDED)->where('kind', 'payment')->whereNull('journal_entry_id')->orderBy('paid_on')->get()->all(),
            'waived_collected' => (int) array_sum(array_map(fn ($p) => $p['status'] === 'waived' ? $p['collected']['total'] : 0, $periods)),
            'held_in_ledger' => -$this->reports->balance(Account::GALA, '2100'),
        ];
    }

    /** One row per reservation with government fees, in fils. */
    public function collected(CarbonImmutable $from, CarbonImmutable $to, string $basis = 'check_in'): Collection
    {
        $column = $basis === 'check_out' ? 'check_out' : 'check_in';

        return Reservation::query()->invoiceable()
            ->where('status', ReservationStatus::Confirmed)
            ->whereBetween($column, [$from->toDateString(), $to->toDateString()])
            ->whereHas('listing', fn ($q) => $q->whereNotNull('property_id'))
            ->whereHas('lines', fn ($q) => $q->whereIn('code', self::CODES))
            ->with(['listing.property', 'lines' => fn ($q) => $q->whereIn('code', self::CODES)])
            ->orderBy($column)->orderBy('id')->get()
            ->map(function (Reservation $r) use ($column) {
                $td = (int) $r->lines->filter(fn ($l) => $l->code->value === 'tourism_dirham')->sum(fn ($l) => Money::fils($l->amount));
                $mf = (int) $r->lines->filter(fn ($l) => $l->code->value === 'municipality_fee')->sum(fn ($l) => Money::fils($l->amount));

                return [
                    'reservation_id' => $r->id, 'hostaway_reservation_id' => $r->hostaway_reservation_id,
                    'property_id' => $r->listing->property_id, 'property' => $r->listing->property->official_name,
                    'check_in' => $r->check_in->toDateString(), 'check_out' => $r->check_out->toDateString(),
                    'period' => $r->{$column}->format('Y-m'),
                    'tourism_dirham' => $td, 'municipality_fee' => $mf, 'total' => $td + $mf,
                ];
            });
    }

    /**
     * Record a DTCM payment with its proof, or a month DTCM waived with its notice.
     *
     * Paid from the bank: nothing is posted here; the bank line books it to 2100 and the two tie up.
     * Paid by card (company card, or the owner's own card): no bank line will come, so the payment is posted
     * here: Dr 2100 Govt Fees Payable, Cr the card account, or Cr 3000 Owner Equity when the owner paid personally.
     * Waived: a record of the month with DTCM's notice, amount nil; nothing is posted.
     *
     * @param  array<string, mixed>  $input  kind, method, bank_account_id, period, property_id, amount, paid_on, reference, notes
     */
    public function record(array $input, ?UploadedFile $proof): DtcmRemittance
    {
        $kind = ($input['kind'] ?? 'payment') === 'waiver' ? 'waiver' : 'payment';
        $data = Validator::make($input + ['proof' => $proof], [
            'period' => ['required', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
            'method' => ['nullable', Rule::in(array_keys(self::METHODS))],
            'bank_account_id' => ['nullable', Rule::exists('bank_accounts', 'id')],
            'property_id' => ['nullable', Rule::exists('properties', 'id')],
            'amount' => [$kind === 'waiver' ? 'nullable' : 'required', 'regex:/^\d{1,11}(\.\d{1,2})?$/'],
            'paid_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.Dubai::today()->toDateString()],
            'reference' => [$kind === 'waiver' ? 'nullable' : 'required', 'string', 'max:100'],
            'notes' => ['nullable', 'string', 'max:255'],
            'proof' => ['required', 'file'],
        ], [
            'proof.required' => $kind === 'waiver' ? 'Attach DTCM\'s waiver notice or statement for the month.' : 'Attach the DTCM payment proof (receipt or confirmation).',
            'period.regex' => 'Give the month the payment covers.',
            'amount.regex' => 'The amount is a positive number with at most two decimals.',
        ])->validate();

        $method = $kind === 'waiver' ? 'bank' : ($data['method'] ?? 'bank');
        $amount = $kind === 'waiver' ? 0 : Money::fils($data['amount']);

        if ($kind === 'payment' && $amount <= 0) {
            throw ValidationException::withMessages(['amount' => 'The amount must be more than zero.']);
        }
        if ($kind === 'waiver' && DtcmRemittance::where('status', DtcmRemittance::RECORDED)->where('kind', 'waiver')->where('period', $data['period'])->exists()) {
            throw ValidationException::withMessages(['period' => "{$data['period']} is already recorded as waived."]);
        }
        $card = null;
        if ($method === 'card') {
            $card = BankAccount::find($data['bank_account_id'] ?? null);
            if ($card === null || $card->type !== 'card') {
                throw ValidationException::withMessages(['bank_account_id' => 'Choose the company card it was paid with (Bank → Accounts, type Card).']);
            }
        }

        return DB::transaction(function () use ($data, $proof, $kind, $method, $amount, $card) {
            $remittance = DtcmRemittance::create([
                'ref' => sprintf('DTCM-%06d', Sequence::next('DTCM')),
                'period' => $data['period'],
                'kind' => $kind,
                'method' => $method,
                'bank_account_id' => $card?->id,
                'property_id' => $data['property_id'] ?? null,
                'amount' => Money::decimal($amount),
                'paid_on' => $data['paid_on'],
                'reference' => filled($data['reference'] ?? null) ? trim($data['reference']) : 'Waived by DTCM',
                'notes' => $data['notes'] ?? null,
                'status' => DtcmRemittance::RECORDED,
                'recorded_by' => auth()->id(),
            ]);

            $this->attachments->store($proof, $remittance, AttachmentType::DtcmPaymentProof);

            if ($kind === 'waiver') {
                return $remittance->fresh();
            }

            if ($method === 'bank') {
                $this->link($remittance);

                return $remittance->fresh();
            }

            $credit = $method === 'card' ? $card->glCode() : '3000';
            $entry = $this->journals->postGala($data['paid_on'], 'S6', "{$remittance->ref}: Tourism Dirham {$data['period']} paid to DTCM by ".($method === 'card' ? "card ({$card->name})" : 'the owner\'s personal card'), [
                J::dr('2100', $amount, ['description' => "DTCM {$data['period']}"]),
                J::cr($credit, $amount, ['description' => "DTCM {$data['period']}"]),
            ], ['source_type' => 'dtcm_remittance', 'source_id' => $remittance->id, 'details' => ['bank_reference' => $remittance->reference, 'method' => $method]]);

            $remittance->update(['journal_entry_id' => $entry->id, 'posted_entry_id' => $entry->id]);

            return $remittance->fresh();
        });
    }

    public function reverse(DtcmRemittance $remittance, ?string $reason): DtcmRemittance
    {
        if (blank($reason)) {
            throw ValidationException::withMessages(['reason' => 'Say why this DTCM payment is being reversed.']);
        }
        if ($remittance->status !== DtcmRemittance::RECORDED) {
            throw ValidationException::withMessages(['reason' => "{$remittance->ref} is already reversed."]);
        }

        return DB::transaction(function () use ($remittance, $reason) {
            // A card or owner payment was posted here, so its entry is reversed too (dated today).
            if ($remittance->posted_entry_id) {
                $this->journals->reverse(JournalEntry::findOrFail($remittance->posted_entry_id), Dubai::today()->toDateString(), 'S6', "{$remittance->ref} reversed",
                    ['source_type' => 'dtcm_remittance', 'source_id' => $remittance->id, 'details' => ['reason' => $reason]]);
            }
            $remittance->update(['status' => DtcmRemittance::REVERSED, 'reversal_reason' => mb_substr(trim($reason), 0, 255), 'journal_entry_id' => null]);

            return $remittance;
        });
    }

    /** Link a payment to the ledger entry that paid it: same amount out of 2100, within ten days, not linked yet. */
    public function link(DtcmRemittance $remittance, ?int $entryId = null): ?JournalEntry
    {
        $candidates = $this->ledgerPayments()->reject(fn ($e) => $e['linked']);

        $pick = $entryId !== null
            ? $candidates->firstWhere('entry_id', $entryId)
            : $candidates->filter(fn ($e) => $e['amount'] === Money::fils($remittance->amount)
                && abs(CarbonImmutable::parse($e['date'])->diffInDays($remittance->paid_on, false)) <= 10)
                ->sortBy(fn ($e) => abs(CarbonImmutable::parse($e['date'])->diffInDays($remittance->paid_on, false)))->first();

        if ($entryId !== null && $pick === null) {
            throw ValidationException::withMessages(['entry' => 'That ledger payment is not an unlinked payment of government fees.']);
        }
        if ($pick === null) {
            return null;
        }

        $remittance->update(['journal_entry_id' => $pick['entry_id']]);

        return JournalEntry::find($pick['entry_id']);
    }

    /** Try to link every payment that has no ledger entry yet (after a bank statement is imported, say). */
    public function linkAll(): int
    {
        $linked = 0;
        DtcmRemittance::where('status', DtcmRemittance::RECORDED)->where('kind', 'payment')->where('method', 'bank')->whereNull('journal_entry_id')->orderBy('paid_on')->get()
            ->each(function (DtcmRemittance $r) use (&$linked) {
                $linked += $this->link($r) ? 1 : 0;
            });

        return $linked;
    }

    /** Every payment out of 2100 in the ledger (S6 remittances, bank lines booked to 2100), and whether a proof is linked. */
    public function ledgerPayments(): Collection
    {
        $account = Account::of(Account::GALA, '2100')->id;
        $linked = DtcmRemittance::where('status', DtcmRemittance::RECORDED)->whereNotNull('journal_entry_id')->pluck('journal_entry_id')->flip();

        return JournalEntry::standing()->posted()->where('book', Account::GALA)
            ->whereHas('lines', fn ($q) => $q->where('account_id', $account)->where('debit', '>', 0))
            ->with('lines')->orderBy('entry_date')->get()
            ->map(fn (JournalEntry $e) => [
                'entry_id' => $e->id, 'ref' => $e->ref, 'date' => $e->entry_date->toDateString(), 'description' => $e->description,
                'amount' => (int) $e->lines->where('account_id', $account)->sum(fn ($l) => Money::fils($l->debit) - Money::fils($l->credit)),
                'bank_reference' => $e->details['bank_reference'] ?? null,
                'linked' => $linked->has($e->id),
            ])->filter(fn ($e) => $e['amount'] > 0)->values();
    }

    private function unproven(): array
    {
        return $this->ledgerPayments()->reject(fn ($e) => $e['linked'])->values()->all();
    }

    private function status(int $position): string
    {
        return match (true) {
            $position > 0 => 'surplus',
            $position < 0 => 'deficit',
            default => 'balanced',
        };
    }

    private function month(string $month): CarbonImmutable
    {
        if (! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) {
            throw ValidationException::withMessages(['from' => 'Give months as YYYY-MM.']);
        }

        return CarbonImmutable::parse($month.'-01', config('gala.timezone'))->startOfDay();
    }
}
