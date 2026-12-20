@php
    $money = fn ($v) => number_format((float) $v, 2);
    $date = fn ($v) => $v ? \Carbon\CarbonImmutable::parse($v)->format('d M Y') : '';
    $isCredit = isset($d['credit']);
    $proForma = ! $d['is_tax_document'];
    $showVat = (bool) $d['vat_registered_supplier'];
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<title>{{ $d['title'] }} {{ $d['serial'] }}</title>
<style>
    @page { margin: 36px 40px 70px 40px; }
    body { font-family: 'DejaVu Sans', sans-serif; font-size: 10px; color: #052338; line-height: 1.45; }
    table { width: 100%; border-collapse: collapse; }
    td, th { vertical-align: top; }
    .brand { font-size: 20px; font-weight: bold; letter-spacing: 1px; }
    .brand small { display: block; font-size: 8px; font-weight: normal; letter-spacing: 2px; color: #6A7581; }
    .title { font-size: 16px; font-weight: bold; text-align: right; }
    .meta td { text-align: right; padding: 1px 0; }
    .meta .k { color: #6A7581; padding-right: 8px; }
    .rule { border-top: 2px solid #FF4B14; margin: 12px 0 14px 0; }
    .agent { background: #E8EEF2; padding: 8px 10px; margin-bottom: 14px; }
    .label { font-size: 8px; text-transform: uppercase; letter-spacing: 1px; color: #6A7581; margin-bottom: 3px; }
    .party { font-size: 11px; font-weight: bold; }
    .box { padding-right: 16px; }
    .lines { margin-top: 16px; }
    .lines th { background: #E8EEF2; text-align: left; font-size: 8px; text-transform: uppercase; letter-spacing: .5px; padding: 6px; color: #2E4457; }
    .lines td { padding: 6px; border-bottom: 1px solid #E6E4E0; }
    .waterfall td, .waterfall th { padding: 2px 6px; font-size: 9px; line-height: 1.3; }
    .waterfall .item td { padding: 1px 6px 1px 18px; font-size: 8px; color: #6A7581; border-bottom: none; }
    .num { text-align: right; white-space: nowrap; }
    .totals { margin-top: 10px; width: 46%; margin-left: 54%; }
    .totals td { padding: 3px 6px; }
    .totals .grand td { font-size: 12px; font-weight: bold; border-top: 2px solid #052338; padding-top: 6px; }
    .note { margin-top: 14px; color: #2E4457; }
    .stamp { border: 1px solid #D99A00; background: #FFF0C7; color: #7A5600; padding: 6px 10px; margin-bottom: 12px; font-weight: bold; text-align: center; }
    .small { font-size: 8px; color: #6A7581; }
    .footer { position: fixed; bottom: -50px; left: 0; right: 0; border-top: 1px solid #D5D2CC; padding-top: 6px; font-size: 8px; color: #6A7581; }
    .mono { font-family: 'DejaVu Sans Mono', monospace; }
</style>
</head>
<body>
<div class="footer">
    {{ $d['agent']['name'] }}@if (! empty($d['agent']['address'])) · {{ $d['agent']['address'] }}@endif
    @if (! empty($d['agent']['email'])) · {{ $d['agent']['email'] }}@endif
    @if (! empty($d['agent']['phone'])) · {{ $d['agent']['phone'] }}@endif
    @if (isset($d['verification']))
        <br>Verification: <span class="mono">{{ $d['verification']['chain_hash'] }}</span> · no. {{ $d['verification']['chain_position'] }} in series · previous <span class="mono">{{ substr($d['verification']['prev_hash'], 0, 16) }}</span>
    @else
        <br>This pro forma is not a tax invoice and carries no tax serial number.
    @endif
</div>

<table>
    <tr>
        <td style="width: 45%">
            <div class="brand">GALA GUESTS<small>VACATION HOMES</small></div>
        </td>
        <td>
            <div class="title">{{ $d['title'] }}</div>
            <table class="meta">
                <tr><td class="k">{{ $proForma ? 'Pro forma no.' : ($isCredit ? 'Credit note no.' : 'Invoice no.') }}</td><td style="width: 150px"><strong>{{ $d['serial'] }}</strong>{{ $proForma && $d['version'] > 1 ? ' (version '.$d['version'].')' : '' }}</td></tr>
                @if (! empty($d['master_serial']) && $d['master_serial'] !== $d['serial'])
                    <tr><td class="k">Gala register no.</td><td>{{ $d['master_serial'] }}</td></tr>
                @endif
                <tr><td class="k">Issue date</td><td>{{ $date($d['issue_date']) }}</td></tr>
                <tr><td class="k">Date of supply</td><td>{{ $date($d['date_of_supply']) }}</td></tr>
            </table>
        </td>
    </tr>
</table>
<div class="rule"></div>

@if (! empty($d['sample']))
    <div class="stamp">SAMPLE — LAYOUT PREVIEW ONLY, NOT A REAL DOCUMENT</div>
@endif
@if ($proForma)
    <div class="stamp">PRO FORMA — NOT A TAX INVOICE</div>
@endif

@if ($isCredit)
    <div class="agent">
        This {{ strtolower($d['title']) }} credits in full {{ $d['side'] === 'fee' ? 'tax invoice' : 'invoice' }} <strong>{{ $d['credit']['credits_serial'] }}</strong>
        @if (! empty($d['credit']['credits_master_serial']) && $d['credit']['credits_master_serial'] !== $d['credit']['credits_serial']) (Gala register no. {{ $d['credit']['credits_master_serial'] }}) @endif
        dated {{ $date($d['credit']['credits_issue_date']) }}. Reason: {{ $d['credit']['reason'] }}
    </div>
@endif

<table>
    <tr>
        <td class="box" style="width: 50%">
            <div class="label">Supplier</div>
            <div class="party">{{ $d['supplier']['name'] }}</div>
            <div>{{ $d['supplier']['address'] }}</div>
            @if (! empty($d['supplier']['trn']))<div>TRN {{ $d['supplier']['trn'] }}</div>@endif
        </td>
        <td class="box">
            <div class="label">{{ $d['side'] === 'guest' ? 'Guest' : 'Customer' }}</div>
            <div class="party">{{ $d['recipient']['name'] }}</div>
            @if (! empty($d['recipient']['address']))<div>{{ $d['recipient']['address'] }}</div>@endif
            @if (! empty($d['recipient']['trn']))<div>TRN {{ $d['recipient']['trn'] }}</div>@endif
        </td>
    </tr>
</table>

<table style="margin-top: 14px">
    <tr>
        <td class="box" style="width: 50%">
            <div class="label">Stay</div>
            <div><strong>{{ $d['stay']['property'] }}</strong></div>
            <div>{{ $date($d['stay']['check_in']) }} to {{ $date($d['stay']['check_out']) }} · {{ $d['stay']['nights'] }} {{ $d['stay']['nights'] == 1 ? 'night' : 'nights' }}@if (! empty($d['stay']['guests'])) · {{ $d['stay']['guests'] }} {{ $d['stay']['guests'] == 1 ? 'guest' : 'guests' }}@endif</div>
        </td>
        <td class="box">
            <div class="label">Reservation reference</div>
            <div>Channel: {{ $d['stay']['channel'] }}@if (! empty($d['stay']['confirmation_code'])) · Confirmation code {{ $d['stay']['confirmation_code'] }}@endif</div>
            <div>Hostaway reservation ID {{ $d['stay']['hostaway_reservation_id'] }}</div>
        </td>
    </tr>
</table>

<table class="lines">
    <thead>
        <tr>
            <th>Description</th>
            <th class="num">Qty</th>
            <th class="num">Unit price</th>
            <th class="num">Discount</th>
            <th class="num">Net (AED)</th>
            @if ($showVat)
                <th class="num">VAT rate</th>
                <th class="num">VAT (AED)</th>
            @endif
            <th class="num">{{ $showVat ? 'Gross (AED)' : 'Amount (AED)' }}</th>
        </tr>
    </thead>
    <tbody>
    @foreach ($d['lines'] as $line)
        <tr>
            <td>{{ $line['description'] }}</td>
            <td class="num">{{ rtrim(rtrim(number_format((float) $line['quantity'], 2), '0'), '.') }}</td>
            <td class="num">{{ $money($line['unit_price']) }}</td>
            <td class="num">{{ (float) $line['discount'] != 0 ? $money($line['discount']) : '—' }}</td>
            <td class="num">{{ $money($line['net']) }}</td>
            @if ($showVat)
                <td class="num">{{ $line['vat_rate'] !== null ? rtrim(rtrim(number_format((float) $line['vat_rate'], 2), '0'), '.').'%' : 'No VAT' }}</td>
                <td class="num">{{ $money($line['vat']) }}</td>
            @endif
            <td class="num">{{ $money($line['gross']) }}</td>
        </tr>
    @endforeach
    </tbody>
</table>

<table class="totals">
    @if ($showVat)
        <tr><td>Total excluding VAT</td><td class="num">AED {{ $money($d['totals']['net']) }}</td></tr>
        <tr><td>VAT</td><td class="num">AED {{ $money($d['totals']['vat']) }}</td></tr>
    @endif
    <tr class="grand"><td>{{ $isCredit ? 'Total credited' : ($showVat ? 'Total payable including VAT' : 'Total') }}</td><td class="num">AED {{ $money($d['totals']['gross']) }}</td></tr>
    @if (! empty($d['payment']))
        <tr><td>Amount paid via {{ $d['payment']['via'] }}</td><td class="num">AED {{ $money($d['payment']['paid']) }}</td></tr>
        <tr><td>Balance due</td><td class="num">AED {{ $money($d['payment']['balance']) }}</td></tr>
    @endif
</table>

<div class="note">{{ $d['vat_note'] }}</div>

@if (! empty($d['fee']))
    <div class="note">
        <div class="label">How the management fee was calculated</div>
        Fee base AED {{ $money($d['fee']['fee_base']) }} × {{ $d['fee']['fee_percent'] }}%:
        accommodation {{ $money($d['fee']['inputs']['accommodation']) }}
        + other revenue fees {{ $money($d['fee']['inputs']['other_revenue_fees']) }}
        @if ((float) $d['fee']['inputs']['discounts'] != 0) less discounts {{ $money(abs((float) $d['fee']['inputs']['discounts'])) }} @endif
        less OTA host commission {{ $money($d['fee']['inputs']['ota_host_commission']) }}
        less OTA payment processing {{ $money($d['fee']['inputs']['ota_payment_processing']) }}.
        <span class="small">Basis: {{ str_replace('_', ' ', $d['fee']['basis']) }}. Total guest paid {{ $money($d['fee']['inputs']['total_guest_paid']) }}; cleaning fee {{ $money($d['fee']['inputs']['cleaning_fee']) }}; pass-through government fees {{ $money($d['fee']['inputs']['pass_through_fees']) }}; guest VAT {{ $money($d['fee']['inputs']['guest_vat']) }} ({{ $d['fee']['guest_vat_in_base'] }}).</span>
    </div>
@endif

@if (! empty($d['fee']) && ! $isCredit)
    @php $w = \App\Services\Documents\SettlementWaterfall::fromFee($d['fee'], $d['stay']['channel'] ?? 'Channel'); @endphp
    <div class="note">
        <div class="label">From guest paid to zero</div>
        <table class="lines waterfall" style="margin-top: 4px">
            <thead><tr><th>Step</th><th class="num">%</th><th class="num">Amount (AED)</th><th class="num">Balance (AED)</th><th>Note</th></tr></thead>
            <tbody>
            @foreach ($w['rows'] as $row)
                <tr @if ($row['kind'] !== 'less') style="font-weight: bold; background: #F4F6F8" @endif>
                    <td>{{ $row['kind'] === 'less' ? 'Less ' : ($row['kind'] === 'total' ? '= ' : '') }}{{ $row['label'] }}</td>
                    <td class="num">{{ $row['percent'] !== null ? $row['percent'].'%' : '' }}</td>
                    <td class="num">{{ $row['kind'] === 'total' ? '' : $money($row['amount']) }}</td>
                    <td class="num">{{ $money($row['balance']) }}</td>
                    <td class="small">{{ $row['note'] }}</td>
                </tr>
                @if ($row['kind'] === 'start')
                    @foreach ($w['guest_items'] as $item)
                        <tr class="item"><td>{{ $item['label'] }}</td><td></td><td class="num">{{ $money($item['amount']) }}</td><td></td><td></td></tr>
                    @endforeach
                @endif
            @endforeach
            </tbody>
        </table>
        <div class="small" style="margin-top: 4px">Owner receives AED {{ $money($w['owner_receives']) }} for this reservation.@if ($w['payout_check']) Channel payout figure AED {{ $money($w['payout_check']['channel_figure']) }} (difference {{ $money($w['payout_check']['difference']) }}).@endif</div>
    </div>
@endif

@if (! empty($d['footer']))
    <div class="note small">{{ $d['footer'] }}</div>
@endif
</body>
</html>
