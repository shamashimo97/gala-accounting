<?php

namespace App\Services\Vat;

use App\Enums\DocumentType;
use App\Models\Account;
use App\Models\Channel;
use App\Models\CompanyExpense;
use App\Models\Document;
use App\Models\JournalEntry;
use App\Models\Reservation;
use App\Services\Ledger\LedgerReports;
use App\Services\Settings;
use App\Support\Dubai;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Gala Guests' VAT return for one quarter, laid out like the FTA's VAT201 form.
 *
 * Every figure is built from source lines (fee invoice and credit note lines, company expense lines)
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
        '2' => 'Tax refunds provided to tourists under the Tax Refunds for Tourists Scheme',
        '3' => 'Supplies subject to the reverse charge provisions',
        '4' => 'Zero rated supplies',
        '5' => 'Exempt supplies',
        '6' => 'Goods imported into the UAE',
        '7' => 'Adjustments to goods imported into the UAE',
        '9' => 'Standard rated expenses',
        '10' => 'Supplies subject to the reverse charge provisions',
    ];

    public const OUTPUT_BOXES = ['1a', '1b', '1c', '1d', '1e', '1f', '1g', '2', '3', '4', '5', '6', '7'];

    public const INPUT_BOXES = ['9', '10'];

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

    private const STAGGER_OFFSET = ['jan_mar' => 0, 'feb_apr' => 1, 'mar_may' => 2];

    public function __construct(private LedgerReports $reports, private Settings $settings) {}

    /**
     * The dates of a quarter such as "2026-Q4".
     *
     * @return array{period: string, from: CarbonImmutable, to: CarbonImmutable, due: CarbonImmutable, label: string}
     */
    public function quarter(string $period): array
    {
        if (! preg_match('/^(\d{4})-Q([1-4])$/', $period, $m)) {
            throw ValidationException::withMessages(['period' => 'A VAT period looks like 2026-Q4.']);
        }

        $offset = self::STAGGER_OFFSET[$this->settings->get('vat_stagger')] ?? 0;
        $from = CarbonImmutable::create((int) $m[1], ((int) $m[2] - 1) * 3 + 1 + $offset, 1, 0, 0, 0, 'UTC');
        $to = $from->addMonths(3)->subDay();

        return [
            'period' => $period, 'from' => $from, 'to' => $to,
            'due' => $to->addDays(28), // the 28th day after the quarter ends
            'label' => $from->format('j M').' – '.$to->format('j M Y'),
        ];
    }

    /** The quarter a date falls into, as "YYYY-Qn". */
    public function periodFor(CarbonImmutable|string|null $date = null): string
    {
        $date = $date === null ? Dubai::today() : CarbonImmutable::parse(is_string($date) ? $date : $date->toDateString(), 'UTC');
        $day = $date->toDateString();

        foreach ([$date->year, $date->year - 1, $date->year + 1] as $year) {
            foreach ([1, 2, 3, 4] as $n) {
                $q = $this->quarter("{$year}-Q{$n}");
                if ($day >= $q['from']->toDateString() && $day <= $q['to']->toDateString()) {
                    return $q['period'];
                }
            }
        }

        throw new \LogicException("No VAT quarter contains {$day}.");
    }

    /** @return array<string, mixed> */
    public function build(string $period): array
    {
        $q = $this->quarter($period);
        [$from, $to] = [$q['from']->toDateString(), $q['to']->toDateString()];

        $items = array_fill_keys(array_keys(self::BOXES), []);
        $notReported = [];
        $missingCodes = [];

        $add = function (array $item, int $net, int $vat) use (&$items, &$notReported, &$missingCodes) {
            $code = $item['tax_code'];

            if ($code === null || ! isset(self::TAX_CODES[$code])) {
                $missingCodes[] = "{$item['ref']} line \"{$item['description']}\" has ".($code === null ? 'no tax code' : "an unknown tax code ({$code})");

                return;
            }

            $boxes = self::TAX_CODES[$code]['boxes'];
            if ($boxes === []) {
                $notReported[] = $item + ['amount' => $net, 'vat' => $vat];
            }
            foreach ($boxes as $box) {
                // Blocked input tax: the purchase is reported in Box 9 but none of its VAT is recoverable.
                $items[$box][] = $item + ['amount' => $net, 'vat' => $code === 'P-SR-NR' ? 0 : $vat, 'blocked_vat' => $code === 'P-SR-NR' ? $vat : 0];
            }
        };

        // ---- Outputs: Gala Guests' management-fee tax invoices and credit notes, by issue date ----
        $documents = Document::whereIn('type', [DocumentType::TaxInvoiceFee, DocumentType::CreditNoteFee])
            ->whereBetween('issue_date', [$from, $to])->with(['lines', 'landlord', 'reservation'])->orderBy('issue_date')->orderBy('id')->get();

        foreach ($documents as $document) {
            $sign = $document->type === DocumentType::CreditNoteFee ? -1 : 1;

            foreach ($document->lines as $line) {
                $add([
                    'kind' => 'document', 'id' => $document->id, 'date' => $document->issue_date->format('Y-m-d'), 'ref' => $document->serial,
                    'master_serial' => $document->master_serial, 'party' => $document->landlord?->legal_name, 'description' => $line->description,
                    'tax_code' => $line->tax_code, 'credit_note' => $sign === -1,
                ], $sign * Money::fils($line->net), $sign * Money::fils($line->vat));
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
                    $add([
                        'kind' => 'expense', 'id' => $expense->id, 'date' => $date, 'ref' => $expense->ref.($reversal ? ' (reversed)' : ''),
                        'party' => $expense->supplier->name, 'description' => $line->description, 'tax_code' => $line->tax_code,
                        'supplier_invoice_no' => $expense->supplier_invoice_no, 'reversal' => $reversal,
                    ], $sign * Money::fils($line->net), $sign * Money::fils($line->vat));
                }
            }
        }

        // ---- Boxes ----
        $boxes = [];
        foreach (self::BOXES as $box => $label) {
            $boxes[$box] = [
                'label' => $label, 'amount' => array_sum(array_column($items[$box], 'amount')), 'vat' => array_sum(array_column($items[$box], 'vat')),
                'adjustment' => 0, 'count' => count($items[$box]),
            ];
        }

        $sum = fn (array $keys, string $field) => array_sum(array_map(fn ($k) => $boxes[$k][$field], $keys));
        $outputVat = $sum(self::OUTPUT_BOXES, 'vat');
        $inputVat = $sum(self::INPUT_BOXES, 'vat');

        $totals = [
            '8' => ['label' => 'Totals', 'amount' => $sum(self::OUTPUT_BOXES, 'amount'), 'vat' => $outputVat, 'adjustment' => 0],
            '11' => ['label' => 'Totals', 'amount' => $sum(self::INPUT_BOXES, 'amount'), 'vat' => $inputVat, 'adjustment' => 0],
            '12' => ['label' => 'Total value of due tax for the period', 'vat' => $outputVat],
            '13' => ['label' => 'Total value of recoverable tax for the period', 'vat' => $inputVat],
            '14' => ['label' => $outputVat - $inputVat >= 0 ? 'Payable tax for the period' : 'Excess recoverable tax for the period', 'vat' => $outputVat - $inputVat],
        ];

        // ---- Tie-out against the ledger ----
        $movement = function (string $code) use ($q) {
            $after = $this->reports->balance(Account::GALA, $code, null, $q['to']->toDateString());
            $before = $this->reports->balance(Account::GALA, $code, null, $q['from']->subDay()->toDateString());

            return $after - $before; // debits positive
        };

        $standard = $sum(['1a', '1b', '1c', '1d', '1e', '1f', '1g'], 'vat');
        [$out, $outRc, $in, $inRc] = [-$movement('2200'), -$movement('2210'), $movement('1300'), $movement('1310')];
        $rangeProblems = $this->serialRangeProblems($documents, $from, $to);
        $uncoded = $this->uncodedVatLines($from, $to);

        $check = fn (string $key, string $label, int $return, int $ledger) => [
            'key' => $key, 'label' => $label, 'return' => Money::decimal($return), 'ledger' => Money::decimal($ledger), 'ok' => $return === $ledger, 'problems' => [],
        ];
        $list = fn (string $key, string $label, array $problems) => ['key' => $key, 'label' => $label, 'return' => null, 'ledger' => null, 'ok' => $problems === [], 'problems' => $problems];

        $tieOut = [
            $check('box1', 'Box 1 VAT = Output VAT (standard rated) in the ledger', $standard, $out),
            $check('box3', 'Boxes 3 and 6 VAT = Output VAT (reverse charge) in the ledger', $boxes['3']['vat'] + $boxes['6']['vat'], $outRc),
            $check('box9', 'Box 9 recoverable VAT = Input VAT (recoverable) in the ledger', $boxes['9']['vat'], $in),
            $check('box10', 'Box 10 VAT = Input VAT (reverse charge) in the ledger', $boxes['10']['vat'], $inRc),
            $check('box14', 'Box 14 = net movement on the VAT accounts', $outputVat - $inputVat, $out + $outRc - $in - $inRc),
            $list('serials', 'Every tax invoice and credit note in the quarter\'s serial range is included exactly once', $rangeProblems),
            $list('tax_codes', 'No posted line lacks a tax code', array_merge($missingCodes, $uncoded)),
        ];

        $decimal = fn (array $row) => array_map(fn ($v) => is_int($v) ? Money::decimal($v) : $v, $row);
        $itemOut = fn (array $list) => array_map(fn ($i) => ['amount' => Money::decimal($i['amount']), 'vat' => Money::decimal($i['vat'])]
            + (isset($i['blocked_vat']) ? ['blocked_vat' => Money::decimal($i['blocked_vat'])] : []) + $i, $list);

        return [
            'schema' => 'gala.vat201.v1',
            'entity' => 'gala',
            'period' => $period, 'from' => $from, 'to' => $to, 'due' => $q['due']->toDateString(), 'label' => $q['label'],
            'boxes' => array_map(fn ($b) => ['count' => $b['count']] + $decimal($b), $boxes),
            'totals' => array_map($decimal, $totals),
            'refund_requested' => false,
            'profit_margin_scheme' => false,
            'items' => array_map($itemOut, $items),
            'not_reported' => $itemOut($notReported),
            'documents' => $documents->count(),
            'cross_quarter' => $this->crossQuarter($documents, $q),
            'warnings' => $this->commissionWarnings($from, $to),
            'tie_out' => $tieOut,
            'ok' => collect($tieOut)->every(fn ($t) => $t['ok']),
        ];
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

    /** Fee documents whose master register number falls inside the quarter's range but whose date does not. */
    private function serialRangeProblems($documents, string $from, string $to): array
    {
        $problems = [];
        $byPrefix = $documents->whereNotNull('master_serial')->groupBy(fn (Document $d) => substr($d->master_serial, 0, strrpos($d->master_serial, '-')));

        foreach ($byPrefix as $prefix => $group) {
            $numbers = $group->map(fn (Document $d) => (int) substr($d->master_serial, strrpos($d->master_serial, '-') + 1));
            $outside = Document::where('master_serial', 'like', $prefix.'-%')->where(fn ($w) => $w->where('issue_date', '<', $from)->orWhere('issue_date', '>', $to))->get()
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

    /** Posted lines on a VAT account in the quarter that carry no tax code. */
    private function uncodedVatLines(string $from, string $to): array
    {
        return DB::table('journal_lines')->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
            ->join('accounts', 'accounts.id', '=', 'journal_lines.account_id')
            ->where('journal_entries.kind', JournalEntry::POSTED)->where('accounts.book', Account::GALA)->whereIn('accounts.code', ['2200', '2210', '1300', '1310'])
            ->whereBetween('journal_entries.entry_date', [$from, $to])->whereNull('journal_lines.tax_code')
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
            ->where(fn ($w) => $w->where('issue_date', '<', $from)->orWhere('issue_date', '>', $to))->with('reservation')->get();

        foreach ($later as $document) {
            $rows[] = ['direction' => 'out', 'reservation_id' => $document->reservation_id, 'hostaway_reservation_id' => $stays[$document->reservation_id],
                'check_in' => $document->reservation->check_in->format('Y-m-d'), 'serial' => $document->serial, 'document_id' => $document->id,
                'issue_date' => $document->issue_date->format('Y-m-d'), 'tax_period' => $this->periodFor($document->issue_date->format('Y-m-d')),
                'net' => $document->net, 'vat' => $document->vat];
        }

        return $rows;
    }

    /**
     * OTA host commissions on channels where it is not yet decided whose return they belong on.
     * They are on no return until the tax agent decides; this keeps the amount in view.
     */
    private function commissionWarnings(string $from, string $to): array
    {
        $rows = DB::table('journal_lines')->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
            ->join('accounts', 'accounts.id', '=', 'journal_lines.account_id')
            ->where('journal_entries.kind', JournalEntry::POSTED)->where('accounts.book', Account::LANDLORD)->whereIn('accounts.code', ['5500', '5510', '5520'])
            ->whereBetween('journal_entries.entry_date', [$from, $to])->groupBy('journal_lines.channel_id')
            ->selectRaw('journal_lines.channel_id, ROUND(SUM(journal_lines.debit) - SUM(journal_lines.credit), 2) AS total')->get();

        $channels = Channel::whereIn('id', $rows->pluck('channel_id')->filter())->get()->keyBy('id');
        $warnings = [];

        foreach ($rows as $row) {
            $channel = $channels->get($row->channel_id);
            if ((float) $row->total !== 0.0 && ($channel === null || $channel->commission_vat_treatment === 'undecided')) {
                $warnings[] = ['channel' => $channel?->name ?? 'No channel', 'channel_id' => $row->channel_id, 'amount' => Money::decimal(Money::fils((string) $row->total))];
            }
        }

        return $warnings;
    }
}
