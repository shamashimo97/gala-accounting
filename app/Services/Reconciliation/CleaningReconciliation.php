<?php

namespace App\Services\Reconciliation;

use App\Enums\ReservationStatus;
use App\Models\BankLine;
use App\Models\BankMatchRule;
use App\Models\CleaningCharge;
use App\Models\CompanyExpense;
use App\Models\Property;
use App\Models\Reservation;
use App\Models\ReservationLine;
use App\Models\Supplier;
use App\Support\Dubai;
use App\Support\Money;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use OpenSpout\Reader\XLSX\Reader as XlsxReader;
use Throwable;

/**
 * Cleaning reconciliation (Owner, 2026-12-16): per reservation, the cleaning fee the guest paid against what
 * the cleaning company (Golden Pearl) charged or was paid for that clean.
 *
 *   difference = collected − charged      > 0 Gala paid less than it collected, < 0 Gala paid more
 *
 * [RULE] Stays are counted by check-out month, the same basis as the monthly self-billed cleaning invoice.
 * What was charged per clean comes from the cleaning company's job list (uploaded as CSV or Excel) or is
 * entered by hand on the reservation's row. The month also shows the self-billed invoice and what was paid.
 */
class CleaningReconciliation
{
    public function report(string $month): array
    {
        $start = $this->month($month);
        $end = $start->endOfMonth();

        $reservations = Reservation::query()->invoiceable()
            ->whereBetween('check_out', [$start->toDateString(), $end->toDateString()])
            ->whereHas('listing', fn ($q) => $q->whereNotNull('property_id'))
            ->with(['listing.property', 'lines' => fn ($q) => $q->where('code', 'cleaning_fee')])
            ->orderBy('check_out')->orderBy('id')->get();

        $charges = CleaningCharge::where('void', false)
            ->where(fn ($q) => $q->whereIn('reservation_id', $reservations->pluck('id')->all() ?: [0])
                ->orWhere(fn ($q) => $q->whereNull('reservation_id')->whereBetween('service_date', [$start->toDateString(), $end->toDateString()])))
            ->with('property')->orderBy('service_date')->get();
        $byReservation = $charges->whereNotNull('reservation_id')->groupBy('reservation_id');

        $rows = [];
        foreach ($reservations as $r) {
            $collected = (int) $r->lines->sum(fn ($l) => Money::fils($l->amount));
            $mine = $byReservation[$r->id] ?? collect();
            $charged = (int) $mine->sum(fn ($c) => Money::fils($c->amount));
            $cancelled = $r->status !== ReservationStatus::Confirmed;

            if ($cancelled && $collected === 0 && $mine->isEmpty()) {
                continue; // a cancelled stay with no cleaning either way is not part of this
            }

            $difference = $collected - $charged;
            $rows[] = [
                'reservation' => $r, 'property' => $r->listing->property->official_name, 'property_id' => $r->listing->property_id,
                'collected' => $collected, 'charged' => $charged, 'difference' => $difference, 'charges' => $mine->values(),
                'status' => match (true) {
                    $cancelled && $charged > 0 => 'cancelled_charged',
                    $mine->isEmpty() && $collected > 0 => 'no_charge',
                    $difference === 0 => 'matched',
                    $difference > 0 => 'underpaid',
                    default => 'overpaid',
                },
            ];
        }

        $unmatched = $charges->whereNull('reservation_id')->values();
        $sbi = $this->selfBilled($start);

        $collected = array_sum(array_column($rows, 'collected'));
        $charged = array_sum(array_column($rows, 'charged'));

        return [
            'month' => $start->format('Y-m'), 'label' => $start->format('F Y'),
            'rows' => $rows, 'unmatched' => $unmatched,
            'totals' => [
                'collected' => $collected, 'charged' => $charged, 'unmatched' => (int) $unmatched->sum(fn ($c) => Money::fils($c->amount)),
                'difference' => $collected - $charged,
                'flagged' => count(array_filter($rows, fn ($r) => ! in_array($r['status'], ['matched'], true))),
                'no_charge' => count(array_filter($rows, fn ($r) => $r['status'] === 'no_charge')),
            ],
            'self_billed' => $sbi,
            'bank' => $this->bank($start, $end),
        ];
    }

    /**
     * What actually went to the cleaning company from the bank (lines carrying its bank words), against the
     * cleaning fees collected, month by month and in total: position > 0 still owed to the cleaners, < 0 overpaid.
     */
    public function bank(CarbonImmutable $start, CarbonImmutable $end): array
    {
        $supplier = Supplier::where('self_billed_cleaning', true)->whereNotNull('bank_pattern')->orderBy('id')->first();
        if ($supplier === null) {
            return ['supplier' => null, 'pattern' => null, 'lines' => collect(), 'paid_in_month' => 0, 'paid_to_date' => 0, 'collected_to_date' => 0, 'position' => 0];
        }

        $pattern = BankMatchRule::normalise($supplier->bank_pattern);
        $lines = BankLine::whereNotNull('bank_account_id')->where('amount', '<', 0)->whereDate('booked_on', '<=', Dubai::today()->toDateString())
            ->orderBy('booked_on')->get()->filter(fn (BankLine $l) => str_contains(BankMatchRule::normalise($l->narrative()), $pattern))->values();

        $collected = (int) ReservationLine::where('code', 'cleaning_fee')
            ->whereHas('reservation', fn ($q) => $q->invoiceable()->where('status', ReservationStatus::Confirmed)->whereDate('check_out', '<=', $end->toDateString())
                ->whereHas('listing', fn ($l) => $l->whereNotNull('property_id')))
            ->get()->sum(fn ($l) => Money::fils($l->amount));
        $paid = (int) $lines->sum(fn ($l) => abs(Money::fils($l->amount)));

        return [
            'supplier' => $supplier, 'pattern' => $supplier->bank_pattern,
            'lines' => $lines->filter(fn ($l) => $l->booked_on->between($start, $end->endOfDay()))->values(),
            'paid_in_month' => (int) $lines->filter(fn ($l) => $l->booked_on->between($start, $end->endOfDay()))->sum(fn ($l) => abs(Money::fils($l->amount))),
            'paid_to_date' => $paid, 'collected_to_date' => $collected, 'position' => $collected - $paid,
        ];
    }

    public function setBankWords(string $words): Supplier
    {
        $words = mb_strtoupper(trim($words));
        if (mb_strlen($words) < 5) {
            throw ValidationException::withMessages(['bank_pattern' => 'Use at least five letters, so the bank words are specific to the cleaning company.']);
        }
        $supplier = Supplier::where('self_billed_cleaning', true)->orderBy('id')->first()
            ?? throw ValidationException::withMessages(['bank_pattern' => 'No supplier is marked as the self-billed cleaning company.']);
        $supplier->update(['bank_pattern' => $words]);

        return $supplier;
    }

    /** The month's self-billed cleaning invoices and whether they were paid. */
    private function selfBilled(CarbonImmutable $start): Collection
    {
        $suppliers = Supplier::where('self_billed_cleaning', true)->pluck('id');

        return CompanyExpense::whereIn('supplier_id', $suppliers ?: [0])->where('status', '!=', CompanyExpense::REVERSED)
            ->where('supplier_invoice_no', 'SBI-CLEAN-'.$start->format('Y-m'))->with('supplier')->get();
    }

    /** Add a charge by hand against one reservation. */
    public function add(Reservation $reservation, array $input, ?int $userId): CleaningCharge
    {
        $data = Validator::make($input, [
            'amount' => ['required', 'regex:/^-?\d{1,11}(\.\d{1,2})?$/'],
            'service_date' => ['nullable', 'date_format:Y-m-d'],
            'reference' => ['nullable', 'string', 'max:100'],
            'notes' => ['nullable', 'string', 'max:255'],
        ], ['amount.regex' => 'The amount is a number with at most two decimals.'])->validate();

        return CleaningCharge::create([
            'reservation_id' => $reservation->id, 'hostaway_reservation_id' => $reservation->hostaway_reservation_id,
            'property_id' => $reservation->property()?->id, 'service_date' => $data['service_date'] ?? $reservation->check_out->toDateString(),
            'amount' => Money::decimal(Money::fils($data['amount'])), 'reference' => $data['reference'] ?? null, 'notes' => $data['notes'] ?? null,
            'source' => 'manual', 'created_by' => $userId,
        ]);
    }

    public function void(CleaningCharge $charge): void
    {
        $charge->update(['void' => true]);
    }

    /** Point an unmatched charge at a reservation. */
    public function assign(CleaningCharge $charge, string $reservationKey): CleaningCharge
    {
        $reservation = $this->findReservation($reservationKey);
        if ($reservation === null) {
            throw ValidationException::withMessages(['reservation' => "No reservation {$reservationKey} in the books."]);
        }

        $charge->update(['reservation_id' => $reservation->id, 'hostaway_reservation_id' => $reservation->hostaway_reservation_id, 'property_id' => $reservation->property()?->id]);

        return $charge;
    }

    /**
     * Read the cleaning company's job list. Columns are found by their heading: reservation (Hostaway id or
     * channel confirmation code), date, amount, and optionally reference and property / unit. A row with no
     * reservation is matched on property and check-out date.
     *
     * @return array{added: int, matched: int, unmatched: int, skipped: int}
     */
    public function import(UploadedFile $file, ?int $userId): array
    {
        Validator::make(['file' => $file], ['file' => ['required', 'file', 'max:10240', 'extensions:csv,txt,xlsx']])->validate();

        $table = strtolower($file->getClientOriginalExtension()) === 'xlsx' ? $this->xlsx($file) : $this->csv($file);
        $header = null;
        $columns = [];

        foreach ($table as $i => $row) {
            $found = $this->columns($row);
            if (isset($found['amount']) && (isset($found['reservation']) || isset($found['property']))) {
                [$header, $columns] = [$i, $found];
                break;
            }
        }
        if ($header === null) {
            throw ValidationException::withMessages(['file' => 'No heading row found. The file needs an Amount column and a Reservation (or Property) column.']);
        }

        $properties = Property::all();
        $result = ['added' => 0, 'matched' => 0, 'unmatched' => 0, 'skipped' => 0];
        $name = mb_substr($file->getClientOriginalName(), 0, 255);

        DB::transaction(function () use ($table, $header, $columns, $properties, $userId, $name, &$result) {
            foreach (array_slice($table, $header + 1) as $row) {
                $get = fn (string $key) => isset($columns[$key]) ? trim((string) ($row[$columns[$key]] ?? '')) : '';
                $amount = $this->number($get('amount'));
                $date = $this->date($get('date'));
                $key = $get('reservation');

                if ($amount === null || ($key === '' && $get('property') === '')) {
                    $result['skipped']++;

                    continue;
                }

                $reservation = $key !== '' ? $this->findReservation($key) : null;
                $property = $reservation?->property();
                if ($reservation === null && $get('property') !== '') {
                    $needle = mb_strtolower($get('property'));
                    $property = $properties->first(fn (Property $p) => str_contains(mb_strtolower($p->official_name), $needle) || str_contains($needle, mb_strtolower($p->official_name)));
                    if ($property && $date) {
                        $reservation = Reservation::whereIn('hostaway_listing_id', $property->listings()->pluck('hostaway_listing_id')->all() ?: [0])
                            ->whereDate('check_out', $date)->where('status', ReservationStatus::Confirmed)->first();
                    }
                }

                $reference = $get('reference') ?: null;
                $exists = CleaningCharge::where('void', false)->where('amount', Money::decimal($amount))
                    ->where('reservation_id', $reservation?->id)->where('reference', $reference)
                    ->when($date, fn ($q) => $q->whereDate('service_date', $date))->exists();
                if ($exists) {
                    $result['skipped']++;

                    continue; // the same job uploaded twice
                }

                CleaningCharge::create([
                    'reservation_id' => $reservation?->id,
                    'hostaway_reservation_id' => $reservation?->hostaway_reservation_id ?? (ctype_digit($key) ? (int) $key : null),
                    'property_id' => $property?->id,
                    'service_date' => $date ?? $reservation?->check_out?->toDateString() ?? now()->toDateString(),
                    'amount' => Money::decimal($amount), 'reference' => $reference,
                    'notes' => $reservation ? null : mb_substr('Not matched: '.trim($key.' '.$get('property')), 0, 255),
                    'source' => 'upload', 'upload_name' => $name, 'created_by' => $userId,
                ]);

                $result['added']++;
                $result[$reservation ? 'matched' : 'unmatched']++;
            }
        });

        return $result;
    }

    // ------------------------------------------------------------------------------------------

    private function findReservation(string $key): ?Reservation
    {
        $key = trim($key);

        return (ctype_digit($key) ? Reservation::where('hostaway_reservation_id', (int) $key)->first() : null)
            ?? Reservation::where('channel_confirmation_code', $key)->first();
    }

    private function columns(array $row): array
    {
        $names = [
            'reservation' => ['reservation', 'reservation id', 'reservation no', 'booking', 'booking id', 'hostaway id', 'confirmation code', 'reservation code', 'booking ref'],
            'date' => ['date', 'service date', 'cleaning date', 'job date', 'check out', 'check-out', 'checkout'],
            'amount' => ['amount', 'cost', 'price', 'total', 'charge', 'amount (aed)', 'aed', 'paid'],
            'reference' => ['reference', 'ref', 'invoice', 'invoice no', 'job', 'job no', 'job id'],
            'property' => ['property', 'unit', 'apartment', 'listing'],
        ];
        $found = [];

        foreach ($row as $index => $cell) {
            $cell = mb_strtolower(trim((string) $cell));
            foreach ($names as $key => $options) {
                if (! isset($found[$key]) && in_array($cell, $options, true)) {
                    $found[$key] = $index;
                }
            }
        }

        return $found;
    }

    private function number(string $value): ?int
    {
        $clean = str_replace([',', 'AED', 'aed', ' '], '', $value);

        return preg_match('/^-?\d+(\.\d{1,2})?$/', $clean) ? Money::fils($clean) : null;
    }

    private function date(string $value): ?string
    {
        if ($value === '') {
            return null;
        }
        foreach (['Y-m-d', 'd/m/Y', 'd-m-Y', 'd.m.Y', 'd M Y', 'd-M-Y', 'd/m/y'] as $format) {
            try {
                $date = CarbonImmutable::createFromFormat('!'.$format, $value);
            } catch (Throwable) {
                continue;
            }
            if ($date !== false && $date !== null && $date->year >= 2000) {
                return $date->toDateString();
            }
        }

        return null;
    }

    private function csv(UploadedFile $file): array
    {
        $rows = [];
        $handle = fopen($file->getRealPath(), 'r');
        while (($row = fgetcsv($handle, null, ',', '"', '')) !== false) {
            $rows[] = array_map(fn ($c) => preg_replace('/^\xEF\xBB\xBF/', '', (string) $c), $row);
        }
        fclose($handle);

        return $rows;
    }

    private function xlsx(UploadedFile $file): array
    {
        $table = [];
        try {
            $reader = new XlsxReader;
            $reader->open($file->getRealPath());
            foreach ($reader->getSheetIterator() as $sheet) {
                foreach ($sheet->getRowIterator() as $row) {
                    $table[] = array_map(fn ($v) => $v instanceof DateTimeInterface ? $v->format('Y-m-d') : (is_float($v) ? rtrim(rtrim(number_format($v, 2, '.', ''), '0'), '.') : (string) $v), $row->toArray());
                }
                break;
            }
            $reader->close();
        } catch (Throwable $e) {
            throw ValidationException::withMessages(['file' => 'This spreadsheet cannot be read: '.$e->getMessage()]);
        }

        return $table;
    }

    private function month(string $month): CarbonImmutable
    {
        if (! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) {
            throw ValidationException::withMessages(['month' => 'Give the month as YYYY-MM.']);
        }

        return CarbonImmutable::parse($month.'-01', config('gala.timezone'))->startOfDay();
    }
}
