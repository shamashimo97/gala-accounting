<?php

namespace App\Services\Reconciliation;

use App\Exceptions\PeriodLockedException;
use App\Models\BankLine;
use App\Models\Channel;
use App\Models\ChannelPayoutLine;
use App\Models\Reservation;
use App\Models\StatementImport;
use App\Services\Ledger\MoneyMovements;
use App\Support\AuditContext;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Reads channel payout statements and bank statements.
 *
 * Channels and banks all lay their files out differently, so columns are found by their heading
 * (a list of common names per field) and can be named explicitly when a file uses something else.
 * The uploaded file is kept; an identical file is refused; lines are never edited afterwards.
 */
class StatementImporter
{
    public const COLUMNS = [
        'date' => ['payout date', 'date', 'paid date', 'payment date', 'value date', 'transaction date', 'booking date', 'posting date', 'settlement date'],
        'reference' => ['confirmation code', 'reservation id', 'reservation number', 'booking number', 'booking id', 'booking reference', 'itinerary number', 'itinerary', 'reservation', 'reference'],
        'payout_reference' => ['payout id', 'payout reference', 'payment id', 'payment reference', 'remittance id', 'transfer id', 'batch', 'reference code'],
        'amount' => ['amount', 'net amount', 'payout amount', 'net payout', 'amount paid', 'payout', 'transaction amount'],
        'currency' => ['currency', 'curr', 'ccy'],
        'description' => ['description', 'details', 'narrative', 'narration', 'particulars', 'guest', 'guest name', 'type'],
        'debit' => ['debit', 'debits', 'withdrawal', 'withdrawals', 'money out', 'debit amount'],
        'credit' => ['credit', 'credits', 'deposit', 'deposits', 'money in', 'credit amount'],
        'balance' => ['balance', 'running balance', 'closing balance', 'available balance', 'ledger balance', 'balance (aed)'],
        'value_date' => ['value date', 'val date', 'value dt'],
    ];

    private const DATE_FORMATS = ['Y-m-d', 'd/m/Y', 'd-m-Y', 'd.m.Y', 'd M Y', 'd-M-Y', 'd-M-y', 'Y/m/d', 'd/m/y'];

    /** The column headings of the last table read, for the mapping form. @var list<string> */
    public array $lastHeader = [];

    public function __construct(private BankMatcher $matcher, private MoneyMovements $money) {}

    /**
     * @param  array{columns?: array<string, string>, date_format?: string}  $options
     */
    public function importChannelPayouts(Channel $channel, UploadedFile $file, array $options = []): StatementImport
    {
        $rows = $this->csvRows($file, ['date', 'reference', 'amount'], $options);

        return DB::transaction(function () use ($channel, $file, $rows) {
            $import = $this->keep($file, StatementImport::CHANNEL_PAYOUT, 'csv', $channel);
            $n = 0;

            foreach ($rows as $row) {
                $reference = trim((string) ($row['reference'] ?? ''));
                $amount = $this->amount($row['amount'] ?? null);

                // Summary rows (a payout total with no booking) and empty rows are not booking lines.
                if ($reference === '' || $amount === null || $amount === 0) {
                    continue;
                }
                if (($currency = strtoupper(trim((string) ($row['currency'] ?? 'AED')))) !== 'AED' && $currency !== '') {
                    throw ValidationException::withMessages(['file' => "Line {$row['_line']} is in {$currency}. Only AED payout statements can be imported."]);
                }

                ChannelPayoutLine::create([
                    'statement_import_id' => $import->id, 'channel_id' => $channel->id, 'line_no' => $row['_line'],
                    'payout_date' => $this->date($row['date'], $row['_line'], $row['_date_format']),
                    'reference' => mb_substr($reference, 0, 100),
                    'payout_reference' => ($p = trim((string) ($row['payout_reference'] ?? ''))) === '' ? null : mb_substr($p, 0, 100),
                    'amount' => Money::decimal($amount),
                    'description' => mb_substr(trim((string) ($row['description'] ?? '')), 0, 255) ?: null,
                    'reservation_id' => $this->reservationFor($channel, $reference)?->id,
                    'raw' => $row['_raw'],
                ]);
                $n++;
            }

            if ($n === 0) {
                throw ValidationException::withMessages(['file' => 'No booking lines were found in this file.']);
            }

            return $this->finish($import, $n, ChannelPayoutLine::where('statement_import_id', $import->id)->pluck('payout_date'));
        });
    }

    /**
     * @param  array{columns?: array<string, string>, date_format?: string}  $options
     */
    public function importBank(UploadedFile $file, array $options = []): StatementImport
    {
        $text = file_get_contents($file->getRealPath());
        $mt940 = str_contains($text, ':61:');
        $rows = $mt940 ? $this->mt940Rows($text) : $this->bankCsvRows($file, $options);

        $import = DB::transaction(function () use ($file, $rows, $mt940) {
            $import = $this->keep($file, StatementImport::BANK, $mt940 ? 'mt940' : 'csv');
            $seen = [];
            $n = 0;

            foreach ($rows as $row) {
                // Identical movements on one day are told apart by their order; a movement already
                // imported from an overlapping statement is skipped.
                $base = implode('|', [$row['booked_on'], $row['amount'], $row['reference'], $row['description']]);
                $seen[$base] = ($seen[$base] ?? 0) + 1;
                $fingerprint = hash('sha256', $base.'|'.$seen[$base]);

                if (BankLine::where('fingerprint', $fingerprint)->exists()) {
                    continue;
                }

                BankLine::create([
                    'statement_import_id' => $import->id, 'line_no' => $row['line'], 'booked_on' => $row['booked_on'], 'amount' => Money::decimal($row['amount']),
                    'reference' => mb_substr($row['reference'], 0, 140) ?: null, 'description' => mb_substr($row['description'], 0, 500) ?: null,
                    'fingerprint' => $fingerprint, 'raw' => $row['raw'],
                ]);
                $n++;
            }

            if ($n === 0) {
                throw ValidationException::withMessages(['file' => $rows === [] ? 'No bank movements were found in this file.' : 'Every movement in this file was already imported.']);
            }

            return $this->finish($import, $n, BankLine::where('statement_import_id', $import->id)->pluck('booked_on'));
        });

        $this->matcher->matchAll();

        return $import;
    }

    /**
     * Record the payouts on a channel statement in the ledger (S4), one entry per reservation.
     * Only reservations that have reached their date of supply and have no payout recorded yet.
     *
     * @return array{recorded: int, skipped: list<string>}
     */
    public function recordInLedger(StatementImport $import): array
    {
        $recorded = 0;
        $skipped = [];
        $groups = $import->payoutLines()->whereNotNull('reservation_id')->whereNull('journal_entry_id')->with('reservation')->get()->groupBy('reservation_id');

        foreach ($groups as $lines) {
            $reservation = $lines->first()->reservation;
            $total = $lines->sum(fn (ChannelPayoutLine $l) => Money::fils($l->amount));

            // The same amount twice for one booking is more likely a duplicate than two payouts: a person decides.
            if ($lines->filter(fn (ChannelPayoutLine $l) => Money::fils($l->amount) > 0)->groupBy('amount')->contains(fn ($g) => $g->count() > 1)) {
                $skipped[] = "{$reservation->hostaway_reservation_id}: the same amount appears twice on the statement. Record it by hand once you know which is right.";

                continue;
            }

            try {
                $entry = $this->money->channelPayoutReceived($reservation, $total, $lines->max('payout_date')->format('Y-m-d'),
                    $lines->first()->payout_reference ?? "Statement {$import->id}");
                ChannelPayoutLine::whereIn('id', $lines->pluck('id'))->update(['journal_entry_id' => $entry->id]);
                $recorded++;
            } catch (ValidationException|PeriodLockedException $e) {
                $skipped[] = "{$reservation->hostaway_reservation_id}: ".($e instanceof ValidationException ? collect($e->errors())->flatten()->first() : $e->getMessage());
            }
        }

        return ['recorded' => $recorded, 'skipped' => $skipped];
    }

    // ---- Matching a statement line to a reservation -------------------------------------------

    private function reservationFor(Channel $channel, string $reference): ?Reservation
    {
        $key = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $reference));

        if ($key === '') {
            return null;
        }

        $match = fn ($query) => $query->where(fn ($q) => $q
            ->whereRaw("UPPER(REPLACE(REPLACE(channel_confirmation_code, '-', ''), ' ', '')) = ?", [$key])
            ->orWhere('hostaway_reservation_id', ctype_digit($key) ? (int) $key : -1));

        // Hostaway keeps Airbnb codes as "<listing>-guest-<id>-confirmation-HMXXXXXXXX": the code is the tail.
        $tail = fn ($query) => strlen($key) >= 8 && ! ctype_digit($key)
            ? $query->whereRaw('UPPER(channel_confirmation_code) LIKE ?', ['%-CONFIRMATION-'.$key])->first()
            : null;

        return $match(Reservation::where('channel_id', $channel->id))->first() ?? $match(Reservation::query())->first()
            ?? $tail(Reservation::where('channel_id', $channel->id)) ?? $tail(Reservation::query());
    }

    /**
     * Link statement lines that matched no reservation when they were imported (the reservation came in
     * later from Hostaway, or its code is stored in another form). Returns how many were linked.
     */
    public function relinkUnmatched(): int
    {
        $linked = 0;

        foreach (ChannelPayoutLine::whereNull('reservation_id')->whereNull('journal_entry_id')->with('channel')->get() as $line) {
            if ($line->channel && ($reservation = $this->reservationFor($line->channel, $line->reference))) {
                $line->update(['reservation_id' => $reservation->id]);
                $linked++;
            }
        }

        return $linked;
    }

    // ---- Files --------------------------------------------------------------------------------

    private function keep(UploadedFile $file, string $kind, string $format, ?Channel $channel = null): StatementImport
    {
        $hash = hash_file('sha256', $file->getRealPath());

        if ($earlier = StatementImport::where('sha256', $hash)->first()) {
            throw ValidationException::withMessages(['file' => "This exact file was already imported on {$earlier->created_at->timezone(config('gala.timezone'))->format('d M Y')} ({$earlier->original_name})."]);
        }

        $extension = strtolower($file->getClientOriginalExtension()) ?: 'txt';

        return StatementImport::create([
            'kind' => $kind, 'channel_id' => $channel?->id, 'format' => $format, 'sha256' => $hash,
            'original_name' => mb_substr($file->getClientOriginalName(), 0, 255),
            'path' => $file->storeAs('statements/'.now()->format('Y/m'), "{$hash}.{$extension}", 'local'),
            'imported_by' => auth()->id(), 'source' => app(AuditContext::class)->source()->value,
        ]);
    }

    private function finish(StatementImport $import, int $rows, $dates): StatementImport
    {
        $import->update(['rows' => $rows, 'from_date' => $dates->min(), 'to_date' => $dates->max()]);

        return $import;
    }

    /**
     * Parse a CSV into rows keyed by field name.
     *
     * @param  list<string>  $required
     * @return list<array<string, mixed>>
     */
    public function csvRows(UploadedFile $file, array $required, array $options, array $either = []): array
    {
        if ($file->getSize() > 10 * 1024 * 1024) {
            throw ValidationException::withMessages(['file' => 'The file is larger than 10 MB.']);
        }

        $handle = fopen($file->getRealPath(), 'r');
        $first = (string) fgets($handle);
        rewind($handle);
        $delimiter = substr_count($first, ';') > substr_count($first, ',') ? ';' : (substr_count($first, "\t") > substr_count($first, ',') ? "\t" : ',');

        $table = [];

        try {
            while (($cells = fgetcsv($handle, null, $delimiter, '"', '')) !== false) {
                $table[] = $cells;
            }
        } finally {
            fclose($handle);
        }

        return $this->tableRows($table, $required, $options, $either);
    }

    /**
     * Rows of cells (from a CSV or a spreadsheet) into rows keyed by field name. With `find_header` the
     * heading row is looked for below any lines the bank prints above the table.
     *
     * @param  list<list<mixed>>  $table
     * @return list<array<string, mixed>>
     */
    public function tableRows(array $table, array $required, array $options, array $either = []): array
    {
        $header = null;
        $rows = [];
        $clean = fn (array $cells) => array_map(fn ($h) => strtolower(trim(preg_replace('/^\xEF\xBB\xBF/', '', (string) $h))), $cells);
        $start = 0;

        if ($options['find_header'] ?? false) {
            foreach (array_slice($table, 0, 40, true) as $i => $cells) {
                try {
                    $this->columnMap($clean($cells), $required, $options['columns'] ?? [], $either);
                    $start = $i;
                    break;
                } catch (ValidationException) {
                    continue;
                }
            }
        }

        foreach ($table as $i => $cells) {
            $line = $i + 1;
            if ($i < $start || $cells === [null] || trim(implode('', array_map('strval', $cells))) === '') {
                continue;
            }
            if ($header === null) {
                $header = $clean($cells);
                $map = $this->columnMap($header, $required, $options['columns'] ?? [], $either);

                continue;
            }

            $row = ['_line' => $line, '_raw' => array_combine(array_slice($header, 0, count($cells)), array_slice($cells, 0, count($header))), '_date_format' => $options['date_format'] ?? null];
            foreach ($map as $field => $index) {
                $row[$field] = $cells[$index] ?? null;
            }
            $rows[] = $row;
        }

        if ($header === null) {
            throw ValidationException::withMessages(['file' => 'The file is empty.']);
        }

        $this->lastHeader = $header;

        return $rows;
    }

    /** @return array<string, int> field => column index */
    private function columnMap(array $header, array $required, array $named, array $either): array
    {
        $map = [];

        foreach (self::COLUMNS as $field => $synonyms) {
            $wanted = trim(strtolower((string) ($named[$field] ?? '')));
            $candidates = $wanted !== '' ? [$wanted] : $synonyms;

            foreach ($candidates as $name) {
                if (($index = array_search($name, $header, true)) !== false && ! in_array($index, $map, true)) {
                    $map[$field] = $index;
                    break;
                }
            }

            if ($wanted !== '' && ! isset($map[$field])) {
                throw ValidationException::withMessages(['file' => "There is no column called \"{$named[$field]}\". The file has: ".implode(', ', $header).'.']);
            }
        }

        $missing = array_values(array_filter($required, fn ($field) => ! isset($map[$field])));
        if ($either !== [] && ! isset($map['amount']) && ! (isset($map['debit']) || isset($map['credit']))) {
            $missing[] = 'amount';
        }

        if ($missing !== []) {
            throw ValidationException::withMessages(['file' => 'Could not find a column for: '.implode(', ', $missing).'. The file has: '.implode(', ', $header).'. Name the column in the form and try again.']);
        }

        return $map;
    }

    /** @return list<array{line: int, booked_on: string, amount: int, reference: string, description: string, raw: mixed}> */
    private function bankCsvRows(UploadedFile $file, array $options): array
    {
        $out = [];

        foreach ($this->csvRows($file, ['date'], $options, ['amount', 'debit', 'credit']) as $row) {
            $amount = array_key_exists('amount', $row) && $this->amount($row['amount']) !== null
                ? $this->amount($row['amount'])
                : ($this->amount($row['credit'] ?? null) ?? 0) - abs($this->amount($row['debit'] ?? null) ?? 0);

            if ($amount === 0 || trim((string) $row['date']) === '') {
                continue;
            }

            $out[] = [
                'line' => $row['_line'], 'booked_on' => $this->date($row['date'], $row['_line'], $row['_date_format']), 'amount' => $amount,
                'reference' => trim((string) ($row['payout_reference'] ?? $row['reference'] ?? '')), 'description' => trim((string) ($row['description'] ?? '')), 'raw' => $row['_raw'],
            ];
        }

        return $out;
    }

    /** SWIFT MT940: each :61: line is a movement, the :86: after it is its description. */
    public function mt940Rows(string $text): array
    {
        $out = [];
        $lines = preg_split('/\r\n|\r|\n/', $text);

        foreach ($lines as $i => $line) {
            if (! preg_match('/^:61:(\d{6})(\d{4})?(R?[CD])[A-Z]?([\d,]+)[A-Z][A-Z0-9]{3}([^\/]*)(?:\/\/(.*))?$/', trim($line), $m)) {
                continue;
            }

            $description = '';
            for ($j = $i + 1; isset($lines[$j]) && ! preg_match('/^:(?!86:)\d{2}[A-Z]?:/', $lines[$j]) && trim($lines[$j]) !== '-'; $j++) {
                $description .= ' '.preg_replace('/^:86:/', '', trim($lines[$j]));
            }

            $fils = Money::fils(str_replace(',', '.', rtrim($m[4], ',').(str_ends_with($m[4], ',') ? ',00' : '')));
            $sign = in_array($m[3], ['C', 'RD'], true) ? 1 : -1;

            try {
                $date = CarbonImmutable::createFromFormat('!ymd', $m[1])->toDateString();
            } catch (Throwable) {
                throw ValidationException::withMessages(['file' => 'Line '.($i + 1).' has a date that cannot be read.']);
            }

            $out[] = ['line' => $i + 1, 'booked_on' => $date, 'amount' => $sign * $fils, 'reference' => trim($m[5] === 'NONREF' ? '' : $m[5]), 'description' => trim($description), 'raw' => ['61' => trim($line)]];
        }

        return $out;
    }

    public function date(mixed $value, int $line, ?string $preferred = null): string
    {
        $value = trim((string) $value);
        $formats = $preferred === 'mdy' ? ['m/d/Y', 'm/d/y', ...self::DATE_FORMATS] : self::DATE_FORMATS;

        foreach ($formats as $format) {
            try {
                $date = CarbonImmutable::createFromFormat('!'.$format, $value);
            } catch (Throwable) {
                continue;
            }
            if ($date !== false && $date->format($format) === $value) {
                return $date->toDateString();
            }
        }

        throw ValidationException::withMessages(['file' => "Line {$line}: the date \"{$value}\" cannot be read."]);
    }

    /** Amount in fils, or null when the cell is empty or not a number. Handles 1,234.56, 1.234,56, (50.00) and AED prefixes. */
    public function amount(mixed $value): ?int
    {
        $text = trim((string) $value);
        $negative = str_starts_with($text, '(') || str_starts_with($text, '-') || str_ends_with($text, '-');
        $text = preg_replace('/[^0-9.,]/', '', $text);

        if ($text === '') {
            return null;
        }
        if (preg_match('/,\d{1,2}$/', $text)) {
            $text = str_replace(',', '.', str_replace('.', '', $text)); // comma is the decimal mark
        } else {
            $text = str_replace(',', '', $text);
        }
        if (! preg_match('/^\d+(\.\d+)?$/', $text)) {
            return null;
        }

        $fils = (int) round(((float) $text) * 100);

        return $negative ? -$fils : $fils;
    }
}
