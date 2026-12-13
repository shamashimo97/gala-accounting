<?php

namespace App\Services\Bank;

use App\Services\Reconciliation\StatementImporter;
use App\Support\Money;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use OpenSpout\Reader\XLSX\Reader as XlsxReader;
use Smalot\PdfParser\Parser as PdfParser;
use Throwable;

/**
 * Reads a bank statement file into movements, whatever the bank sent: CSV, XLSX, MT940, CAMT.053 or PDF.
 * Nothing is stored here. Amounts are in fils of the account's currency, money in positive.
 *
 * @phpstan-type Row array{line: int, booked_on: string, value_date: ?string, amount: int, reference: string, description: string, balance: ?int, raw: mixed}
 */
class BankStatementParser
{
    public const EXTENSIONS = ['csv', 'txt', 'xlsx', 'sta', 'mt940', '940', 'xml', 'pdf'];

    private const DATE = '(\d{1,2}[\/\-. ](?:\d{1,2}|[A-Za-z]{3,9})[\/\-. ]\d{2,4}|\d{4}-\d{2}-\d{2})';

    private const NUMBER = '\(?-?(?:\d{1,3}(?:,\d{3})+|\d+)\.\d{2}\)?-?(?:\s?(?:CR|DR|Cr|Dr))?';

    public function __construct(private StatementImporter $tables, private BankAi $ai) {}

    /**
     * @param  array{columns?: array<string, string>, date_format?: ?string, invert_sign?: bool}  $options
     * @return array{parser: string, rows: list<array<string, mixed>>, opening: ?int, closing: ?int, headers: list<string>, text: string}
     */
    public function parse(UploadedFile $file, array $options = []): array
    {
        if ($file->getSize() > 15 * 1024 * 1024) {
            throw ValidationException::withMessages(['file' => 'The file is larger than 15 MB.']);
        }

        $extension = strtolower($file->getClientOriginalExtension());
        $head = (string) file_get_contents($file->getRealPath(), false, null, 0, 4096);

        $result = match (true) {
            str_starts_with($head, '%PDF') => $this->pdf($file),
            str_starts_with($head, 'PK') || $extension === 'xlsx' => $this->table($this->xlsxTable($file), 'xlsx', $options),
            str_contains($head, '<Document') && str_contains($head, 'camt.053') => $this->camt((string) file_get_contents($file->getRealPath())),
            str_contains((string) file_get_contents($file->getRealPath()), ':61:') => $this->mt940((string) file_get_contents($file->getRealPath())),
            default => $this->table($this->csvTable($file), 'csv', $options),
        };

        if ($options['invert_sign'] ?? false) {
            $result['rows'] = array_map(fn (array $r) => ['amount' => -$r['amount']] + $r, $result['rows']);
        }

        usort($result['rows'], fn ($a, $b) => [$a['booked_on'], $a['line']] <=> [$b['booked_on'], $b['line']]);

        return $result + ['headers' => [], 'text' => ''];
    }

    /**
     * The headings and first rows of a CSV or XLSX file, for the column mapping form.
     *
     * @return array{headers: list<string>, sample: list<list<string>>}|null null when the file is not a table
     */
    public function peek(UploadedFile $file): ?array
    {
        $head = (string) file_get_contents($file->getRealPath(), false, null, 0, 4096);
        $extension = strtolower($file->getClientOriginalExtension());
        if (str_starts_with($head, '%PDF') || str_contains($head, '<Document') || str_contains((string) file_get_contents($file->getRealPath()), ':61:')) {
            return null;
        }

        $table = str_starts_with($head, 'PK') || $extension === 'xlsx' ? $this->xlsxTable($file) : $this->csvTable($file);
        foreach (array_slice($table, 0, 40, true) as $i => $cells) {
            if (count(array_filter($cells, fn ($c) => trim((string) $c) !== '')) >= 3) {
                return [
                    'headers' => array_values(array_filter(array_map(fn ($c) => trim((string) $c), $cells), fn ($c) => $c !== '')),
                    'sample' => array_map(fn ($r) => array_map('strval', $r), array_slice($table, $i, 7)),
                ];
            }
        }

        return null;
    }

    // ---- Tables: CSV and XLSX -----------------------------------------------------------------

    private function table(array $table, string $parser, array $options): array
    {
        $rows = [];
        $read = $this->tables->tableRows($table, ['date'], $options + ['find_header' => true], ['amount', 'debit', 'credit']);

        foreach ($read as $row) {
            $amount = array_key_exists('amount', $row) && $this->tables->amount($row['amount']) !== null
                ? $this->tables->amount($row['amount'])
                : ($this->tables->amount($row['credit'] ?? null) ?? 0) - abs($this->tables->amount($row['debit'] ?? null) ?? 0);

            if ($amount === 0 || trim((string) $row['date']) === '') {
                continue;
            }

            $rows[] = [
                'line' => $row['_line'],
                'booked_on' => $this->tables->date($row['date'], $row['_line'], $row['_date_format']),
                'value_date' => filled($row['value_date'] ?? null) ? $this->tables->date($row['value_date'], $row['_line'], $row['_date_format']) : null,
                'amount' => $amount,
                'reference' => trim((string) ($row['payout_reference'] ?? $row['reference'] ?? '')),
                'description' => trim((string) ($row['description'] ?? '')),
                'balance' => array_key_exists('balance', $row) ? $this->tables->amount($row['balance']) : null,
                'raw' => $row['_raw'],
            ];
        }

        // With a running balance on every line, the statement's opening and closing balances follow.
        $withBalance = array_values(array_filter($rows, fn ($r) => $r['balance'] !== null));
        $complete = $rows !== [] && count($withBalance) === count($rows);
        $ascending = $complete && $this->balancesRun($rows);
        $descending = $complete && ! $ascending && $this->balancesRun(array_reverse($rows));
        if ($descending) {
            $rows = array_reverse($rows); // newest first, as some banks export
        }

        return [
            'parser' => $parser, 'rows' => $rows,
            'opening' => ($ascending || $descending) ? $rows[0]['balance'] - $rows[0]['amount'] : null,
            'closing' => ($ascending || $descending) ? $rows[count($rows) - 1]['balance'] : null,
            'headers' => $this->tables->lastHeader,
            'text' => implode("\n", array_map(fn ($cells) => implode(' | ', array_map('strval', $cells)), array_slice($table, 0, 200))),
        ];
    }

    private function balancesRun(array $rows): bool
    {
        for ($i = 1; $i < count($rows); $i++) {
            if ($rows[$i - 1]['balance'] + $rows[$i]['amount'] !== $rows[$i]['balance']) {
                return false;
            }
        }

        return true;
    }

    /** @return list<list<mixed>> */
    private function csvTable(UploadedFile $file): array
    {
        $handle = fopen($file->getRealPath(), 'r');
        $first = (string) fgets($handle);
        rewind($handle);
        $delimiter = substr_count($first, ';') > substr_count($first, ',') ? ';' : (substr_count($first, "\t") > substr_count($first, ',') ? "\t" : ',');
        $table = [];

        while (($cells = fgetcsv($handle, null, $delimiter, '"', '')) !== false) {
            $table[] = $cells;
        }
        fclose($handle);

        return $table;
    }

    /** @return list<list<mixed>> */
    private function xlsxTable(UploadedFile $file): array
    {
        $table = [];

        try {
            $reader = new XlsxReader;
            $reader->open($file->getRealPath());
            foreach ($reader->getSheetIterator() as $sheet) {
                foreach ($sheet->getRowIterator() as $row) {
                    $table[] = array_map(fn ($value) => $value instanceof DateTimeInterface ? $value->format('Y-m-d') : (is_float($value) ? rtrim(rtrim(number_format($value, 4, '.', ''), '0'), '.') : (string) $value), $row->toArray());
                }
                break; // the first sheet is the statement
            }
            $reader->close();
        } catch (Throwable $e) {
            throw ValidationException::withMessages(['file' => 'This spreadsheet cannot be read: '.$e->getMessage()]);
        }

        return $table;
    }

    // ---- SWIFT MT940 ---------------------------------------------------------------------------

    private function mt940(string $text): array
    {
        $rows = array_map(fn ($r) => $r + ['value_date' => $r['booked_on'], 'balance' => null], $this->tables->mt940Rows($text));
        $balance = function (string $tag) use ($text): ?int {
            if (! preg_match_all('/^:'.$tag.':([CD])\d{6}[A-Z]{3}([\d,]+)/m', $text, $m, PREG_SET_ORDER)) {
                return null;
            }
            $hit = $tag === '60[FM]' ? $m[0] : $m[count($m) - 1];
            $fils = Money::fils(str_replace(',', '.', rtrim($hit[2], ',').(str_ends_with($hit[2], ',') ? ',00' : '')));

            return $hit[1] === 'C' ? $fils : -$fils;
        };

        return ['parser' => 'mt940', 'rows' => $rows, 'opening' => $balance('60[FM]'), 'closing' => $balance('62[FM]'), 'text' => mb_substr($text, 0, 20000)];
    }

    // ---- ISO 20022 CAMT.053 --------------------------------------------------------------------

    private function camt(string $xml): array
    {
        $previous = libxml_use_internal_errors(true);
        $doc = simplexml_load_string(preg_replace('/\sxmlns="[^"]+"/', '', $xml, 1), options: LIBXML_NONET);
        libxml_use_internal_errors($previous);

        if ($doc === false || ! isset($doc->BkToCstmrStmt->Stmt)) {
            throw ValidationException::withMessages(['file' => 'This is not a readable CAMT.053 statement.']);
        }

        $signed = fn ($amount, $indicator) => ((string) $indicator === 'DBIT' ? -1 : 1) * Money::fils((string) $amount);
        $rows = [];
        $opening = $closing = null;
        $n = 0;

        foreach ($doc->BkToCstmrStmt->Stmt as $statement) {
            foreach ($statement->Bal as $bal) {
                $code = (string) $bal->Tp->CdOrPrtry->Cd;
                if (in_array($code, ['OPBD', 'PRCD'], true) && $opening === null) {
                    $opening = $signed($bal->Amt, $bal->CdtDbtInd);
                }
                if ($code === 'CLBD') {
                    $closing = $signed($bal->Amt, $bal->CdtDbtInd);
                }
            }

            foreach ($statement->Ntry as $entry) {
                $n++;
                $booked = substr((string) ($entry->BookgDt->Dt ?: $entry->BookgDt->DtTm ?: $entry->ValDt->Dt), 0, 10);
                $value = substr((string) ($entry->ValDt->Dt ?: $entry->ValDt->DtTm), 0, 10) ?: null;
                $details = $entry->NtryDtls->TxDtls ?? null;
                $text = array_filter([
                    (string) $entry->AddtlNtryInf,
                    $details ? implode(' ', array_map('strval', iterator_to_array($details->RmtInf->Ustrd ?? [], false))) : '',
                    $details ? (string) ($details->RltdPties->Cdtr->Nm ?: $details->RltdPties->Dbtr->Nm) : '',
                ]);
                $reference = array_filter([(string) $entry->AcctSvcrRef, $details ? (string) $details->Refs->EndToEndId : '']);

                if ($booked === '') {
                    throw ValidationException::withMessages(['file' => "Entry {$n} has no booking date."]);
                }

                $rows[] = [
                    'line' => $n, 'booked_on' => $booked, 'value_date' => $value, 'amount' => $signed($entry->Amt, $entry->CdtDbtInd),
                    'reference' => implode(' ', array_diff($reference, ['NOTPROVIDED'])), 'description' => trim(implode(' ', $text)), 'balance' => null,
                    'raw' => ['ref' => (string) $entry->AcctSvcrRef],
                ];
            }
        }

        return ['parser' => 'camt053', 'rows' => $rows, 'opening' => $opening, 'closing' => $closing, 'text' => mb_substr($xml, 0, 20000)];
    }

    // ---- PDF ------------------------------------------------------------------------------------

    /** Text first. If the text does not give movements that add up, and AI help is switched on, the AI reads it. */
    private function pdf(UploadedFile $file): array
    {
        try {
            $text = (new PdfParser)->parseFile($file->getRealPath())->getText();
        } catch (Throwable) {
            $text = '';
        }

        $result = $this->pdfText($text);
        $addsUp = $result['rows'] !== [] && ($result['opening'] === null || $result['closing'] === null
            || $result['closing'] === $result['opening'] + array_sum(array_column($result['rows'], 'amount')));

        if (! $addsUp && $this->ai->enabled()) {
            $read = $this->ai->readStatement($file, $text);
            if ($read !== null) {
                return $read + ['parser' => 'pdf_ai', 'text' => $text];
            }
        }

        if ($result['rows'] === []) {
            throw ValidationException::withMessages(['file' => 'No movements could be read from this PDF'
                .($this->ai->enabled() ? '.' : '. It may be a scan. Download the statement as CSV, Excel, MT940 or CAMT.053 instead, or switch on AI help in Settings.')]);
        }

        return $result;
    }

    /** A statement line starts with a date and ends with the amount and, on most banks, the running balance. */
    public function pdfText(string $text): array
    {
        $rows = [];
        $opening = $closing = null;
        $previous = null;
        $n = 0;

        foreach (preg_split('/\r\n|\r|\n/', $text) as $i => $line) {
            $line = trim(preg_replace('/[ \t]+/', ' ', $line));
            preg_match_all('/'.self::NUMBER.'/', $line, $numbers);
            $numbers = $numbers[0];

            if (preg_match('/opening balance|balance brought forward|balance b\/f|previous balance/i', $line) && $numbers !== []) {
                $opening ??= $this->signed(end($numbers));
                $previous ??= $opening;

                continue;
            }
            if (preg_match('/closing balance|balance carried forward|balance c\/f/i', $line) && $numbers !== []) {
                $closing = $this->signed(end($numbers));

                continue;
            }

            if (! preg_match('/^'.self::DATE.'\s+(?:'.self::DATE.'\s+)?(.*)$/', $line, $m) || $numbers === []) {
                // A line with no date continues the description of the movement above it.
                if ($rows !== [] && $numbers === [] && $line !== '' && mb_strlen($line) < 120 && ! preg_match('/^page \d|statement|balance/i', $line)) {
                    $rows[count($rows) - 1]['description'] = trim($rows[count($rows) - 1]['description'].' '.$line);
                }

                continue;
            }

            try {
                $booked = $this->pdfDate($m[1]);
                $value = $m[2] !== '' ? $this->pdfDate($m[2]) : null;
            } catch (Throwable) {
                continue;
            }

            $balance = count($numbers) >= 2 ? $this->signed(end($numbers)) : null;
            $amount = abs($this->signed($numbers[count($numbers) - (count($numbers) >= 2 ? 2 : 1)]));
            $marker = $numbers[count($numbers) - (count($numbers) >= 2 ? 2 : 1)];
            $description = trim(preg_replace('/'.self::NUMBER.'/', '', $m[3]));

            // The running balance says which way the money went; without one, the bank's own marker does.
            if ($balance !== null && $previous !== null && abs($balance - $previous) === $amount) {
                $amount = $balance - $previous;
            } elseif (preg_match('/DR|Dr|^\(|^-|-$/', $marker)) {
                $amount = -$amount;
            }
            if ($amount === 0) {
                continue;
            }

            $previous = $balance ?? ($previous !== null ? $previous + $amount : null);
            $rows[] = ['line' => ++$n, 'booked_on' => $booked, 'value_date' => $value, 'amount' => $amount, 'reference' => '', 'description' => $description, 'balance' => $balance, 'raw' => ['text' => $line]];
        }

        return ['parser' => 'pdf_text', 'rows' => $rows, 'opening' => $opening, 'closing' => $closing ?? ($rows !== [] ? end($rows)['balance'] : null), 'text' => mb_substr($text, 0, 40000)];
    }

    private function signed(string $number): int
    {
        $negative = (bool) preg_match('/^\(|^-|-$|DR|Dr/', trim($number));
        $fils = Money::fils(preg_replace('/[^0-9.]/', '', $number));

        return $negative ? -$fils : $fils;
    }

    private function pdfDate(string $value): string
    {
        foreach (['Y-m-d', 'd/m/Y', 'd-m-Y', 'd.m.Y', 'd M Y', 'd-M-Y', 'd-M-y', 'd/m/y', 'd M y', 'd F Y'] as $format) {
            try {
                $date = CarbonImmutable::createFromFormat('!'.$format, $value);
            } catch (Throwable) {
                continue;
            }
            if ($date !== false && strcasecmp($date->format($format), $value) === 0) {
                return $date->toDateString();
            }
        }

        throw new \InvalidArgumentException("Unreadable date {$value}");
    }
}
