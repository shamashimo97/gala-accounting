<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<title>Financial statements</title>
<style>
    @page { margin: 36px 36px 60px 36px; }
    body { font-family: 'DejaVu Sans', sans-serif; font-size: 8.5px; color: #052338; line-height: 1.35; }
    table { width: 100%; border-collapse: collapse; }
    td, th { vertical-align: top; padding: 4px 6px; }
    .brand { font-size: 18px; font-weight: bold; letter-spacing: 1px; }
    .title { font-size: 15px; font-weight: bold; text-align: right; }
    .rule { border-top: 2px solid #FF4B14; margin: 10px 0 12px 0; }
    .lines th { background: #E8EEF2; text-align: left; font-size: 7.5px; text-transform: uppercase; color: #2E4457; }
    .lines td { border-bottom: 1px solid #E6E4E0; }
    .num { text-align: right; white-space: nowrap; }
    .group td { background: #F6F4F1; font-weight: bold; }
    .subtotal td { font-weight: bold; }
    .total td { font-weight: bold; border-top: 1.5px solid #052338; }
    .small { font-size: 7.5px; color: #6A7581; }
    .alert { border: 1px solid #F59E0B; background: #FFFBEB; padding: 5px 8px; margin: 4px 0; }
    h2 { font-size: 12px; margin: 14px 0 6px 0; }
    .page-break { page-break-after: always; }
    .footer { position: fixed; bottom: -42px; left: 0; right: 0; border-top: 1px solid #D5D2CC; padding-top: 5px; font-size: 7.5px; color: #6A7581; }
</style>
</head>
<body>
<div class="footer">{{ $p['entity'] }} · financial statements {{ $p['period']['label'] }} · generated {{ $p['generated_at'] }} (Dubai) from the posted ledger · unaudited management accounts</div>
<table><tr>
    <td style="padding:0"><div class="brand">GALA GUESTS</div><div class="small">{{ $p['company']->legal_name }}@if ($p['company']->trn) · TRN {{ $p['company']->trn }}@endif</div></td>
    <td style="padding:0"><div class="title">Financial statements</div><div class="num">{{ $p['entity'] }}<br>{{ $p['period']['label'] }}@if ($p['period']['compare'])<br><span class="small">Comparative: {{ $p['period']['compare']['label'] }}</span>@endif</div></td>
</tr></table>
<div class="rule"></div>
<div class="small">All amounts in AED. Negative figures in brackets. Prepared on the accrual basis from the double-entry journals; memo entries excluded.</div>
@include('financials._tables', ['p' => $p, 'pdf' => true])
</body>
</html>
