@php use App\Support\Money; $o = $s['owner_account']; @endphp
<table class="table summary">
    <tbody>
    <tr><td>Reservations listed (cancelled)</td><td class="num text-right tabular-nums">{{ $s['kpis']['reservations'] }} ({{ $s['kpis']['cancelled'] }})</td></tr>
    <tr><td>Nights sold / nights in month</td><td class="num text-right tabular-nums">{{ $s['kpis']['nights_sold'] }} / {{ $s['kpis']['nights_available'] }} ({{ $s['kpis']['occupancy'] }}%)</td></tr>
    <tr><td>Average nightly rental revenue</td><td class="num text-right tabular-nums">{{ Money::format($s['kpis']['adr']) }}</td></tr>
    <tr><td>Rental revenue (pro rata)</td><td class="num text-right tabular-nums">{{ Money::format($s['totals']['revenue']) }}</td></tr>
    @if ((float) $s['totals']['vat'] !== 0.0)<tr><td>Guest VAT</td><td class="num text-right tabular-nums">{{ Money::format($s['totals']['vat']) }}</td></tr>@endif
    <tr><td>Less OTA charges</td><td class="num text-right tabular-nums">{{ Money::format(-(float) $s['totals']['ota_charges']) }}</td></tr>
    <tr><td>Less management fee</td><td class="num text-right tabular-nums">{{ Money::format(-(float) $s['totals']['management_fee']) }}</td></tr>
    <tr class="font-semibold"><td>Owner share earned in {{ $s['period_label'] }}</td><td class="num text-right tabular-nums">{{ Money::format($s['totals']['owner_share']) }}</td></tr>
    <tr><td>Expenses and extras ({{ count($s['expenses'] ?? []) }})</td><td class="num text-right tabular-nums">{{ Money::format($s['expenses_total'] ?? 0) }}</td></tr>
    <tr class="total font-semibold"><td>Net to owner for {{ $s['period_label'] }}</td><td class="num text-right tabular-nums">{{ Money::format($s['net_to_owner'] ?? $s['totals']['owner_share']) }}</td></tr>
    @if ((float) ($s['adjustments_total'] ?? 0) !== 0.0)
        <tr><td>Adjustments to earlier statements ({{ count($s['adjustments']) }})</td><td class="num text-right tabular-nums">{{ Money::format($s['adjustments_total']) }}</td></tr>
        <tr class="font-semibold"><td>Net to owner including adjustments</td><td class="num text-right tabular-nums">{{ Money::format($s['net_with_adjustments']) }}</td></tr>
    @endif
    <tr><td>Still to come from existing bookings ({{ $s['future_totals']['nights'] }} nights)</td><td class="num text-right tabular-nums">{{ Money::format($s['future_totals']['owner_share']) }}</td></tr>
    </tbody>
</table>
@if ($o && ! isset($o['error']))
    <table class="table summary" style="margin-top:8px">
        <tbody>
        <tr class="group"><td colspan="2">Owner account, {{ $s['landlord']['code'] }} ({{ $o['properties'] }} {{ \Illuminate\Support\Str::plural('property', $o['properties']) }}, ledger check, date of supply)</td></tr>
        <tr><td>Opening balance</td><td class="num text-right tabular-nums">{{ Money::format($o['opening']) }}</td></tr>
        <tr><td>Owner share posted this month</td><td class="num text-right tabular-nums">{{ Money::format($o['owner_share']) }}</td></tr>
        @if ((float) $o['adjustments'] !== 0.0)<tr><td>Adjustments</td><td class="num text-right tabular-nums">{{ Money::format($o['adjustments']) }}</td></tr>@endif
        @foreach ($o['payouts'] as $p)
            <tr><td>Paid to owner {{ $p['date'] }} {{ $p['bank_reference'] }}</td><td class="num text-right tabular-nums">{{ Money::format(-(float) $p['amount']) }}</td></tr>
        @endforeach
        <tr class="total font-semibold"><td>Closing balance due to owner</td><td class="num text-right tabular-nums">{{ Money::format($o['closing']) }}</td></tr>
        </tbody>
    </table>
@endif
