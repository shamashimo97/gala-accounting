<?php

namespace App\Services\Expenses;

use App\Enums\VatTreatment;
use App\Models\CompanyExpense;
use App\Services\Vat\InputVatClaims;
use App\Support\Money;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The company expense register (Owner, 2026-12-19): every posted company expense under its permanent
 * purchase register number, with the VAT return its input VAT is claimed in, whether that return is filed,
 * and its corporate tax treatment. For the VAT return, corporate tax and an FTA audit.
 */
class ExpenseRegister
{
    public function __construct(private InputVatClaims $claims) {}

    /** @param  array<string, mixed>  $filters  claim_period, claim_status, from, to (invoice dates), year */
    public function rows(array $filters = []): Collection
    {
        $expenses = CompanyExpense::whereNotNull('register_no')
            ->with(['supplier', 'lines', 'journalEntry.reversal', 'attachments' => fn ($q) => $q->current()])
            ->when($filters['claim_period'] ?? null, fn ($q, $p) => $q->where('vat_claim_period', $p))
            ->when($filters['from'] ?? null, fn ($q, $d) => $q->where('invoice_date', '>=', $d))
            ->when($filters['to'] ?? null, fn ($q, $d) => $q->where('invoice_date', '<=', $d.' 23:59:59'))
            ->when($filters['year'] ?? null, fn ($q, $y) => $q->whereYear('invoice_date', (int) $y))
            ->orderBy('register_no')->get();

        return $expenses->map(function (CompanyExpense $e) {
            $status = $this->claims->status($e);
            $recoverable = $this->claims->recoverable($e);
            $blocked = (int) $e->lines->filter(fn ($l) => $l->vat_treatment === VatTreatment::StandardNonRecoverable)->sum(fn ($l) => Money::fils($l->vat));
            $cost = Money::fils($e->net) + $blocked;
            $deductible = match ($e->ct_treatment) {
                'entertainment_50' => intdiv($cost, 2),
                'non_deductible' => 0,
                default => $cost,
            };

            return [
                'expense' => $e, 'register_no' => $e->register_no, 'registered_at' => $e->registered_at,
                'invoice_date' => $e->invoice_date?->toDateString(), 'received_on' => $e->received_on?->toDateString(), 'posted_on' => $e->posted_on?->toDateString(),
                'supplier' => $e->supplier->name, 'trn' => $e->supplier->trn, 'invoice_no' => $e->supplier_invoice_no,
                'net' => Money::fils($e->net), 'vat' => Money::fils($e->vat), 'gross' => Money::fils($e->gross), 'recoverable' => $recoverable,
                'claim_period' => $e->vat_claim_period, 'claim_basis' => $e->vat_claim_basis, 'status' => $status,
                'ct_year' => $e->invoice_date?->year, 'ct_treatment' => $e->ct_treatment, 'ct_deductible' => $e->status === CompanyExpense::REVERSED ? 0 : $deductible,
                'paid_on' => $e->paid_on?->toDateString(), 'unpaid_too_long' => $this->claims->unpaidTooLong($e),
                'has_invoice' => $e->attachments->isNotEmpty(), 'source_url' => $e->source_url, 'reversed' => $e->status === CompanyExpense::REVERSED,
            ];
        })->when($filters['claim_status'] ?? null, fn ($rows, $s) => $rows->filter(fn ($r) => $r['status']['key'] === $s)->values());
    }

    /** Totals of input VAT per claim status. @return array<string, int> */
    public function summary(Collection $rows): array
    {
        $out = ['scheduled' => 0, 'filed' => 0, 'disclosure' => 0, 'claimed_outside' => 0, 'unpaid_too_long' => 0];
        foreach ($rows as $r) {
            if (isset($out[$r['status']['key']])) {
                $out[$r['status']['key']] += $r['recoverable'];
            }
            if ($r['unpaid_too_long']) {
                $out['unpaid_too_long'] += $r['recoverable'];
            }
        }

        return $out;
    }

    /**
     * [RULE] Numbering check: the register runs PUR-000001 upwards with no gap and no duplicate, every number
     * was issued in recording order, and no posted expense is missing a number.
     *
     * @return list<string> problems; empty when all is in order
     */
    public function numberingProblems(): array
    {
        $problems = [];
        $rows = CompanyExpense::whereNotNull('register_no')->orderBy('register_no')->get(['id', 'register_no', 'registered_at', 'ref']);
        $last = (int) DB::table('journal_counters')->where('series', 'PUR')->value('last_number');

        $expected = 1;
        $previous = null;
        foreach ($rows as $row) {
            $n = (int) substr($row->register_no, 4);
            if ($n > $expected) {
                $problems[] = $n - $expected === 1 ? sprintf('PUR-%06d is missing.', $expected) : sprintf('PUR-%06d to PUR-%06d are missing.', $expected, $n - 1);
            }
            if ($previous && $row->registered_at && $previous->registered_at && $row->registered_at->lessThan($previous->registered_at)) {
                $problems[] = "{$row->register_no} was recorded before {$previous->register_no}.";
            }
            $expected = $n + 1;
            $previous = $row;
        }
        if ($last > $expected - 1) {
            $problems[] = $last - ($expected - 1) === 1 ? sprintf('PUR-%06d was issued but is not on any expense.', $last) : sprintf('PUR-%06d to PUR-%06d were issued but are not on any expense.', $expected, $last);
        }
        $missing = CompanyExpense::whereIn('status', [CompanyExpense::POSTED, CompanyExpense::REVERSED])->whereNull('register_no')->pluck('ref');
        foreach ($missing as $ref) {
            $problems[] = "{$ref} is posted but has no register number.";
        }

        return $problems;
    }

    public function csv(Collection $rows): string
    {
        $h = fopen('php://temp', 'r+');
        fputcsv($h, ['Register no', 'Recorded at', 'Draft ref', 'Supplier', 'Supplier TRN', 'Supplier invoice no', 'Invoice date', 'Received on', 'Posted on',
            'Net AED', 'VAT AED', 'Total AED', 'Recoverable VAT AED', 'VAT claim period', 'VAT claim status', 'Claim note', 'Paid on',
            'CT year', 'CT treatment', 'CT deductible AED', 'Invoice attached', 'Bill link']);
        foreach ($rows as $r) {
            fputcsv($h, [$r['register_no'], $r['registered_at']?->format('Y-m-d H:i'), $r['expense']->ref, $r['supplier'], $r['trn'], $r['invoice_no'], $r['invoice_date'], $r['received_on'], $r['posted_on'],
                Money::decimal($r['net']), Money::decimal($r['vat']), Money::decimal($r['gross']), Money::decimal($r['recoverable']), $r['claim_period'], $r['status']['label'], $r['expense']->vat_claim_note, $r['paid_on'],
                $r['ct_year'], ExpenseService::CT_TREATMENTS[$r['ct_treatment']] ?? $r['ct_treatment'], Money::decimal($r['ct_deductible']), $r['has_invoice'] ? 'yes' : 'no', $r['source_url']]);
        }
        rewind($h);

        return stream_get_contents($h);
    }
}
