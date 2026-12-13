@php use App\Support\Money; $p = $s['position_at_finalisation']; @endphp
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<title>Owner statement {{ $s['number'] }}</title>
<style>
    @page { margin: 36px 36px 60px 36px; }
    body { font-family: 'DejaVu Sans', sans-serif; font-size: 9px; color: #052338; line-height: 1.4; }
    table { width: 100%; border-collapse: collapse; }
    td, th { vertical-align: top; padding: 5px 6px; }
    .brand { font-size: 18px; font-weight: bold; letter-spacing: 1px; }
    .title { font-size: 15px; font-weight: bold; text-align: right; }
    .rule { border-top: 2px solid #FF4B14; margin: 10px 0 12px 0; }
    .lines th { background: #E8EEF2; text-align: left; font-size: 7.5px; text-transform: uppercase; color: #2E4457; }
    .lines td, .summary td { border-bottom: 1px solid #E6E4E0; }
    .num { text-align: right; white-space: nowrap; }
    .group { background: #F6F4F1; font-weight: bold; }
    .total td { font-weight: bold; border-top: 1.5px solid #052338; }
    .small { font-size: 7.5px; color: #6A7581; }
    h2 { font-size: 11px; margin: 16px 0 4px 0; }
    .half { width: 60%; }
    .footer { position: fixed; bottom: -42px; left: 0; right: 0; border-top: 1px solid #D5D2CC; padding-top: 5px; font-size: 7.5px; color: #6A7581; }
</style>
</head>
<body>
<div class="footer">Statement {{ $s['number'] }} · finalised {{ \Carbon\CarbonImmutable::parse($s['finalised_on'])->format('d M Y') }} · SHA-256 {{ $hash }}</div>
<table><tr>
    <td style="padding:0"><div class="brand">GALA GUESTS</div><div class="small">Vacation Homes · managing agent</div></td>
    <td style="padding:0"><div class="title">Owner statement</div><div class="num">{{ $s['number'] }}<br>{{ $s['period_label'] }}</div></td>
</tr></table>
<div class="rule"></div>
<div><strong>{{ $s['landlord']['legal_name'] }}</strong> ({{ $s['landlord']['code'] }})@if ($s['landlord']['vat_registered']) · TRN {{ $s['landlord']['trn'] }}@endif</div>
<div class="small">All amounts in AED. This statement is taken from your ledger with Gala Guests and equals it exactly.</div>

<h2>Reservations</h2>
@include('statements._body', ['s' => $s, 'links' => false])

<h2>Balance</h2>
<div class="half">@include('statements._summary', ['s' => $s])</div>

<h2>Payable on {{ \Carbon\CarbonImmutable::parse($s['finalised_on'])->format('d M Y') }}</h2>
<div class="half">
<table class="summary">
    <tr><td>Held by Gala Guests</td><td class="num">{{ Money::format($p['held']) }}</td></tr>
    @foreach ($p['items'] as $item)
        <tr><td>Kept back for reservation {{ $item['hostaway_reservation_id'] }} ({{ $item['pro_forma'] }}, not yet a tax invoice): expected management fee, cleaning and government fees</td><td class="num">{{ Money::format(-(float) $item['total']) }}</td></tr>
    @endforeach
    <tr class="total"><td>Payable to you</td><td class="num">{{ Money::format($p['payable']) }}</td></tr>
</table>
</div>
@if ($s['landlord']['vat_registered'])
    <p class="small">VAT collected from guests in your name is included in your balance and is yours to declare on your own VAT return. VAT on the management fee is shown on Gala Guests' tax invoices to you.</p>
@endif
</body>
</html>
