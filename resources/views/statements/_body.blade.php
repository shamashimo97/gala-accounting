@php
    use App\Support\Money;
    // $s: the statement array. $links: whether to link serials (screen) or not (PDF).
    $vat = $s['landlord']['vat_registered'];
    $cols = $vat ? 10 : 8;
    $d = fn ($v) => $v ? \Carbon\CarbonImmutable::parse($v)->format('d M') : '';
@endphp
<table class="table lines">
    <thead>
    <tr>
        <th>Reservation</th><th>Invoice</th>
        <th class="text-right num">{{ $vat ? 'Revenue (net)' : 'Revenue' }}</th>
        @if ($vat)<th class="text-right num">VAT collected</th>@endif
        <th class="text-right num">Govt fees</th>
        <th class="text-right num">OTA charges</th>
        <th class="text-right num">Mgmt fee</th>
        @if ($vat)<th class="text-right num">VAT on fee</th>@endif
        <th class="text-right num">Cleaning</th>
        <th class="text-right num">Owner share</th>
    </tr>
    </thead>
    <tbody>
    @forelse ($s['properties'] as $group)
        <tr><td colspan="{{ $cols }}" class="font-semibold group">{{ $group['property'] }}</td></tr>
        @foreach ($group['reservations'] as $r)
            <tr>
                <td>
                    @if ($links)<a class="text-brand-600 hover:underline" href="{{ route('reservations.show', $r['reservation_id']) }}#lifecycle">{{ $r['hostaway_reservation_id'] }}</a>@else{{ $r['hostaway_reservation_id'] }}@endif
                    <div class="small text-xs text-slate-500">{{ $r['channel'] }} · {{ $d($r['check_in']) }} – {{ $d($r['check_out']) }}</div>
                </td>
                <td>
                    @if ($r['guest_document'])
                        @if ($links)<a class="text-brand-600 hover:underline" href="{{ route('documents.show', $r['guest_document_id']) }}">{{ $r['guest_document'] }}</a>@else{{ $r['guest_document'] }}@endif
                    @endif
                    @if ($r['fee_document'])<div class="small text-xs text-slate-500">Fee: {{ $r['fee_document'] }}</div>@endif
                    @unless ($r['invoiced'])<div class="small text-xs font-semibold text-amber-700">Pro forma, not yet a tax invoice</div>@endunless
                    @foreach ($r['credit_notes'] as $note)<div class="small text-xs text-slate-500">Credit note {{ $note }}</div>@endforeach
                </td>
                <td class="text-right num tabular-nums">{{ Money::format($r['revenue']) }}</td>
                @if ($vat)<td class="text-right num tabular-nums">{{ Money::format($r['vat_collected']) }}</td>@endif
                <td class="text-right num tabular-nums">{{ Money::format((float) $r['govt_fees_collected'] - (float) $r['govt_fees_transferred']) }}</td>
                <td class="text-right num tabular-nums">{{ Money::format(-(float) $r['ota_charges']) }}</td>
                <td class="text-right num tabular-nums">{{ Money::format(-((float) $r['management_fee'] + ($vat ? 0 : (float) $r['management_fee_vat']))) }}</td>
                @if ($vat)<td class="text-right num tabular-nums">{{ Money::format(-(float) $r['management_fee_vat']) }}</td>@endif
                <td class="text-right num tabular-nums">{{ Money::format(-(float) $r['cleaning']) }}</td>
                <td class="text-right num font-medium tabular-nums">{{ Money::format($r['owner_share']) }}</td>
            </tr>
        @endforeach
    @empty
        <tr><td colspan="{{ $cols }}" class="text-slate-500">No reservation activity this month.</td></tr>
    @endforelse
    @if ($s['properties'])
        @php $t = $s['totals']; @endphp
        <tr class="font-semibold total">
            <td colspan="2">Total</td>
            <td class="text-right num tabular-nums">{{ Money::format($t['revenue']) }}</td>
            @if ($vat)<td class="text-right num tabular-nums">{{ Money::format($t['vat_collected']) }}</td>@endif
            <td class="text-right num tabular-nums">{{ Money::format((float) $t['govt_fees_collected'] - (float) $t['govt_fees_transferred']) }}</td>
            <td class="text-right num tabular-nums">{{ Money::format(-(float) $t['ota_charges']) }}</td>
            <td class="text-right num tabular-nums">{{ Money::format(-((float) $t['management_fee'] + ($vat ? 0 : (float) $t['management_fee_vat']))) }}</td>
            @if ($vat)<td class="text-right num tabular-nums">{{ Money::format(-(float) $t['management_fee_vat']) }}</td>@endif
            <td class="text-right num tabular-nums">{{ Money::format(-(float) $t['cleaning']) }}</td>
            <td class="text-right num tabular-nums">{{ Money::format($t['owner_share']) }}</td>
        </tr>
    @endif
    </tbody>
</table>
