@php use App\Support\Money; @endphp
<table class="table summary">
    <tbody>
    <tr><td>Opening balance</td><td class="text-right num tabular-nums">{{ Money::format($s['opening']) }}</td></tr>
    <tr><td>Owner share for {{ $s['period_label'] }}</td><td class="text-right num tabular-nums">{{ Money::format($s['totals']['owner_share']) }}</td></tr>
    @foreach ($s['adjustments'] as $a)
        <tr><td>Adjustment {{ $a['ref'] }}: {{ $a['description'] }}</td><td class="text-right num tabular-nums">{{ Money::format($a['amount']) }}</td></tr>
    @endforeach
    @foreach ($s['payouts'] as $p)
        <tr><td>{{ (float) $p['amount'] < 0 ? 'Payout reversed' : 'Payout' }} on {{ \Carbon\CarbonImmutable::parse($p['date'])->format('d M Y') }}{{ $p['bank_reference'] ? ' · '.$p['bank_reference'] : '' }}</td><td class="text-right num tabular-nums">{{ Money::format(-(float) $p['amount']) }}</td></tr>
    @endforeach
    <tr class="font-semibold total"><td>Closing balance held by Gala Guests</td><td class="text-right num tabular-nums">{{ Money::format($s['closing']) }}</td></tr>
    </tbody>
</table>
