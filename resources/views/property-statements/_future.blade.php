@php use App\Support\Money; $links = $links ?? false; @endphp
<table class="table lines">
    <thead><tr><th>Reservation</th><th>Stay</th><th>Basis</th><th class="num text-right">Nights to come</th><th class="num text-right">Rental revenue</th><th class="num text-right">Owner share</th></tr></thead>
    <tbody>
    @forelse ($s['future'] as $f)
        <tr>
            <td>@if ($links)<a class="text-brand-600 hover:underline" href="{{ route('reservations.show', $f['reservation_id']) }}">{{ $f['hostaway_reservation_id'] }}</a>@else{{ $f['hostaway_reservation_id'] }}@endif <span class="small text-xs text-slate-500">{{ $f['channel'] }}</span></td>
            <td class="whitespace-nowrap">{{ \Carbon\CarbonImmutable::parse($f['check_in'])->format('d M') }} → {{ \Carbon\CarbonImmutable::parse($f['check_out'])->format('d M Y') }}</td>
            <td>{{ $f['basis'] }}</td>
            <td class="num text-right tabular-nums">{{ $f['nights'] }}</td>
            <td class="num text-right tabular-nums">{{ Money::format($f['revenue']) }}</td>
            <td class="num text-right tabular-nums">{{ Money::format($f['owner_share']) }}</td>
        </tr>
    @empty
        <tr><td colspan="6" class="text-slate-500">No booked nights after {{ \Carbon\CarbonImmutable::parse($s['to'])->format('d M Y') }}.</td></tr>
    @endforelse
    </tbody>
    @if ($s['future'] !== [])
        <tfoot><tr class="total font-semibold"><td colspan="3">Still to come</td><td class="num text-right tabular-nums">{{ $s['future_totals']['nights'] }}</td><td class="num text-right tabular-nums">{{ Money::format($s['future_totals']['revenue']) }}</td><td class="num text-right tabular-nums">{{ Money::format($s['future_totals']['owner_share']) }}</td></tr></tfoot>
    @endif
</table>
