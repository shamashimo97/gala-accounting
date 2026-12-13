<?php

namespace App\Services\Vat;

use App\Models\Landlord;
use App\Support\Money;

/**
 * Checks an FTA Audit File before it leaves the building: the seven tables are there, totals equal
 * the sums of their lines, the general ledger balances, every tax code is valid, every TRN has 15
 * digits, and no contact details appear anywhere.
 */
class FafValidator
{
    private const CODES = ['SR', 'ZR', 'EX', 'OA', 'RC', 'IM'];

    /**
     * @return array{ok: bool, problems: list<string>, tables: array<string, int>, totals: array<string, mixed>}
     */
    public function validate(string $content): array
    {
        $problems = [];
        $tables = $this->parse($content, $problems);

        foreach (FafGenerator::TABLES as $name => $columns) {
            if (! isset($tables[$name])) {
                $problems[] = "The table \"{$name}\" is missing.";
            }
        }
        if ($problems !== []) {
            return ['ok' => false, 'problems' => $problems, 'tables' => array_map('count', $tables), 'totals' => []];
        }

        $sum = fn (string $table, string $column) => array_sum(array_map(fn ($r) => $this->fils($r[$column], "{$table}.{$column}", $problems), $tables[$table]));
        $one = fn (string $table) => $tables[$table][0] ?? [];
        $totals = [];

        // Totals equal the sums of the lines.
        foreach ([['Purchase Listing', 'PurchaseValueAED', 'PurchaseTotalAED'], ['Supply Listing', 'SupplyValueAED', 'SupplyTotalAED']] as [$table, $value, $total]) {
            $t = $one("{$table} Total");
            $checks = [[$value, $total], ['VATValueAED', 'VATTotalAED']];

            foreach ($checks as [$column, $totalColumn]) {
                $lines = $sum($table, $column);
                if ($lines !== $this->fils($t[$totalColumn] ?? '', "{$table} Total.{$totalColumn}", $problems)) {
                    $problems[] = "{$table}: {$totalColumn} is ".($t[$totalColumn] ?? 'missing').' but the lines add up to '.Money::decimal($lines).'.';
                }
                $totals[$table][$totalColumn] = Money::decimal($lines);
            }
            if ((int) ($t['TransactionCountTotal'] ?? -1) !== count($tables[$table])) {
                $problems[] = "{$table}: the total says ".($t['TransactionCountTotal'] ?? 'nothing').' lines, the table has '.count($tables[$table]).'.';
            }

            // By tax code, so the file can be compared with the boxes of the return.
            foreach ($tables[$table] as $row) {
                $code = $row['TaxCode'];
                $totals[$table]['by_code'][$code]['value'] = Money::decimal(Money::fils($totals[$table]['by_code'][$code]['value'] ?? '0') + $this->fils($row[$value], '', $problems));
                $totals[$table]['by_code'][$code]['vat'] = Money::decimal(Money::fils($totals[$table]['by_code'][$code]['vat'] ?? '0') + $this->fils($row['VATValueAED'], '', $problems));
            }
        }

        // The general ledger balances, and its totals are true.
        [$debit, $credit] = [$sum('General Ledger', 'Debit'), $sum('General Ledger', 'Credit')];
        $gl = $one('GL Total');
        if ($debit !== $credit) {
            $problems[] = 'General Ledger: debits '.Money::decimal($debit).' do not equal credits '.Money::decimal($credit).'.';
        }
        if ($debit !== $this->fils($gl['TotalDebit'] ?? '', 'GL Total.TotalDebit', $problems) || $credit !== $this->fils($gl['TotalCredit'] ?? '', 'GL Total.TotalCredit', $problems)) {
            $problems[] = 'GL Total does not equal the sum of the General Ledger lines.';
        }
        if ((int) ($gl['TransactionCountTotal'] ?? -1) !== count($tables['General Ledger'])) {
            $problems[] = 'GL Total: the line count does not match the General Ledger.';
        }
        if (($gl['GLTCurrency'] ?? '') !== 'AED') {
            $problems[] = 'GL Total: the currency is not AED.';
        }
        $totals['General Ledger'] = ['TotalDebit' => Money::decimal($debit), 'TotalCredit' => Money::decimal($credit)];

        // Tax codes and TRNs.
        foreach (['Purchase Listing' => ['SupplierTRN', 'SupplierCountry'], 'Supply Listing' => ['CustomerTRN', 'CustomerCountry']] as $table => [$trn, $country]) {
            foreach ($tables[$table] as $i => $row) {
                $at = "{$table} line ".($i + 1)." ({$row['InvoiceNo']})";

                if (! in_array($row['TaxCode'], self::CODES, true)) {
                    $problems[] = "{$at}: \"{$row['TaxCode']}\" is not a valid tax code.";
                }
                if ($row[$trn] !== '' && ! preg_match('/^\d{15}$/', $row[$trn])) {
                    $problems[] = "{$at}: the TRN \"{$row[$trn]}\" does not have 15 digits.";
                }
                if ($row[$trn] !== '' && strlen($row[$country]) === 2 && strtoupper($row[$country]) !== 'AE') {
                    $problems[] = "{$at}: a UAE TRN is given for a counterparty in {$row[$country]}.";
                }
            }
        }
        $company = $one('Company Information');
        if (! preg_match('/^\d{15}$/', $company['TRN'] ?? '')) {
            $problems[] = 'Company Information: the TRN is missing or does not have 15 digits.';
        }
        if (($company['PeriodStart'] ?? '') > ($company['PeriodEnd'] ?? '')) {
            $problems[] = 'Company Information: the period starts after it ends.';
        }

        // No contact details anywhere: names and TRNs only.
        if (preg_match_all('/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i', $content, $m)) {
            $problems[] = 'The file contains '.count($m[0]).' email address(es). Contact details do not belong in an audit file.';
        }
        $squeezed = preg_replace('/[\s()+-]/', '', $content);
        foreach (Landlord::whereNotNull('phone')->pluck('phone') as $phone) {
            $digits = preg_replace('/\D/', '', $phone);
            if (strlen($digits) >= 7 && str_contains($squeezed, $digits)) {
                $problems[] = 'The file contains a landlord\'s phone number. Contact details do not belong in an audit file.';
                break;
            }
        }

        return ['ok' => $problems === [], 'problems' => array_values(array_unique($problems)), 'tables' => array_map('count', $tables), 'totals' => $totals];
    }

    /** @return array<string, list<array<string, string>>> table name => rows keyed by column */
    private function parse(string $content, array &$problems): array
    {
        $tables = [];
        $current = null;
        $columns = null;

        foreach (preg_split('/\r\n|\n/', $content) as $n => $line) {
            if (trim($line) === '') {
                $current = $columns = null;

                continue;
            }
            $cells = str_getcsv($line, ',', '"', '');

            if ($current === null) {
                $current = $cells[0];
                $tables[$current] = [];
            } elseif ($columns === null) {
                $columns = $cells;
                if (isset(FafGenerator::TABLES[$current]) && $columns !== FafGenerator::TABLES[$current]) {
                    $problems[] = "The columns of \"{$current}\" are not the ones the FTA asks for.";
                }
            } elseif (count($cells) !== count($columns)) {
                $problems[] = "{$current}, file line ".($n + 1).': '.count($cells).' fields where '.count($columns).' are expected (a stray comma?).';
            } else {
                $tables[$current][] = array_combine($columns, $cells);
            }
        }

        return $tables;
    }

    private function fils(string $value, string $where, array &$problems): int
    {
        if (! preg_match('/^-?\d+(\.\d{1,2})?$/', $value)) {
            if ($where !== '') {
                $problems[] = "{$where}: \"{$value}\" is not an amount.";
            }

            return 0;
        }

        return Money::fils($value);
    }
}
