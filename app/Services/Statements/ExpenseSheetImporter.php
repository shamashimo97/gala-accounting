<?php

namespace App\Services\Statements;

use App\Models\AuditLog;
use App\Models\OwnerExpense;
use App\Models\Property;
use App\Models\User;
use App\Services\MasterData\PropertyMatcher;
use App\Support\Money;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeInterface;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use OpenSpout\Reader\XLSX\Reader as XlsxReader;
use Throwable;

/**
 * Reads an expense sheet or a building SOA (CSV / XLSX) and allocates each line to a property.
 * Lines whose property is certain (ID, building + unit, full name) are ticked; the rest wait
 * for a person to confirm. Nothing is saved until the reviewed lines are applied.
 */
class ExpenseSheetImporter
{
    private const HEADERS = [
        'date' => ['date', 'txn date', 'transaction date', 'invoice date', 'posting date', 'value date', 'doc date', 'bill date'],
        'concept' => ['description', 'details', 'detail', 'concept', 'particulars', 'narration', 'item', 'expense', 'remarks', 'memo', 'service', 'charge'],
        'amount' => ['amount', 'total', 'amount aed', 'aed', 'net amount', 'total amount', 'value', 'cost', 'gross'],
        'debit' => ['debit', 'dr', 'debit aed', 'charges'],
        'credit' => ['credit', 'cr', 'credit aed', 'payments', 'payment'],
        'category' => ['category', 'type', 'expense type', 'account'],
        'property' => ['property', 'property id', 'id', 'unit', 'unit no', 'unit number', 'apartment', 'apt', 'flat', 'building', 'tower', 'listing', 'location', 'villa', 'property name'],
    ];

    public function __construct(private PropertyMatcher $matcher) {}

    /**
     * @return array{file: string, header_row: int, columns: array<string, list<int>>, sheet_property: ?array, rows: list<array>}
     */
    public function read(UploadedFile $file, ?Property $forProperty = null): array
    {
        $table = $this->table($file);
        [$headerAt, $columns] = $this->header($table);

        if (! isset($columns['date']) || (! isset($columns['amount']) && ! isset($columns['debit']))) {
            throw ValidationException::withMessages(['file' => 'No Date and Amount (or Debit) columns found in the first rows. Check the header row.']);
        }

        // An SOA usually names the unit above the table: use it for lines with no property column.
        $sheetMatch = $forProperty
            ? ['status' => 'exact', 'property' => $forProperty, 'candidates' => [$forProperty], 'reason' => 'Chosen on upload']
            : ($headerAt > 0 ? $this->matcher->match(implode(' ', array_map(fn ($r) => implode(' ', $r), array_slice($table, 0, $headerAt)))) : null);

        $rows = [];
        foreach (array_slice($table, $headerAt + 1, preserve_keys: true) as $i => $cells) {
            $date = $this->date($this->cells($cells, $columns['date'] ?? []));
            $amount = $this->amount($cells, $columns);
            if ($date === null || $amount === null || $amount === 0) {
                continue; // blanks, totals, opening balances
            }

            $concept = trim($this->cells($cells, $columns['concept'] ?? [])) ?: 'Expense';
            $propertyText = trim($this->cells($cells, $columns['property'] ?? []));
            $match = $propertyText !== '' ? $this->matcher->match($propertyText) : null;
            if ($match === null || $match['status'] === 'none') {
                $fromConcept = $this->matcher->match($concept);
                $match = $fromConcept['status'] !== 'none' ? $fromConcept : ($sheetMatch ?? $match ?? $fromConcept);
            }

            $rows[] = [
                'line' => $i + 1,
                'date' => $date,
                'concept' => mb_substr($concept, 0, 255),
                'category' => mb_substr(trim($this->cells($cells, $columns['category'] ?? [])), 0, 100) ?: null,
                'amount' => $amount, // fils; > 0 = charge to the owner, < 0 = credit / payment
                'property_text' => $propertyText,
                'status' => $match['status'],
                'reason' => $match['reason'],
                'property_id' => $match['property']?->id,
                'candidate_ids' => array_map(fn ($p) => $p->id, $match['candidates']),
            ];
        }

        return [
            'file' => $file->getClientOriginalName(),
            'header_row' => $headerAt + 1,
            'columns' => $columns,
            'sheet_property' => $sheetMatch && $sheetMatch['status'] === 'exact' ? $sheetMatch['property']->id : null,
            'rows' => $rows,
        ];
    }

    /**
     * Save the ticked lines as owner expenses. $choices: line => property_id (0/blank = skip).
     *
     * @return array{created: int, duplicates: int, skipped: int}
     */
    public function apply(array $sheet, array $choices, User $by): array
    {
        $c = ['created' => 0, 'duplicates' => 0, 'skipped' => 0];
        $ids = Property::pluck('id')->flip();

        DB::transaction(function () use ($sheet, $choices, $by, $ids, &$c) {
            foreach ($sheet['rows'] as $row) {
                $propertyId = (int) ($choices[$row['line']] ?? 0);
                if ($propertyId === 0 || ! $ids->has($propertyId) || $row['amount'] <= 0) {
                    $c['skipped']++;

                    continue;
                }

                $amount = Money::decimal(-$row['amount']); // a charge to the owner
                $exists = OwnerExpense::where('property_id', $propertyId)->whereDate('expense_date', $row['date'])
                    ->where('amount', $amount)->where('concept', $row['concept'])->exists();
                if ($exists) {
                    $c['duplicates']++;

                    continue;
                }

                $expense = OwnerExpense::create([
                    'property_id' => $propertyId, 'expense_date' => $row['date'], 'concept' => $row['concept'],
                    'category' => $row['category'], 'amount' => $amount, 'source' => 'sheet', 'created_by' => $by->id,
                    'payload' => ['file' => $sheet['file'], 'line' => $row['line'], 'match' => $row['status'], 'reason' => $row['reason'],
                        'confirmed_by_hand' => $row['status'] !== 'exact' || $row['property_id'] !== $propertyId],
                ]);
                AuditLog::record('owner_expense.imported', $expense, meta: ['file' => $sheet['file'], 'line' => $row['line'], 'match' => $row['status']], userId: $by->id);
                $c['created']++;
            }
        });

        return $c;
    }

    // ---- reading -------------------------------------------------------------------------------

    /** @return list<list<string>> */
    private function table(UploadedFile $file): array
    {
        $ext = strtolower($file->getClientOriginalExtension());
        $head = (string) file_get_contents($file->getRealPath(), false, null, 0, 2);

        if ($head === 'PK' || $ext === 'xlsx') {
            $table = [];
            try {
                $reader = new XlsxReader;
                $reader->open($file->getRealPath());
                foreach ($reader->getSheetIterator() as $sheet) {
                    foreach ($sheet->getRowIterator() as $row) {
                        $table[] = array_map(fn ($v) => $v instanceof DateTimeInterface ? $v->format('Y-m-d') : (is_float($v) ? rtrim(rtrim(number_format($v, 4, '.', ''), '0'), '.') : (string) $v), $row->toArray());
                    }
                    break;
                }
                $reader->close();
            } catch (Throwable $e) {
                throw ValidationException::withMessages(['file' => 'This spreadsheet cannot be read: '.$e->getMessage()]);
            }

            return $table;
        }

        $handle = fopen($file->getRealPath(), 'r');
        $first = (string) fgets($handle);
        rewind($handle);
        $delimiter = substr_count($first, ';') > substr_count($first, ',') ? ';' : (substr_count($first, "\t") > substr_count($first, ',') ? "\t" : ',');
        $table = [];
        while (($cells = fgetcsv($handle, null, $delimiter, '"', '')) !== false) {
            $table[] = array_map(fn ($v) => (string) $v, $cells);
        }
        fclose($handle);

        return $table;
    }

    /** First row in the top 15 that names at least two known columns. */
    private function header(array $table): array
    {
        foreach (array_slice($table, 0, 15, true) as $i => $cells) {
            $columns = [];
            foreach ($cells as $col => $cell) {
                $name = PropertyMatcher::norm(preg_replace('/^\xEF\xBB\xBF/', '', (string) $cell));
                foreach (self::HEADERS as $field => $names) {
                    if ($name !== '' && in_array($name, $names, true)) {
                        $columns[$field][] = $col;
                        break;
                    }
                }
            }
            if (count($columns) >= 2 && isset($columns['date'])) {
                return [$i, $columns];
            }
        }

        throw ValidationException::withMessages(['file' => 'No header row found. The sheet needs at least a Date column and an Amount (or Debit) column.']);
    }

    private function cells(array $cells, array $cols): string
    {
        return implode(' ', array_filter(array_map(fn ($c) => trim((string) ($cells[$c] ?? '')), $cols), fn ($v) => $v !== ''));
    }

    private function date(string $v): ?string
    {
        $v = trim($v);
        if ($v === '') {
            return null;
        }
        if (is_numeric($v) && (float) $v > 20000 && (float) $v < 80000) { // Excel serial
            return CarbonImmutable::create(1899, 12, 30)->addDays((int) $v)->toDateString();
        }
        foreach (['Y-m-d', 'd/m/Y', 'd-m-Y', 'd.m.Y', 'd/m/y', 'd-M-Y', 'd-M-y', 'd M Y', 'd F Y', 'M d, Y', 'Y/m/d'] as $format) {
            $d = DateTimeImmutable::createFromFormat('!'.$format, $v);
            $errors = DateTimeImmutable::getLastErrors();
            if ($d !== false && ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0))) {
                return $d->format('Y-m-d');
            }
        }

        return null;
    }

    /** In fils: > 0 = a charge, < 0 = a credit. */
    private function amount(array $cells, array $columns): ?int
    {
        $num = function (string $v): ?int {
            $v = trim(str_ireplace(['aed', ','], '', $v));
            $negative = str_starts_with($v, '(') && str_ends_with($v, ')');
            $v = trim($v, '() ');

            return is_numeric($v) ? ($negative ? -1 : 1) * Money::fils($v) : null;
        };

        if (isset($columns['debit']) || isset($columns['credit'])) {
            $dr = $num($this->cells($cells, $columns['debit'] ?? [])) ?? 0;
            $cr = $num($this->cells($cells, $columns['credit'] ?? [])) ?? 0;
            if ($dr !== 0 || $cr !== 0) {
                return abs($dr) - abs($cr);
            }
        }

        return isset($columns['amount']) ? $num($this->cells($cells, [$columns['amount'][0]])) : null;
    }
}
