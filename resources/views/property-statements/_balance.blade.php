@php use App\Support\Money; $b = $s['owner_balance'] ?? null; @endphp
@if ($b)
    @if (($s['adjustments'] ?? []) !== [])
        <table class="table lines">
            <thead><tr><th>Adjustment to an earlier statement</th><th>Why</th><th class="num text-right">Shown before</th><th class="num text-right">Due now</th><th class="num text-right">Adjustment</th></tr></thead>
            <tbody>
            @foreach ($s['adjustments'] as $a)
                <tr>
                    <td>{{ $a['label'] }}</td>
                    <td>{{ $a['reason'] }}</td>
                    <td class="num text-right tabular-nums">{{ Money::format($a['shown_before']) }}</td>
                    <td class="num text-right tabular-nums">{{ Money::format($a['due_now']) }}</td>
                    <td class="num text-right tabular-nums">{{ Money::format($a['amount']) }}</td>
                </tr>
            @endforeach
            </tbody>
            <tfoot><tr class="total font-semibold"><td colspan="4">Total adjustments for this property</td><td class="num text-right tabular-nums">{{ Money::format($s['adjustments_total']) }}</td></tr></tfoot>
        </table>
    @endif
    @php $multi = count($b['properties']) > 1; @endphp
    <table class="table summary" @if (($s['adjustments'] ?? []) !== []) style="margin-top:8px" @endif>
        <tbody>
        <tr class="group"><td colspan="2">Owner balance, {{ $s['landlord']['code'] }} {{ $s['landlord']['legal_name'] }}@if ($multi) (all {{ count($b['properties']) }} properties)@endif</td></tr>
        <tr><td>Balance brought forward from earlier statements</td><td class="num text-right tabular-nums">{{ Money::format($b['brought_forward']) }}</td></tr>
        <tr><td>Adjustments to earlier statements ({{ count($b['adjustments']) }})</td><td class="num text-right tabular-nums">{{ Money::format($b['adjustments_total']) }}</td></tr>
        @if ($multi)
            @foreach ($b['properties'] as $p)
                @if ((float) $p['net'] !== 0.0 || $p['id'] === $s['property']['id'])
                    <tr><td>Net to owner {{ $s['period_label'] }}: {{ $p['name'] }}</td><td class="num text-right tabular-nums">{{ Money::format($p['net']) }}</td></tr>
                @endif
            @endforeach
        @else
            <tr><td>Net to owner for {{ $s['period_label'] }}</td><td class="num text-right tabular-nums">{{ Money::format($b['net']) }}</td></tr>
        @endif
        @foreach ($b['other'] as $o)
            <tr><td>{{ $o['label'] }} ({{ \Carbon\CarbonImmutable::parse($o['date'])->format('d M') }})</td><td class="num text-right tabular-nums">{{ Money::format($o['amount']) }}</td></tr>
        @endforeach
        @foreach ($b['payouts'] as $p)
            <tr><td>Paid to owner {{ \Carbon\CarbonImmutable::parse($p['date'])->format('d M Y') }}@if ($p['bank_reference']) · {{ $p['bank_reference'] }}@endif</td><td class="num text-right tabular-nums">{{ Money::format(-(float) $p['amount']) }}</td></tr>
        @endforeach
        <tr class="total font-semibold"><td>Balance carried forward ({{ (float) $b['closing'] >= 0 ? 'credit, due to owner' : 'debit, owed by owner' }})</td><td class="num text-right tabular-nums">{{ Money::format($b['closing']) }}</td></tr>
        <tr><td colspan="2" class="small text-xs text-slate-500">{{ $b['position_label'] }}. Payout rule: {{ $b['payout_rule_label'] }}. Carried from {{ \Carbon\CarbonImmutable::parse($b['from'].'-01')->format('M Y') }}.</td></tr>
        </tbody>
    </table>
@endif
