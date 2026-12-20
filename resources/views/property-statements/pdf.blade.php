@php use App\Support\Money; @endphp
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<title>Property statement {{ $s['number'] }}</title>
<style>
    @page { margin: 32px 30px 56px 30px; }
    body { font-family: 'DejaVu Sans', sans-serif; font-size: 8px; color: #052338; line-height: 1.35; }
    table { width: 100%; border-collapse: collapse; }
    td, th { vertical-align: top; padding: 4px 4px; }
    .brand { font-size: 18px; font-weight: bold; letter-spacing: 1px; }
    .title { font-size: 15px; font-weight: bold; text-align: right; }
    .rule { border-top: 2px solid #FF4B14; margin: 10px 0 12px 0; }
    .lines th { background: #E8EEF2; text-align: left; font-size: 7px; text-transform: uppercase; color: #2E4457; }
    .lines td, .summary td { border-bottom: 1px solid #E6E4E0; }
    .num, .text-right { text-align: right; white-space: nowrap; }
    .group { background: #F6F4F1; font-weight: bold; }
    .total td { font-weight: bold; border-top: 1.5px solid #052338; }
    .small, .text-xs { font-size: 6.8px; color: #6A7581; }
    .text-slate-400 { color: #9AA3AC; }
    h2 { font-size: 11px; margin: 14px 0 4px 0; }
    .half { width: 62%; }
    .footer { position: fixed; bottom: -40px; left: 0; right: 0; border-top: 1px solid #D5D2CC; padding-top: 5px; font-size: 7px; color: #6A7581; }
</style>
</head>
<body>
<div class="footer">Property statement {{ $s['number'] }} · finalised {{ \Carbon\CarbonImmutable::parse($s['finalised_on'])->format('d M Y') }} · SHA-256 {{ $hash }}</div>
<table><tr>
    <td style="padding:0"><div class="brand">GALA GUESTS</div><div class="small">Vacation Homes · managing agent</div></td>
    <td style="padding:0"><div class="title">Owner statement</div><div class="num">{{ $s['number'] }}<br>{{ $s['period_label'] }}: {{ \Carbon\CarbonImmutable::parse($s['from'])->format('d M') }} to {{ \Carbon\CarbonImmutable::parse($s['to'])->format('d M Y') }}</div></td>
</tr></table>
<div class="rule"></div>
<div><strong>{{ $s['property']['name'] }}</strong></div>
<div>{{ $s['landlord']['legal_name'] }} ({{ $s['landlord']['code'] }})@if ($s['landlord']['vat_registered']) · TRN {{ $s['landlord']['trn'] }}@endif @if ($s['fee_agreement']) · {{ $s['fee_agreement'] }}@endif</div>
<div class="small">All amounts in AED. Every stay that touches the month is listed; a stay that crosses the month end is shared pro rata by night, and the nights after the month are shown under "Still to come". Cleaning fees are retained by Gala Guests and government fees are paid to DTCM; neither forms part of the owner share. Expenses are deducted and extras added to give the net to owner.</div>

<h2>Reservations</h2>
@include('property-statements._body', ['s' => $s, 'links' => false])

<h2>Expenses and extras</h2>
@include('property-statements._expenses', ['s' => $s])

<h2>Summary</h2>
<div class="half">@include('property-statements._summary', ['s' => $s])</div>

@if ($s['owner_balance'] ?? null)
<h2>Owner balance</h2>
<div>@include('property-statements._balance', ['s' => $s])</div>
@endif

<h2>Still to come from existing bookings</h2>
@include('property-statements._future', ['s' => $s, 'links' => false])

@if (($s['reconciliation']['pulled'] ?? false))
    <p class="small">Reconciled with Hostaway on {{ \Carbon\CarbonImmutable::parse($s['reconciled_at'])->timezone(config('gala.timezone'))->format('d M Y H:i') }}: {{ count($s['reconciliation']['differences'] ?? []) }} difference(s).</p>
@endif
</body>
</html>
