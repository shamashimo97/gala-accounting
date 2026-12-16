<?php

namespace App\Services\Vat;

use App\Enums\DocumentType;
use App\Models\Account;
use App\Models\Channel;
use App\Models\Company;
use App\Models\CompanyExpense;
use App\Models\Document;
use App\Models\JournalEntry;
use App\Models\Landlord;
use App\Models\Reservation;
use App\Models\VatReturn;
use App\Services\Settings;
use App\Support\Dubai;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * A VAT return laid out like the FTA's VAT201 form: Gala Guests' own, or a VAT-registered landlord's.
 *
 * Every figure is built from source lines (invoice and credit note lines, company expense lines)
 * through their tax code, and then tied out against the VAT accounts in the ledger. The two routes
 * must agree to the fil; if they do not, the return is not ready.
 *
 * [RULE] A transaction falls into the period of its tax point: the issue date of the tax invoice or
 * credit note, and the posting date of an expense.
 */
class VatReturnBuilder
{
    public const BOXES = [
        '1a' => 'Standard rated supplies in Abu Dhabi',
        '1b' => 'Standard rated supplies in Dubai',
        '1c' => 'Standard rated supplies in Sharjah',
        '1d' => 'Standard rated supplies in Ajman',
        '1e' => 'Standard rated supplies in Umm Al Quwain',
        '1f' => 'Standard rated supplies in Ras Al Khaimah',
        '1g' => 'Standard rated supplies in Fujairah',
        '2' => 'Tax Refunds provided to Tourists under the Tax Refunds for Tourists Scheme',
        '3' => 'Supplies subject to the reverse charge provisions',
        '4' => 'Zero rated supplies',
        '5' => 'Exempt supplies',
        '6' => 'Goods imported into the UAE',
        '7' => 'Adjustments to goods imported into the UAE',
        '9' => 'Standard rated expenses',
        '10' => 'Supplies subject to the reverse charge provisions',
    ];

    /**
     * The VAT201 form on EmaraTax, field by field: which columns each box takes. A box shows a value
     * to type only where the form has an input; everything else is calculated by the portal.
     * Checked 16 Dec 2026 against the form's published layout (see DECISIONS.md, D-VAT201-FORM).
     */
    public const FORM_FIELDS = [
        '1a' => ['amount', 'vat', 'adjustment'], '1b' => ['amount', 'vat', 'adjustment'], '1c' => ['amount', 'vat', 'adjustment'],
        '1d' => ['amount', 'vat', 'adjustment'], '1e' => ['amount', 'vat', 'adjustment'], '1f' => ['amount', 'vat', 'adjustment'],
        '1g' => ['amount', 'vat', 'adjustment'],
        '2' => ['amount', 'vat'],
        '3' => ['amount', 'vat'],
        '4' => ['amount'],
        '5' => ['amount'],
        '6' => ['amount', 'vat'],
        '7' => ['amount', 'vat'],
        '9' => ['amount', 'vat', 'adjustment'],
        '10' => ['amount', 'vat'],
    ];

    /** The form's own wording for the parts of the VAT201 that are not boxes 1 to 10. */
    public const FORM_TEXT = [
        'outputs' => 'VAT on Sales and All Other Outputs',
        'inputs' => 'VAT on Expenses and All Other Inputs',
        'net' => 'Net VAT Due',
        'additional' => 'Additional Reporting Requirements',
        'amount' => 'Amount (AED)',
        'vat' => 'VAT Amount (AED)',
        'recoverable' => 'Recoverable VAT Amount (AED)',
        'adjustment' => 'Adjustment (AED)',
        '8' => 'Totals',
        '11' => 'Totals',
        '12' => 'Total value of due tax for the period',
        '13' => 'Total value of recoverable tax for the period',
        '14' => 'Payable tax for the period',
        '15' => 'Do you want to request a refund for the above amount of excess recoverable tax?',
        'pms' => 'Did you apply the profit margin scheme in respect of any supplies made during the tax period?',
    ];

    /** What belongs in each box under FTA guidance, and where this system takes it from. Shown to the accountant. */
    public const BOX_GUIDANCE = [
        '1a' => 'Standard-rated (5%) supplies made from an establishment in Abu Dhabi. Here: management-fee invoices less credit notes coded SR-AUH.',
        '1b' => 'Standard-rated (5%) supplies by emirate of the supplier\'s establishment. Here: Gala Guests\' management-fee tax invoices less credit notes, by issue date (coded SR-DXB).',
        '1c' => 'Standard-rated supplies from an establishment in Sharjah (SR-SHJ).',
        '1d' => 'Standard-rated supplies from an establishment in Ajman (SR-AJM).',
        '1e' => 'Standard-rated supplies from an establishment in Umm Al Quwain (SR-UAQ).',
        '1f' => 'Standard-rated supplies from an establishment in Ras Al Khaimah (SR-RAK).',
        '1g' => 'Standard-rated supplies from an establishment in Fujairah (SR-FUJ).',
        '2' => 'Only for retailers in the Tax Refunds for Tourists Scheme. Not applicable to Gala Guests: 0.',
        '3' => 'Imported services and goods under the reverse charge: value and the VAT you account for yourself. Here: expense lines coded P-RC (e.g. foreign software). Since 1 Jan 2026 no self-invoice is needed; keep the supplier invoice.',
        '4' => 'Zero-rated supplies (exports of services, international transport, etc.): value only. Here: lines coded ZR.',
        '5' => 'Exempt supplies (e.g. residential leases, bare land, some financial services): value only. Short-stay holiday-home lets are standard-rated, not exempt. Here: lines coded EX.',
        '6' => 'Goods imported through UAE customs. EmaraTax pre-fills this from customs declarations linked to the TRN; check it against this figure.',
        '7' => 'Corrections to Box 6 where the pre-filled customs figure is wrong. Normally 0.',
        '9' => 'Standard-rated purchases and expenses with a valid tax invoice: full value, and only the VAT you may recover. Blocked VAT (entertainment, some motor vehicle costs) is in the amount but not in the VAT. Here: expense lines coded P-SR and P-SR-NR, by posting date.',
        '10' => 'Recoverable side of the reverse charge in Box 3 (and imported goods in Box 6), to the extent the VAT is recoverable.',
    ];

    /** Boxes where the form has an Adjustment column. */
    public const ADJUSTMENT_BOXES = ['1a', '1b', '1c', '1d', '1e', '1f', '1g', '9'];

    public const OUTPUT_BOXES = ['1a', '1b', '1c', '1d', '1e', '1f', '1g', '2', '3', '4', '5', '6', '7'];

    public const INPUT_BOXES = ['9', '10'];

    public const STANDARD_BOXES = ['1a', '1b', '1c', '1d', '1e', '1f', '1g'];

    /**
     * Tax code => the VAT201 boxes it feeds and its FTA Audit File code. One table for both, so the
     * return and the audit file cannot disagree. FAF codes are to be verified before go-live.
     */
    public const TAX_CODES = [
        'SR-AUH' => ['label' => 'Standard-rated supply, Abu Dhabi', 'boxes' => ['1a'], 'faf' => 'SR'],
        'SR-DXB' => ['label' => 'Standard-rated supply, Dubai', 'boxes' => ['1b'], 'faf' => 'SR'],
        'SR-SHJ' => ['label' => 'Standard-rated supply, Sharjah', 'boxes' => ['1c'], 'faf' => 'SR'],
        'SR-AJM' => ['label' => 'Standard-rated supply, Ajman', 'boxes' => ['1d'], 'faf' => 'SR'],
        'SR-UAQ' => ['label' => 'Standard-rated supply, Umm Al Quwain', 'boxes' => ['1e'], 'faf' => 'SR'],
        'SR-RAK' => ['label' => 'Standard-rated supply, Ras Al Khaimah', 'boxes' => ['1f'], 'faf' => 'SR'],
        'SR-FUJ' => ['label' => 'Standard-rated supply, Fujairah', 'boxes' => ['1g'], 'faf' => 'SR'],
        'ZR' => ['label' => 'Zero-rated supply', 'boxes' => ['4'], 'faf' => 'ZR'],
        'EX' => ['label' => 'Exempt supply', 'boxes' => ['5'], 'faf' => 'EX'],
        'OS' => ['label' => 'Out of scope', 'boxes' => [], 'faf' => 'OA'],
        'RC-OUT' => ['label' => 'Reverse charge, notional output', 'boxes' => ['3'], 'faf' => 'RC'],
        'P-SR' => ['label' => 'Standard-rated purchase, recoverable', 'boxes' => ['9'], 'faf' => 'SR'],
        'P-SR-NR' => ['label' => 'Standard-rated purchase, not recoverable', 'boxes' => ['9'], 'faf' => 'SR'],
        'P-RC' => ['label' => 'Reverse-charge purchase of services', 'boxes' => ['3', '10'], 'faf' => 'RC'],
        'P-IMG' => ['label' => 'Imported goods', 'boxes' => ['6', '10'], 'faf' => 'IM'],
        'P-ZR' => ['label' => 'Zero-rated purchase', 'boxes' => [], 'faf' => 'ZR'],
        'P-EX' => ['label' => 'Exempt purchase', 'boxes' => [], 'faf' => 'EX'],
        'P-OS' => ['label' => 'Out-of-scope purchase', 'boxes' => [], 'faf' => 'OA'],
    ];

    /** Journal stages that move VAT between accounts without being a supply or a purchase of the period. */
    public const CLOSING_STAGE = 'VATC';

    public const ADJUSTMENT_STAGE = 'VATA';

    private const STAGGER_OFFSET = ['jan_mar' => 0, 'feb_apr' => 1, 'mar_may' => 2];

    public function __construct(private Settings $settings) {}

    /**
     * The dates of a period: a quarter such as "2026-Q4", or a month such as "2026-11" for a landlord
     * who files monthly. A landlord's quarters follow the landlord's own stagger.
     *
     * @return array{period: string, from: CarbonImmutable, to: CarbonImmutable, due: CarbonImmutable, label: string}
     */
    public function period(string $period, ?Landlord $landlord = null): array
    {
        if ($landlord && $landlord->vat_period_type === 'monthly') {
            if (! preg_match('/^(\d{4})-(0[1-9]|1[0-2])$/', $period, $m)) {
                throw ValidationException::withMessages(['period' => 'This landlord files monthly: a period looks like 2026-11.']);
            }
            $from = CarbonImmutable::create((int) $m[1], (int) $m[2], 1, 0, 0, 0, 'UTC');
            $to = $from->endOfMonth()->startOfDay();
        } else {
            if (! preg_match('/^(\d{4})-Q([1-4])$/', $period, $m)) {
                throw ValidationException::withMessages(['period' => 'A VAT period looks like 2026-Q4.']);
            }
            $stagger = $landlord ? ($landlord->vat_stagger ?: 'jan_mar') : $this->settings->get('vat_stagger');
            $from = CarbonImmutable::create((int) $m[1], ((int) $m[2] - 1) * 3 + 1 + (self::STAGGER_OFFSET[$stagger] ?? 0), 1, 0, 0, 0, 'UTC');
            $to = $from->addMonths(3)->subDay();
        }

        return [
            'period' => $period, 'from' => $from, 'to' => $to,
            'due' => $to->addDays(28), // the 28th day after the period ends
            'label' => $from->format('j M').' – '.$to->format('j M Y'),
        ];
    }

    /** @return array{period: string, from: CarbonImmutable, to: CarbonImmutable, due: CarbonImmutable, label: string} */
    public function quarter(string $period): array
    {
        return $this->period($period);
    }

    /** The period a date falls into: "YYYY-Qn", or "YYYY-MM" for a landlord who files monthly. */
    public function periodFor(CarbonImmutable|string|null $date = null, ?Landlord $landlord = null): string
    {
        $date = $date === null ? Dubai::today() : CarbonImmutable::parse(is_string($date) ? $date : $date->toDateString(), 'UTC');
        $day = $date->toDateString();

        if ($landlord && $landlord->vat_period_type === 'monthly') {
            return substr($day, 0, 7);
        }

        foreach ([$date->year, $date->year - 1, $date->year + 1] as $year) {
            foreach ([1, 2, 3, 4] as $n) {
                $q = $this->period("{$year}-Q{$n}", $landlord);
                if ($day >= $q['from']->toDateString() && $day <= $q['to']->toDateString()) {
                    return $q['period'];
                }
            }
        }

        throw new \LogicException("No VAT quarter contains {$day}.");
    }

    /** Gala Guests' own return. @return array<string, mixed> */
    public function build(string $period): array
    {
        $q = $this->period($period);
        [$from, $to] = [$q['from']->toDateString(), $q['to']->toDateString()];
        $lines = [];

        // ---- Outputs: Gala Guests' management-fee tax invoices and credit notes, by issue date ----
        $documents = Document::whereIn('type', [DocumentType::TaxInvoiceFee, DocumentType::CreditNoteFee])
            ->whereBetween('issue_date', [$from, $to.' 23:59:59'])->with(['lines', 'landlord', 'reservation'])->orderBy('issue_date')->orderBy('id')->get();

        foreach ($documents as $document) {
            $sign = $document->type === DocumentType::CreditNoteFee ? -1 : 1;

            foreach ($document->lines as $line) {
                $lines[] = [[
                    'kind' => 'document', 'id' => $document->id, 'date' => $document->issue_date->format('Y-m-d'), 'ref' => $document->serial,
                    'master_serial' => $document->master_serial, 'party' => $document->landlord?->legal_name, 'description' => $line->description,
                    'tax_code' => $line->tax_code, 'credit_note' => $sign === -1,
                ], $sign * Money::fils($line->net), $sign * Money::fils($line->vat)];
            }
        }

        // ---- Inputs: company expenses, by posting date; a reversal comes off in the period it was reversed ----
        $expenses = CompanyExpense::whereIn('status', [CompanyExpense::POSTED, CompanyExpense::REVERSED])
            ->with(['lines', 'supplier', 'journalEntry.reversal'])->orderBy('posted_on')->orderBy('id')->get();

        foreach ($expenses as $expense) {
            $dates = [[$expense->posted_on?->format('Y-m-d'), 1, false]];
            if ($expense->status === CompanyExpense::REVERSED && $expense->journalEntry?->reversal) {
                $dates[] = [$expense->journalEntry->reversal->entry_date->format('Y-m-d'), -1, true];
            }

            foreach ($dates as [$date, $sign, $reversal]) {
                if ($date === null || $date < $from || $date > $to) {
                    continue;
                }
                foreach ($expense->lines as $line) {
                    $lines[] = [[
                        'kind' => 'expense', 'id' => $expense->id, 'date' => $date, 'ref' => $expense->ref.($reversal ? ' (reversed)' : ''),
                        'party' => $expense->supplier->name, 'description' => $line->description, 'tax_code' => $line->tax_code,
                        'supplier_invoice_no' => $expense->supplier_invoice_no, 'reversal' => $reversal,
                    ], $sign * Money::fils($line->net), $sign * Money::fils($line->vat)];
                }
            }
        }

        $record = VatReturn::where('entity_type', VatReturn::GALA)->where('period', $period)->with('adjustments.journalEntry')->first();
        $adjustments = $record?->adjustments ?? collect();
        $a = $this->assemble($lines, $adjustments);

        // ---- Tie-out against the ledger ----
        $accounts = ['2200', '2210', '1300', '1310'];
        $moved = $this->movement(Account::GALA, null, $accounts, $from, $to);
        $adjusted = $this->adjustmentMovement($adjustments, $accounts);
        $ledger = fn (string $code) => $moved[$code] + $adjusted[$code]; // debits positive

        $withAdj = fn (array $boxes) => array_sum(array_map(fn ($b) => $a['boxes'][$b]['vat'] + $a['boxes'][$b]['adjustment'], $boxes));
        [$out, $outRc, $in, $inRc] = [-$ledger('2200'), -$ledger('2210'), $ledger('1300'), $ledger('1310')];

        $tieOut = [
            $this->tie('box1', 'Box 1 VAT = Output VAT (standard rated) in the ledger', $withAdj(self::STANDARD_BOXES), $out),
            $this->tie('box3', 'Boxes 3 and 6 VAT = Output VAT (reverse charge) in the ledger', $withAdj(['3', '6', '7']), $outRc),
            $this->tie('box9', 'Box 9 recoverable VAT = Input VAT (recoverable) in the ledger', $withAdj(['9']), $in),
            $this->tie('box10', 'Box 10 VAT = Input VAT (reverse charge) in the ledger', $withAdj(['10']), $inRc),
            $this->tie('box14', 'Box 14 = net movement on the VAT accounts', $a['totals']['14']['vat'], $out + $outRc - $in - $inRc),
            $this->listed('serials', 'Every tax invoice and credit note in the quarter\'s serial range is included exactly once', $this->serialRangeProblems($documents, $from, $to)),
            $this->listed('tax_codes', 'No posted line lacks a tax code', array_merge($a['missing'], $this->uncodedVatLines(Account::GALA, null, $accounts, $from, $to))),
        ];

        $company = Company::current();

        return $this->output($q, $a, $tieOut, [
            'entity' => VatReturn::GALA,
            'taxable_person' => ['name' => $company->legal_name, 'trn' => $company->trn],
            'documents' => $documents->count(),
            'cross_quarter' => $this->crossQuarter($documents, $q),
            'warnings' => $this->commissionWarnings($from, $to, null),
        ]);
    }

    /**
     * A VAT-registered landlord's return: guest invoices issued in the landlord's name as outputs,
     * Gala Guests' management-fee VAT as input.
     *
     * @return array<string, mixed>
     */
    public function buildForLandlord(Landlord $landlord, string $period): array
    {
        $q = $this->period($period, $landlord);
        [$from, $to] = [$q['from']->toDateString(), $q['to']->toDateString()];
        $lines = [];

        $documents = Document::tax()->where('landlord_id', $landlord->id)->whereBetween('issue_date', [$from, $to.' 23:59:59'])
            ->with(['lines', 'reservation'])->orderBy('issue_date')->orderBy('id')->get();

        foreach ($documents as $document) {
            $credit = in_array($document->type, [DocumentType::CreditNoteGuest, DocumentType::CreditNoteFee], true);
            $fee = in_array($document->type, [DocumentType::TaxInvoiceFee, DocumentType::CreditNoteFee], true);
            $sign = $credit ? -1 : 1;

            foreach ($document->lines as $line) {
                // Gala's fee is a standard-rated supply on Gala's return and a standard-rated purchase on the landlord's.
                $code = $fee ? ($line->tax_code !== null && str_starts_with($line->tax_code, 'SR-') ? 'P-SR' : 'P-OS') : $line->tax_code;

                $lines[] = [[
                    'kind' => 'document', 'id' => $document->id, 'date' => $document->issue_date->format('Y-m-d'), 'ref' => $document->serial,
                    'master_serial' => $document->master_serial, 'description' => $line->description, 'tax_code' => $code, 'credit_note' => $credit,
                    'party' => $fee ? Company::current()->legal_name : (filled($document->reservation?->guest_name) ? $document->reservation->guest_name : 'Guest'),
                ], $sign * Money::fils($line->net), $sign * Money::fils($line->vat)];
            }
        }

        $a = $this->assemble($lines, collect());

        $accounts = ['2600', '1600'];
        $moved = $this->movement(Account::LANDLORD, $landlord->id, $accounts, $from, $to);
        $outputVat = array_sum(array_map(fn ($b) => $a['boxes'][$b]['vat'], self::STANDARD_BOXES));

        $tieOut = [
            $this->tie('box1', 'Box 1 VAT = Output VAT in the landlord\'s ledger', $outputVat, -$moved['2600']),
            $this->tie('box9', 'Box 9 recoverable VAT = Input VAT on management fee in the landlord\'s ledger', $a['boxes']['9']['vat'], $moved['1600']),
            $this->tie('box14', 'Box 14 = net movement on the landlord\'s VAT accounts', $a['totals']['14']['vat'], -$moved['2600'] - $moved['1600']),
            $this->listed('tax_codes', 'No posted line lacks a tax code', array_merge($a['missing'], $this->uncodedVatLines(Account::LANDLORD, $landlord->id, $accounts, $from, $to))),
        ];

        return $this->output($q, $a, $tieOut, [
            'entity' => VatReturn::LANDLORD,
            'landlord' => ['id' => $landlord->id, 'code' => $landlord->code],
            'taxable_person' => ['name' => $landlord->legal_name, 'trn' => $landlord->trn],
            'registered' => (bool) $landlord->vat_registered,
            'documents' => $documents->count(),
            'cross_quarter' => [],
            'warnings' => $this->commissionWarnings($from, $to, $landlord),
        ]);
    }

    /** A fingerprint of the figures, to tell whether anything moved between "ready" and "filed". */
    public function figuresHash(array $return): string
    {
        return hash('sha256', json_encode([$return['period'], $return['boxes'], $return['totals']]));
    }

    /** What is handed to the FTA portal: the boxes without the line listings. */
    public function payload(array $return): array
    {
        return array_diff_key($return, array_flip(['items', 'not_reported']));
    }

    /** Box-level export: one row per box, in the order of the form. */
    public function csv(array $return): string
    {
        $rows = [['Box', 'Description', 'Amount (AED)', 'VAT amount (AED)', 'Adjustment (AED)']];

        foreach (self::OUTPUT_BOXES as $box) {
            $rows[] = [$box, $return['boxes'][$box]['label'], $return['boxes'][$box]['amount'], $return['boxes'][$box]['vat'], $return['boxes'][$box]['adjustment']];
        }
        $rows[] = ['8', 'Totals', $return['totals']['8']['amount'], $return['totals']['8']['vat'], $return['totals']['8']['adjustment']];
        foreach (self::INPUT_BOXES as $box) {
            $rows[] = [$box, $return['boxes'][$box]['label'], $return['boxes'][$box]['amount'], $return['boxes'][$box]['vat'], $return['boxes'][$box]['adjustment']];
        }
        $rows[] = ['11', 'Totals', $return['totals']['11']['amount'], $return['totals']['11']['vat'], $return['totals']['11']['adjustment']];
        foreach (['12', '13', '14'] as $box) {
            $rows[] = [$box, $return['totals'][$box]['label'], '', $return['totals'][$box]['vat'], ''];
        }

        return implode("\r\n", array_map(fn ($r) => implode(',', array_map(fn ($c) => '"'.str_replace('"', '""', (string) $c).'"', $r)), $rows))."\r\n";
    }

    /** One row per line behind the boxes, for a line listing. */
    public function linesCsv(array $return): string
    {
        $rows = [['Box', 'Date', 'Reference', 'Counterparty', 'Description', 'Tax code', 'Amount (AED)', 'VAT (AED)']];
        foreach ($return['items'] as $box => $items) {
            foreach ($items as $item) {
                $rows[] = [$box, $item['date'], $item['ref'], $item['party'], $item['description'], $item['tax_code'], $item['amount'], $item['vat']];
            }
        }
        foreach ($return['not_reported'] as $item) {
            $rows[] = ['not reported', $item['date'], $item['ref'], $item['party'], $item['description'], $item['tax_code'], $item['amount'], $item['vat']];
        }

        return "\xEF\xBB\xBF".implode("\r\n", array_map(fn ($r) => implode(',', array_map(fn ($c) => '"'.str_replace('"', '""', (string) $c).'"', $r)), $rows))."\r\n";
    }

    // ---- Assembly -----------------------------------------------------------------------------

    /**
     * Put lines into boxes through their tax code, and add the adjustment column.
     *
     * @param  list<array{0: array<string, mixed>, 1: int, 2: int}>  $lines  item, net in fils, VAT in fils
     * @return array{items: array, not_reported: array, missing: list<string>, boxes: array, totals: array, adjustments: array}
     */
    private function assemble(array $lines, Collection $adjustments): array
    {
        $items = array_fill_keys(array_keys(self::BOXES), []);
        $notReported = [];
        $missing = [];

        foreach ($lines as [$item, $net, $vat]) {
            $code = $item['tax_code'];

            if ($code === null || ! isset(self::TAX_CODES[$code])) {
                $missing[] = "{$item['ref']} line \"{$item['description']}\" has ".($code === null ? 'no tax code' : "an unknown tax code ({$code})");

                continue;
            }

            $boxes = self::TAX_CODES[$code]['boxes'];
            if ($boxes === []) {
                $notReported[] = $item + ['amount' => $net, 'vat' => $vat];
            }
            foreach ($boxes as $box) {
                // Blocked input tax: the purchase is reported in Box 9 but none of its VAT is recoverable.
                $items[$box][] = $item + ['amount' => $net, 'vat' => $code === 'P-SR-NR' ? 0 : $vat, 'blocked_vat' => $code === 'P-SR-NR' ? $vat : 0];
            }
        }

        $boxes = [];
        foreach (self::BOXES as $box => $label) {
            $boxes[$box] = [
                'label' => $label, 'amount' => array_sum(array_column($items[$box], 'amount')), 'vat' => array_sum(array_column($items[$box], 'vat')),
                'adjustment' => $adjustments->where('box', $box)->sum(fn ($adj) => Money::fils($adj->vat)), 'count' => count($items[$box]),
            ];
        }

        $sum = fn (array $keys, string $field) => array_sum(array_map(fn ($k) => $boxes[$k][$field], $keys));
        $outputVat = $sum(self::OUTPUT_BOXES, 'vat') + $sum(self::OUTPUT_BOXES, 'adjustment');
        $inputVat = $sum(self::INPUT_BOXES, 'vat') + $sum(self::INPUT_BOXES, 'adjustment');

        $totals = [
            '8' => ['label' => 'Totals', 'amount' => $sum(self::OUTPUT_BOXES, 'amount'), 'vat' => $sum(self::OUTPUT_BOXES, 'vat'), 'adjustment' => $sum(self::OUTPUT_BOXES, 'adjustment')],
            '11' => ['label' => 'Totals', 'amount' => $sum(self::INPUT_BOXES, 'amount'), 'vat' => $sum(self::INPUT_BOXES, 'vat'), 'adjustment' => $sum(self::INPUT_BOXES, 'adjustment')],
            '12' => ['label' => 'Total value of due tax for the period', 'vat' => $outputVat],
            '13' => ['label' => 'Total value of recoverable tax for the period', 'vat' => $inputVat],
            '14' => ['label' => $outputVat - $inputVat >= 0 ? 'Payable tax for the period' : 'Excess recoverable tax for the period', 'vat' => $outputVat - $inputVat],
        ];

        return [
            'items' => $items, 'not_reported' => $notReported, 'missing' => $missing, 'boxes' => $boxes, 'totals' => $totals,
            'adjustments' => $adjustments->map(fn ($adj) => [
                'id' => $adj->id, 'box' => $adj->box, 'vat' => $adj->vat, 'reason_type' => $adj->reason_type, 'correction_route' => $adj->correction_route,
                'relates_to_period' => $adj->relates_to_period, 'note' => $adj->note, 'journal' => $adj->journalEntry?->ref,
            ])->values()->all(),
        ];
    }

    /**
     * What a box is made of: how many tax invoices, credit notes, expenses and expense reversals.
     *
     * @param  list<array<string, mixed>>  $items
     * @return array<string, int>
     */
    public static function composition(array $items): array
    {
        $count = ['tax_invoices' => [], 'credit_notes' => [], 'expenses' => [], 'reversals' => []];
        foreach ($items as $item) {
            $key = match (true) {
                ($item['kind'] ?? null) === 'expense' && ($item['reversal'] ?? false) => 'reversals',
                ($item['kind'] ?? null) === 'expense' => 'expenses',
                (bool) ($item['credit_note'] ?? false) => 'credit_notes',
                default => 'tax_invoices',
            };
            $count[$key][$item['kind'].':'.$item['id']] = true;
        }

        return array_map('count', $count);
    }

    private function output(array $q, array $a, array $tieOut, array $extra): array
    {
        $decimal = fn (array $row) => array_map(fn ($v) => is_int($v) ? Money::decimal($v) : $v, $row);
        $itemOut = fn (array $list) => array_map(fn ($i) => ['amount' => Money::decimal($i['amount']), 'vat' => Money::decimal($i['vat'])]
            + (isset($i['blocked_vat']) ? ['blocked_vat' => Money::decimal($i['blocked_vat'])] : []) + $i, $list);

        return [
            'schema' => 'gala.vat201.v1',
            'entity' => $extra['entity'],
            'period' => $q['period'], 'from' => $q['from']->toDateString(), 'to' => $q['to']->toDateString(), 'due' => $q['due']->toDateString(), 'label' => $q['label'],
            'boxes' => array_map(fn ($b) => ['count' => $b['count']] + $decimal($b), $a['boxes']),
            'totals' => array_map($decimal, $a['totals']),
            'refund_requested' => false,
            'profit_margin_scheme' => false,
            'adjustments' => $a['adjustments'],
            'items' => array_map($itemOut, $a['items']),
            'not_reported' => $itemOut($a['not_reported']),
            'tie_out' => $tieOut,
            'ok' => collect($tieOut)->every(fn ($t) => $t['ok']),
        ] + $extra;
    }

    private function tie(string $key, string $label, int $return, int $ledger): array
    {
        return ['key' => $key, 'label' => $label, 'return' => Money::decimal($return), 'ledger' => Money::decimal($ledger), 'ok' => $return === $ledger, 'problems' => []];
    }

    private function listed(string $key, string $label, array $problems): array
    {
        return ['key' => $key, 'label' => $label, 'return' => null, 'ledger' => null, 'ok' => $problems === [], 'problems' => $problems];
    }

    // ---- Ledger side --------------------------------------------------------------------------

    /**
     * Movement on each account between two dates, debits positive, in fils. The entry that closes a
     * filed quarter into VAT Control and the adjustment entries are left out: the first is not a
     * supply or a purchase, and the second belong to the return they were entered on, whatever their date.
     *
     * @return array<string, int>
     */
    private function movement(string $book, ?int $landlordId, array $codes, string $from, string $to): array
    {
        $rows = DB::table('journal_lines')->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
            ->join('accounts', 'accounts.id', '=', 'journal_lines.account_id')
            ->where('journal_entries.kind', JournalEntry::POSTED)->where('journal_entries.book', $book)
            ->when($landlordId, fn ($query) => $query->where('journal_entries.landlord_id', $landlordId))
            ->whereIn('accounts.code', $codes)->whereBetween('journal_entries.entry_date', [$from, $to.' 23:59:59'])
            ->where(fn ($w) => $w->whereNull('journal_entries.stage')->orWhereNotIn('journal_entries.stage', [self::CLOSING_STAGE, self::ADJUSTMENT_STAGE]))
            ->get(['accounts.code', 'journal_lines.debit', 'journal_lines.credit']);

        $out = array_fill_keys($codes, 0);
        foreach ($rows as $row) {
            $out[$row->code] += Money::fils($row->debit) - Money::fils($row->credit);
        }

        return $out;
    }

    /** What this return's own adjustment entries moved on each account, debits positive, in fils. */
    private function adjustmentMovement(Collection $adjustments, array $codes): array
    {
        $out = array_fill_keys($codes, 0);
        $ids = $adjustments->pluck('journal_entry_id')->filter()->all();

        if ($ids !== []) {
            $rows = DB::table('journal_lines')->join('accounts', 'accounts.id', '=', 'journal_lines.account_id')
                ->whereIn('journal_lines.journal_entry_id', $ids)->whereIn('accounts.code', $codes)->get(['accounts.code', 'journal_lines.debit', 'journal_lines.credit']);

            foreach ($rows as $row) {
                $out[$row->code] += Money::fils($row->debit) - Money::fils($row->credit);
            }
        }

        return $out;
    }

    /** Fee documents whose master register number falls inside the quarter's range but whose date does not. */
    private function serialRangeProblems($documents, string $from, string $to): array
    {
        $problems = [];
        $byPrefix = $documents->whereNotNull('master_serial')->groupBy(fn (Document $d) => substr($d->master_serial, 0, strrpos($d->master_serial, '-')));

        foreach ($byPrefix as $prefix => $group) {
            $numbers = $group->map(fn (Document $d) => (int) substr($d->master_serial, strrpos($d->master_serial, '-') + 1));
            $outside = Document::where('master_serial', 'like', $prefix.'-%')->where(fn ($w) => $w->where('issue_date', '<', $from)->orWhere('issue_date', '>', $to.' 23:59:59'))->get()
                ->filter(function (Document $d) use ($numbers) {
                    $n = (int) substr($d->master_serial, strrpos($d->master_serial, '-') + 1);

                    return $n > $numbers->min() && $n < $numbers->max();
                });

            foreach ($outside as $document) {
                $problems[] = "{$document->master_serial} ({$document->serial}) is numbered inside this quarter's range but dated {$document->issue_date->format('d M Y')}";
            }
            if ($numbers->unique()->count() !== $numbers->count()) {
                $problems[] = "{$prefix}: a master register number appears twice in this quarter";
            }
        }

        return $problems;
    }

    /** Posted lines on a VAT account in the period that carry no tax code. */
    private function uncodedVatLines(string $book, ?int $landlordId, array $codes, string $from, string $to): array
    {
        return DB::table('journal_lines')->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
            ->join('accounts', 'accounts.id', '=', 'journal_lines.account_id')
            ->where('journal_entries.kind', JournalEntry::POSTED)->where('journal_entries.book', $book)
            ->when($landlordId, fn ($query) => $query->where('journal_entries.landlord_id', $landlordId))
            ->whereIn('accounts.code', $codes)
            ->where(fn ($w) => $w->whereNull('journal_entries.stage')->orWhere('journal_entries.stage', '!=', self::CLOSING_STAGE))
            ->whereBetween('journal_entries.entry_date', [$from, $to.' 23:59:59'])->whereNull('journal_lines.tax_code')
            ->orderBy('journal_entries.id')->pluck('journal_entries.ref')->unique()
            ->map(fn ($ref) => "{$ref} posts to a VAT account without a tax code")->values()->all();
    }

    /** Stays in one quarter whose tax point is in another, so the timing difference is visible. */
    private function crossQuarter($documents, array $q): array
    {
        [$from, $to] = [$q['from']->toDateString(), $q['to']->toDateString()];
        $rows = [];

        foreach ($documents->where('type', DocumentType::TaxInvoiceFee) as $document) {
            $checkIn = $document->reservation?->check_in?->format('Y-m-d');
            if ($checkIn !== null && ($checkIn < $from || $checkIn > $to)) {
                $rows[] = ['direction' => 'in', 'reservation_id' => $document->reservation_id, 'hostaway_reservation_id' => $document->reservation->hostaway_reservation_id,
                    'check_in' => $checkIn, 'serial' => $document->serial, 'document_id' => $document->id, 'issue_date' => $document->issue_date->format('Y-m-d'),
                    'stay_period' => $this->periodFor($checkIn), 'net' => $document->net, 'vat' => $document->vat];
            }
        }

        $stays = Reservation::whereBetween('check_in', [$from, $to])->pluck('hostaway_reservation_id', 'id');
        $later = Document::where('type', DocumentType::TaxInvoiceFee)->whereIn('reservation_id', $stays->keys())
            ->where(fn ($w) => $w->where('issue_date', '<', $from)->orWhere('issue_date', '>', $to.' 23:59:59'))->with('reservation')->get();

        foreach ($later as $document) {
            $rows[] = ['direction' => 'out', 'reservation_id' => $document->reservation_id, 'hostaway_reservation_id' => $stays[$document->reservation_id],
                'check_in' => $document->reservation->check_in->format('Y-m-d'), 'serial' => $document->serial, 'document_id' => $document->id,
                'issue_date' => $document->issue_date->format('Y-m-d'), 'tax_period' => $this->periodFor($document->issue_date->format('Y-m-d')),
                'net' => $document->net, 'vat' => $document->vat];
        }

        return $rows;
    }

    /**
     * OTA host commissions that are on no return. Until the tax agent decides whose return a channel's
     * commission belongs on, it is on none; once decided, it still has to be entered by hand through the
     * adjustment column, because nothing is reverse-charged automatically. Either way the amount stays in view.
     */
    private function commissionWarnings(string $from, string $to, ?Landlord $landlord): array
    {
        $rows = DB::table('journal_lines')->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
            ->join('accounts', 'accounts.id', '=', 'journal_lines.account_id')
            ->where('journal_entries.kind', JournalEntry::POSTED)->where('journal_entries.book', Account::LANDLORD)->whereIn('accounts.code', ['5500', '5510', '5520', '5530'])
            ->when($landlord, fn ($query) => $query->where('journal_entries.landlord_id', $landlord->id))
            ->whereBetween('journal_entries.entry_date', [$from, $to.' 23:59:59'])
            ->get(['journal_lines.channel_id', 'journal_lines.debit', 'journal_lines.credit'])
            ->groupBy('channel_id')->map(fn ($group) => $group->sum(fn ($r) => Money::fils($r->debit) - Money::fils($r->credit)));

        $channels = Channel::whereIn('id', $rows->keys()->filter())->get()->keyBy('id');
        $mine = $landlord ? 'landlord' : 'gala_reverse_charge';
        $warnings = [];

        foreach ($rows as $channelId => $total) {
            $channel = $channels->get($channelId);
            $treatment = $channel?->commission_vat_treatment ?? 'undecided';

            if ($total === 0 || ! in_array($treatment, ['undecided', $mine], true)) {
                continue;
            }

            $warnings[] = [
                'channel' => $channel?->name ?? 'No channel', 'channel_id' => $channelId ?: null, 'amount' => Money::decimal($total), 'treatment' => $treatment,
                'message' => $treatment === 'undecided'
                    ? 'It is not yet decided whether they are a service to Gala Guests (reverse charge, Boxes 3 and 10) or to the landlord. Ask the tax agent, then set it on the Channels page.'
                    : 'The channel is set so that they belong on this return, but nothing is reverse-charged automatically. Enter the VAT through the adjustment column, or ask for this to be automated.',
            ];
        }

        return $warnings;
    }
}
