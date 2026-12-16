<?php

namespace App\Services\Ledger;

use App\Models\Company;
use App\Models\Landlord;
use App\Services\Documents\DocumentPdf;
use App\Support\Money;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Writer;

/** One pack of financial statements (P&L, balance sheet, cash flow, trial balance) as PDF or Excel. */
class FinancialStatementExport
{
    public function __construct(private FinancialStatements $fs, private DocumentPdf $pdf) {}

    /** @return array<string, mixed> everything the screen, the PDF and the workbook show */
    public function pack(string $book, ?Landlord $landlord, array $period): array
    {
        $id = $landlord?->id;

        return [
            'book' => $book,
            'entity' => $this->fs->bookName($landlord),
            'landlord' => $landlord,
            'company' => Company::current(),
            'period' => $period,
            'pl' => $this->fs->profitAndLoss($book, $id, $period),
            'bs' => $this->fs->balanceSheet($book, $id, $period),
            'tb' => $this->fs->trialBalance($book, $id, $period),
            'cf' => $landlord ? null : $this->fs->cashFlow($period),
            'generated_at' => now(config('gala.timezone'))->format('d M Y H:i'),
        ];
    }

    public function pdf(array $pack): string
    {
        return $this->pdf->renderHtml(view('financials.pdf', ['p' => $pack])->render());
    }

    public function filename(array $pack, string $ext): string
    {
        $who = $pack['landlord']?->code ?? 'gala-guests';

        return "financial-statements-{$who}-{$pack['period']['from']}-to-{$pack['period']['to']}.{$ext}";
    }

    public function xlsx(array $pack): string
    {
        $p = $pack['period'];
        $cmp = $p['compare'] !== null;
        $head = fn (string $title) => [[$pack['entity']], [$title], ['Period: '.$p['label'].($cmp ? ' · comparative: '.$p['compare']['label'] : '')], ['All amounts in AED'], []];
        $n = fn (?int $fils) => $fils === null ? null : (float) Money::decimal($fils);
        $cols = $cmp ? ['Code', 'Account', 'Current', 'Comparative'] : ['Code', 'Account', 'Current'];
        $line = fn (string $code, string $name, array $pair) => $cmp ? [$code, $name, $n($pair[0]), $n($pair[1])] : [$code, $name, $n($pair[0])];

        // Profit and loss
        $pl = [...$head('Profit and loss'), $cols];
        $t = $pack['pl']['totals'];
        foreach ($pack['pl']['sections'] as $section) {
            if ($section['rows']->isEmpty()) {
                continue;
            }
            $pl[] = ['', $section['title']];
            foreach ($section['rows'] as $r) {
                $pl[] = $line($r['code'], $r['name'], [$r['amount'], $r['compare']]);
            }
            $pl[] = $line('', 'Total '.mb_strtolower($section['title']), $t[$section['key']]);
            if ($section['key'] === 'direct') {
                $pl[] = $line('', 'Gross profit', $t['gross_profit']);
            }
            if ($section['key'] === 'operating') {
                $pl[] = $line('', 'Operating profit', $t['operating_profit']);
            }
            $pl[] = [];
        }
        $pl[] = $line('', $pack['landlord'] ? 'Net income' : 'Net profit', $t['net_profit']);

        // Balance sheet
        $bs = [...$head('Balance sheet as at '.$p['to'].($cmp ? ' (comparative as at '.$p['compare']['to'].')' : '')), $cols];
        foreach ($pack['bs']['groups'] as $group) {
            $bs[] = ['', $group['title']];
            foreach ($group['rows'] as $r) {
                $bs[] = $line($r['code'], $r['name'], [$r['amount'], $r['compare']]);
            }
            $bs[] = $line('', 'Total '.mb_strtolower($group['title']), $pack['bs']['totals'][$group['key']]);
            $bs[] = [];
        }
        $bs[] = $line('', 'Total liabilities and equity', $pack['bs']['totals']['liabilities_and_equity']);

        // Trial balance
        $tb = [...$head('Trial balance'), ['Code', 'Account', 'Type', 'Opening Dr', 'Opening Cr', 'Period Dr', 'Period Cr', 'Closing Dr', 'Closing Cr']];
        foreach ($pack['tb']['rows'] as $r) {
            $tb[] = [$r['code'], $r['name'], ucfirst($r['type']), $n($r['opening_debit']), $n($r['opening_credit']), $n($r['debit']), $n($r['credit']), $n($r['closing_debit']), $n($r['closing_credit'])];
        }
        $x = $pack['tb']['totals'];
        $tb[] = ['', 'Total', '', $n($x['opening_debit']), $n($x['opening_credit']), $n($x['debit']), $n($x['credit']), $n($x['closing_debit']), $n($x['closing_credit'])];

        $sheets = ['Profit and loss' => $pl, 'Balance sheet' => $bs];

        if ($pack['cf']) {
            $cf = [...$head('Cash flow (direct method)'), $cols];
            $cf[] = $line('', 'Cash at start of period', $pack['cf']['opening']);
            foreach ($pack['cf']['sections'] as $section) {
                if ($section['rows']->isEmpty()) {
                    continue;
                }
                $cf[] = ['', $section['title']];
                foreach ($section['rows'] as $r) {
                    $cf[] = $line($r['code'], $r['name'], [$r['amount'], $r['compare']]);
                }
                $cf[] = $line('', 'Net cash from '.mb_strtolower($section['title']), $section['total']);
                $cf[] = [];
            }
            $cf[] = $line('', 'Net change in cash', $pack['cf']['net']);
            $cf[] = $line('', 'Cash at end of period', $pack['cf']['closing']);
            $sheets['Cash flow'] = $cf;
        }
        $sheets['Trial balance'] = $tb;

        return $this->workbook($sheets);
    }

    /** @param  array<string, list<list<mixed>>>  $sheets */
    private function workbook(array $sheets): string
    {
        $path = tempnam(sys_get_temp_dir(), 'gala-fs');
        $writer = new Writer;
        $writer->openToFile($path);
        $first = true;

        foreach ($sheets as $name => $rows) {
            $sheet = $first ? $writer->getCurrentSheet() : $writer->addNewSheetAndMakeItCurrent();
            $sheet->setName(mb_substr($name, 0, 31));
            $first = false;
            foreach ($rows as $i => $row) {
                $cells = array_map(fn ($c) => is_string($c) && $c !== '' && in_array($c[0], ['=', '+', '@'], true) ? "'".$c : $c, $row);
                $writer->addRow($i < 2 ? Row::fromValuesWithStyle($cells, (new Style)->withFontBold(true)) : Row::fromValues($cells));
            }
        }
        $writer->close();
        $bytes = file_get_contents($path);
        @unlink($path);

        return $bytes;
    }
}
