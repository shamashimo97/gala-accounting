<?php

namespace App\Services\Vat;

use App\Enums\DocumentType;
use App\Models\Account;
use App\Models\Company;
use App\Models\CompanyExpense;
use App\Models\Document;
use App\Models\JournalEntry;
use App\Models\Landlord;
use App\Services\Ledger\LedgerReports;
use App\Support\Dubai;
use App\Support\Money;
use Illuminate\Validation\ValidationException;

/**
 * The FTA Audit File (FAF): one CSV holding the seven tables the FTA asks for, for any date range.
 *
 * One file per taxable person: Gala Guests (its own supplies, purchases and general ledger), or a
 * VAT-registered landlord (the supplies Gala Guests issued as the landlord's agent, the management
 * fees charged to the landlord, and the landlord's sub-ledger).
 *
 * Counterparties appear by name and TRN only. A landlord's phone, email and ID number and a guest's
 * contact details are never read here.
 */
class FafGenerator
{
    public const VERSION = 'FAFv1.0.0';

    public const PRODUCT = 'Gala Guests Accounting 1.0';

    public const TABLES = [
        'Company Information' => ['TaxablePersonNameEn', 'TaxablePersonNameAr', 'TRN', 'TaxAgencyName', 'TAN', 'TaxAgentName', 'TAAN', 'PeriodStart', 'PeriodEnd', 'FAFCreationDate', 'ProductVersion', 'FAFVersion'],
        'Purchase Listing' => ['SupplierName', 'SupplierCountry', 'SupplierTRN', 'InvoiceDate', 'InvoiceNo', 'PermitNo', 'TransactionID', 'LineNo', 'ProductDescription', 'PurchaseValueAED', 'VATValueAED', 'TaxCode', 'FCYCode', 'PurchaseFCY', 'VATFCY'],
        'Purchase Listing Total' => ['PurchaseTotalAED', 'VATTotalAED', 'TransactionCountTotal'],
        'Supply Listing' => ['CustomerName', 'CustomerCountry', 'CustomerTRN', 'InvoiceDate', 'InvoiceNo', 'TransactionID', 'LineNo', 'ProductDescription', 'SupplyValueAED', 'VATValueAED', 'TaxCode', 'Country', 'FCYCode', 'SupplyFCY', 'VATFCY'],
        'Supply Listing Total' => ['SupplyTotalAED', 'VATTotalAED', 'TransactionCountTotal'],
        'General Ledger' => ['TransactionDate', 'AccountID', 'AccountName', 'TransactionDescription', 'Name', 'TransactionID', 'SourceDocumentID', 'SourceType', 'Debit', 'Credit', 'Balance'],
        'GL Total' => ['TotalDebit', 'TotalCredit', 'TransactionCountTotal', 'GLTCurrency'],
    ];

    public function __construct(private LedgerReports $reports) {}

    /** @return array{name: string, content: string} */
    public function generate(string $from, string $to, ?Landlord $landlord = null): array
    {
        foreach ([$from, $to] as $date) {
            if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
                throw ValidationException::withMessages(['from' => 'Dates must be given as YYYY-MM-DD.']);
            }
        }
        if ($from > $to) {
            throw ValidationException::withMessages(['from' => 'The start date is after the end date.']);
        }
        if ($landlord && ! $landlord->vat_registered) {
            throw ValidationException::withMessages(['landlord_id' => 'An audit file is produced for a taxable person. This landlord is not VAT-registered.']);
        }

        $company = Company::current();
        $purchases = $landlord ? $this->landlordPurchases($landlord, $company, $from, $to) : $this->galaPurchases($from, $to);
        $supplies = $landlord ? $this->landlordSupplies($landlord, $from, $to) : $this->galaSupplies($from, $to);
        $ledger = $this->generalLedger($landlord, $from, $to);

        $sum = fn (array $rows, int $column) => Money::decimal(array_sum(array_map(fn ($r) => Money::fils($r[$column]), $rows)));

        $tables = [
            'Company Information' => [[
                $landlord ? $landlord->legal_name : $company->legal_name, $landlord ? '' : $company->legal_name_ar, $landlord ? $landlord->trn : $company->trn,
                $landlord ? '' : $company->tax_agency_name, $landlord ? '' : $company->tan, $landlord ? '' : $company->tax_agent_name, $landlord ? '' : $company->taan,
                $from, $to, Dubai::today()->toDateString(), self::PRODUCT, self::VERSION,
            ]],
            'Purchase Listing' => $purchases,
            'Purchase Listing Total' => [[$sum($purchases, 9), $sum($purchases, 10), count($purchases)]],
            'Supply Listing' => $supplies,
            'Supply Listing Total' => [[$sum($supplies, 8), $sum($supplies, 9), count($supplies)]],
            'General Ledger' => $ledger,
            'GL Total' => [[$sum($ledger, 8), $sum($ledger, 9), count($ledger), 'AED']],
        ];

        $out = [];
        foreach (self::TABLES as $name => $columns) {
            $out[] = $this->row([$name]);
            $out[] = $this->row($columns);
            foreach ($tables[$name] as $row) {
                $out[] = $this->row($row);
            }
            $out[] = '';
        }

        return [
            'name' => sprintf('FAF_%s_%s_%s.csv', $landlord?->code ?? 'GalaGuests', str_replace('-', '', $from), str_replace('-', '', $to)),
            'content' => implode("\r\n", $out),
        ];
    }

    // ---- Gala Guests --------------------------------------------------------------------------

    private function galaPurchases(string $from, string $to): array
    {
        $rows = [];
        $expenses = CompanyExpense::whereIn('status', [CompanyExpense::POSTED, CompanyExpense::REVERSED])
            ->with(['lines', 'supplier', 'journalEntry.reversal'])->orderBy('posted_on')->orderBy('id')->get();

        foreach ($expenses as $expense) {
            $events = [[$expense->posted_on?->format('Y-m-d'), 1, $expense->journalEntry?->ref]];
            if ($expense->status === CompanyExpense::REVERSED && $expense->journalEntry?->reversal) {
                $events[] = [$expense->journalEntry->reversal->entry_date->format('Y-m-d'), -1, $expense->journalEntry->reversal->ref];
            }

            foreach ($events as [$date, $sign, $transaction]) {
                if ($date === null || $date < $from || $date > $to) {
                    continue;
                }
                $foreign = $expense->currency !== 'AED';

                foreach ($expense->lines->values() as $i => $line) {
                    $rows[] = [
                        $expense->supplier->name, $this->country($expense->supplier->country, $expense->supplier->emirate), $expense->supplier->trn,
                        $expense->invoice_date?->format('Y-m-d') ?? $date, $expense->supplier_invoice_no, '', $transaction ?? $expense->ref, $i + 1, $line->description,
                        Money::decimal($sign * Money::fils($line->net)), Money::decimal($sign * Money::fils($line->vat)), $this->code($line->tax_code),
                        $foreign ? $expense->currency : '', $foreign ? Money::decimal($sign * Money::fils($line->net_fcy)) : '', $foreign ? Money::decimal($sign * Money::fils($line->vat_fcy)) : '',
                    ];
                }
            }
        }

        return $rows;
    }

    private function galaSupplies(string $from, string $to): array
    {
        $documents = Document::whereIn('type', [DocumentType::TaxInvoiceFee, DocumentType::CreditNoteFee])->whereBetween('issue_date', [$from, $to.' 23:59:59'])
            ->with(['lines', 'landlord'])->orderBy('issue_date')->orderBy('id')->get();
        $transactions = $this->transactions($documents->pluck('id')->all(), Account::GALA);
        $rows = [];

        foreach ($documents as $document) {
            $sign = $document->type === DocumentType::CreditNoteFee ? -1 : 1;

            foreach ($document->lines->values() as $i => $line) {
                $rows[] = [
                    $document->landlord->legal_name, '', $document->landlord->trn, $document->issue_date->format('Y-m-d'), $document->serial,
                    $transactions[$document->id] ?? $document->serial, $i + 1, $line->description,
                    Money::decimal($sign * Money::fils($line->net)), Money::decimal($sign * Money::fils($line->vat)), $this->code($line->tax_code), 'AE', '', '', '',
                ];
            }
        }

        return $rows;
    }

    // ---- A VAT-registered landlord ------------------------------------------------------------

    private function landlordSupplies(Landlord $landlord, string $from, string $to): array
    {
        $documents = Document::whereIn('type', [DocumentType::TaxInvoiceGuest, DocumentType::CreditNoteGuest])->where('landlord_id', $landlord->id)
            ->whereBetween('issue_date', [$from, $to.' 23:59:59'])->with(['lines', 'reservation'])->orderBy('issue_date')->orderBy('id')->get();
        $transactions = $this->transactions($documents->pluck('id')->all(), Account::LANDLORD);
        $rows = [];

        foreach ($documents as $document) {
            $sign = $document->type === DocumentType::CreditNoteGuest ? -1 : 1;

            foreach ($document->lines->values() as $i => $line) {
                $rows[] = [
                    filled($document->reservation?->guest_name) ? $document->reservation->guest_name : 'Guest', '', '', $document->issue_date->format('Y-m-d'), $document->serial,
                    $transactions[$document->id] ?? $document->serial, $i + 1, $line->description,
                    Money::decimal($sign * Money::fils($line->net)), Money::decimal($sign * Money::fils($line->vat)), $this->code($line->tax_code), 'AE', '', '', '',
                ];
            }
        }

        return $rows;
    }

    private function landlordPurchases(Landlord $landlord, Company $company, string $from, string $to): array
    {
        $documents = Document::whereIn('type', [DocumentType::TaxInvoiceFee, DocumentType::CreditNoteFee])->where('landlord_id', $landlord->id)
            ->whereBetween('issue_date', [$from, $to.' 23:59:59'])->with('lines')->orderBy('issue_date')->orderBy('id')->get();
        $transactions = $this->transactions($documents->pluck('id')->all(), Account::LANDLORD);
        $rows = [];

        foreach ($documents as $document) {
            $sign = $document->type === DocumentType::CreditNoteFee ? -1 : 1;

            foreach ($document->lines->values() as $i => $line) {
                $rows[] = [
                    $company->legal_name, 'Dubai', $company->trn, $document->issue_date->format('Y-m-d'), $document->serial, '',
                    $transactions[$document->id] ?? $document->serial, $i + 1, $line->description,
                    Money::decimal($sign * Money::fils($line->net)), Money::decimal($sign * Money::fils($line->vat)), $this->code($line->tax_code), '', '', '',
                ];
            }
        }

        return $rows;
    }

    // ---- General ledger -----------------------------------------------------------------------

    private function generalLedger(?Landlord $landlord, string $from, string $to): array
    {
        $entries = JournalEntry::posted()->where('book', $landlord ? Account::LANDLORD : Account::GALA)
            ->when($landlord, fn ($q) => $q->where('landlord_id', $landlord->id))->whereBetween('entry_date', [$from, $to.' 23:59:59'])
            ->with(['lines.account', 'lines.landlord', 'lines.channel', 'document'])->orderBy('entry_date')->orderBy('id')->get();

        $lines = [];
        foreach ($entries as $entry) {
            foreach ($entry->lines as $line) {
                $lines[] = [$entry, $line];
            }
        }
        usort($lines, fn ($a, $b) => [$a[1]->account->code, $a[0]->entry_date->format('Y-m-d'), $a[1]->id] <=> [$b[1]->account->code, $b[0]->entry_date->format('Y-m-d'), $b[1]->id]);

        $before = date('Y-m-d', strtotime($from.' -1 day'));
        $balances = [];
        $rows = [];

        foreach ($lines as [$entry, $line]) {
            $code = $line->account->code;
            $balances[$code] ??= $this->reports->balance($entry->book, $code, $landlord?->id, $before);
            $balances[$code] += Money::fils($line->debit) - Money::fils($line->credit);

            $rows[] = [
                $entry->entry_date->format('Y-m-d'), $code, $line->account->name, $line->description ?: $entry->description,
                $line->landlord?->legal_name ?? $line->channel?->name ?? '', $entry->ref, $entry->document?->serial ?? '', $entry->stageLabel() ?? '',
                $line->debit, $line->credit, Money::decimal($balances[$code]),
            ];
        }

        return $rows;
    }

    // ---- Helpers ------------------------------------------------------------------------------

    /** Document id => the reference of the journal that booked it, in the given set of books. */
    private function transactions(array $documentIds, string $book): array
    {
        return JournalEntry::posted()->where('book', $book)->whereIn('document_id', $documentIds)->whereNull('reverses_id')
            ->orderBy('id')->get(['document_id', 'ref'])->unique('document_id')->pluck('ref', 'document_id')->all();
    }

    private function code(?string $taxCode): string
    {
        return VatReturnBuilder::TAX_CODES[$taxCode]['faf'] ?? '';
    }

    private function country(?string $country, ?string $emirate): string
    {
        return strtoupper((string) $country) === 'AE' ? ($emirate ?: 'AE') : strtoupper((string) $country);
    }

    /** RFC 4180. Commas inside text become semicolons, as the FTA asks, and line breaks become spaces. */
    private function row(array $cells): string
    {
        return implode(',', array_map(function ($cell) {
            $cell = trim(preg_replace('/\s+/', ' ', str_replace(',', ';', (string) ($cell ?? ''))));

            return str_contains($cell, '"') ? '"'.str_replace('"', '""', $cell).'"' : $cell;
        }, $cells));
    }
}
