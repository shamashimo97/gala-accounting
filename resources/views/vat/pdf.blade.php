@php
    use App\Support\Money;
    use App\Services\Vat\VatReturnBuilder as V;
    $d = fn (string $date) => \Carbon\CarbonImmutable::parse($date)->format('d M Y');
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<title>VAT return {{ $r['period'] }}</title>
<style>
    @page { margin: 36px 36px 50px 36px; }
    body { font-family: 'DejaVu Sans', sans-serif; font-size: 9px; color: #052338; line-height: 1.4; }
    table { width: 100%; border-collapse: collapse; }
    td, th { vertical-align: top; padding: 5px 6px; }
    .brand { font-size: 16px; font-weight: bold; }
    .title { font-size: 14px; font-weight: bold; text-align: right; }
    .rule { border-top: 2px solid #FF4B14; margin: 10px 0 12px 0; }
    .lines th { background: #E8EEF2; text-align: left; font-size: 7.5px; text-transform: uppercase; color: #2E4457; }
    .lines td { border-bottom: 1px solid #E6E4E0; }
    .num { text-align: right; white-space: nowrap; }
    .total td { font-weight: bold; border-top: 1.5px solid #052338; }
    .small { font-size: 7.5px; color: #6A7581; }
    h2 { font-size: 10.5px; margin: 14px 0 4px 0; }
    .box { width: 26px; }
</style>
</head>
<body>
<table><tr>
    <td style="padding:0"><div class="brand">{{ $r['taxable_person']['name'] }}</div><div class="small">TRN {{ $r['taxable_person']['trn'] ?: 'not recorded' }}</div></td>
    <td style="padding:0"><div class="title">VAT return (VAT201)</div><div class="num">{{ $r['period'] }} · {{ $d($r['from']) }} to {{ $d($r['to']) }}<br>Due {{ $d($r['due']) }}</div></td>
</tr></table>
<div class="rule"></div>
@isset($r['filing'])
    <div>Filed on {{ $d($r['filing']['filed_on']) }} · FTA reference {{ $r['filing']['fta_reference'] }} · recorded by {{ $r['filing']['recorded_by'] }}</div>
@else
    <div>Working copy, not filed.</div>
@endisset
<div class="small">All amounts in AED. Prepared from the ledger of Gala Guests Accounting.</div>

<h2>VAT on sales and all other outputs</h2>
<table class="lines">
    <tr><th class="box">Box</th><th>Description</th><th class="num">Amount</th><th class="num">VAT amount</th><th class="num">Adjustment</th></tr>
    @foreach (V::OUTPUT_BOXES as $box)
        <tr><td>{{ $box }}</td><td>{{ $r['boxes'][$box]['label'] }}</td><td class="num">{{ Money::format($r['boxes'][$box]['amount']) }}</td><td class="num">{{ Money::format($r['boxes'][$box]['vat']) }}</td><td class="num">{{ Money::format($r['boxes'][$box]['adjustment']) }}</td></tr>
    @endforeach
    <tr class="total"><td>8</td><td>Totals</td><td class="num">{{ Money::format($r['totals']['8']['amount']) }}</td><td class="num">{{ Money::format($r['totals']['8']['vat']) }}</td><td class="num">{{ Money::format($r['totals']['8']['adjustment']) }}</td></tr>
</table>

<h2>VAT on expenses and all other inputs</h2>
<table class="lines">
    <tr><th class="box">Box</th><th>Description</th><th class="num">Amount</th><th class="num">Recoverable VAT</th><th class="num">Adjustment</th></tr>
    @foreach (V::INPUT_BOXES as $box)
        <tr><td>{{ $box }}</td><td>{{ $r['boxes'][$box]['label'] }}</td><td class="num">{{ Money::format($r['boxes'][$box]['amount']) }}</td><td class="num">{{ Money::format($r['boxes'][$box]['vat']) }}</td><td class="num">{{ Money::format($r['boxes'][$box]['adjustment']) }}</td></tr>
    @endforeach
    <tr class="total"><td>11</td><td>Totals</td><td class="num">{{ Money::format($r['totals']['11']['amount']) }}</td><td class="num">{{ Money::format($r['totals']['11']['vat']) }}</td><td class="num">{{ Money::format($r['totals']['11']['adjustment']) }}</td></tr>
</table>

<h2>Net VAT due</h2>
<table class="lines" style="width:70%">
    @foreach (['12', '13', '14'] as $box)
        <tr @if ($box === '14') class="total" @endif><td class="box">{{ $box }}</td><td>{{ $r['totals'][$box]['label'] }}</td><td class="num">{{ Money::format($r['totals'][$box]['vat']) }}</td></tr>
    @endforeach
    <tr><td>15</td><td>Refund requested</td><td class="num">{{ ($r['refund_requested'] ?? false) ? 'Yes' : 'No' }}</td></tr>
    <tr><td></td><td>Profit margin scheme used</td><td class="num">No</td></tr>
</table>

@if (! empty($r['adjustments']))
    <h2>Adjustments</h2>
    <table class="lines">
        <tr><th class="box">Box</th><th>Note</th><th>Route</th><th>Journal</th><th class="num">VAT</th></tr>
        @foreach ($r['adjustments'] as $adjustment)
            <tr><td>{{ $adjustment['box'] }}</td><td>{{ $adjustment['note'] }}</td><td>{{ str_replace('_', ' ', $adjustment['correction_route']) }}</td><td>{{ $adjustment['journal'] }}</td><td class="num">{{ Money::format($adjustment['vat']) }}</td></tr>
        @endforeach
    </table>
@endif

<h2>Tie-out to the ledger</h2>
<table class="lines">
    <tr><th>Check</th><th class="num">Return</th><th class="num">Ledger</th><th>Result</th></tr>
    @foreach ($r['tie_out'] as $tie)
        <tr><td>{{ $tie['label'] }}</td><td class="num">{{ $tie['return'] !== null ? Money::format($tie['return']) : '' }}</td><td class="num">{{ $tie['ledger'] !== null ? Money::format($tie['ledger']) : '' }}</td><td>{{ $tie['ok'] ? 'Ties' : 'FAILS' }}</td></tr>
    @endforeach
</table>

@foreach ($r['warnings'] ?? [] as $warning)
    <p class="small">{{ $warning['channel'] }} host commissions of {{ Money::format($warning['amount']) }} in this period are on no VAT return.</p>
@endforeach
</body>
</html>
