@php use App\Support\Money; $links = $links ?? false; @endphp
{{-- Shared by the screen and the PDF. $s is the built (or frozen) property statement. --}}
<table class="table lines">
    <thead>
    <tr>
        <th>Reservation</th><th>Stay</th><th class="num text-right">Nights<br>in month</th>
        <th class="num text-right">Rental<br>revenue</th><th class="num text-right">Cleaning<br>(Gala)</th><th class="num text-right">Govt fees<br>(DTCM)</th>
        <th class="num text-right">Guest<br>VAT</th><th class="num text-right">OTA<br>charges</th><th class="num text-right">Management<br>fee</th><th class="num text-right">Owner<br>share</th>
    </tr>
    </thead>
    <tbody>
    @forelse ($s['reservations'] as $r)
        <tr @class(['text-slate-400' => ! $r['counts']])>
            <td>
                @if ($links)<a class="font-medium text-brand-600 hover:underline" href="{{ route('reservations.show', $r['reservation_id']) }}">{{ $r['hostaway_reservation_id'] }}</a>@else{{ $r['hostaway_reservation_id'] }}@endif
                <div class="small text-xs text-slate-500">{{ $r['channel'] }} · {{ $r['status_label'] }}@if ($r['cancelled_on']) {{ $r['cancelled_on'] }}@endif @if ($r['modifications']) · changed {{ $r['modifications'] }}×@endif</div>
                <div class="small text-xs text-slate-500">{{ $r['guest_document'] ?? '' }}{{ $r['invoiced'] ? '' : ($r['guest_document'] ? ' (pro forma)' : '') }}@if ($r['note']){{ $r['note'] }}@endif</div>
            </td>
            <td class="whitespace-nowrap">{{ \Carbon\CarbonImmutable::parse($r['check_in'])->format('d M') }} → {{ \Carbon\CarbonImmutable::parse($r['check_out'])->format('d M Y') }}
                <div class="small text-xs text-slate-500">{{ $r['nights'] }} nights @if ($r['nights_before'] || $r['nights_after'])· pro rata {{ $r['nights_in_month'] }}/{{ $r['nights'] }}@endif</div></td>
            <td class="num text-right tabular-nums">{{ $r['nights_in_month'] }}</td>
            @foreach (['revenue', 'cleaning', 'govt_fees', 'vat', 'ota_charges', 'management_fee', 'owner_share'] as $c)
                <td @class(['num text-right tabular-nums', 'font-medium' => $c === 'owner_share'])>{{ Money::format($r['month'][$c]) }}
                    @if ($r['nights_before'] || $r['nights_after'])<div class="small text-xs text-slate-400">of {{ Money::format($r['full'][$c]) }}</div>@endif</td>
            @endforeach
        </tr>
    @empty
        <tr><td colspan="10" class="text-slate-500">No reservations in this month.</td></tr>
    @endforelse
    </tbody>
    <tfoot>
    <tr class="total font-semibold">
        <td colspan="2">Total for {{ $s['period_label'] }}</td><td class="num text-right tabular-nums">{{ $s['kpis']['nights_sold'] }}</td>
        @foreach (['revenue', 'cleaning', 'govt_fees', 'vat', 'ota_charges', 'management_fee', 'owner_share'] as $c)
            <td class="num text-right tabular-nums">{{ Money::format($s['totals'][$c]) }}</td>
        @endforeach
    </tr>
    </tfoot>
</table>
