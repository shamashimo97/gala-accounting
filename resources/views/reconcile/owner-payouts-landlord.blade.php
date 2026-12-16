@php
    use App\Support\Money;
    $f = fn (int $fils) => Money::format(Money::decimal($fils));
    $kinds = ['stay' => 'Stay', 'adjustment' => 'Adjustment', 'owner_expense' => 'Owner expense / extra'];
@endphp
<x-layouts.app :title="'Payout cycles: '.$landlord->code">
    <x-slot:subtitle>{{ $landlord->legal_name }}. Each cycle runs from the 15th to the 14th and is paid on the 15th; the difference carries into the next cycle.</x-slot:subtitle>
    <x-slot:actions><a class="btn btn-secondary" href="{{ route('reconcile.owner-payouts') }}">All owners</a><a class="btn btn-secondary" href="{{ route('ledger.landlord', $landlord) }}">Ledger</a></x-slot:actions>

    <div class="card overflow-x-auto">
        <table class="table">
            <thead><tr><th>Cycle</th><th class="text-right">Carried in</th><th class="text-right">Earned</th><th class="text-right">Owed</th><th class="text-right">Paid</th><th class="text-right">Difference</th><th>Status</th><th>Payouts</th></tr></thead>
            <tbody>
            @forelse ($cycles as $row)
                @include('reconcile._cycle-row', ['row' => $row, 'f' => $f])
            @empty
                <tr><td colspan="8" class="text-slate-500">No activity for this owner yet.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>

    @foreach ($cycles as $row)
        @continue(count($row['items']) === 0)
        <details class="card" @if ($loop->first) open @endif>
            <summary class="cursor-pointer p-4 text-sm font-semibold">What was earned {{ $row['start']->format('d M') }} – {{ $row['end']->format('d M Y') }} ({{ count($row['items']) }} item(s), {{ $f($row['earned']) }})</summary>
            <div class="overflow-x-auto">
                <table class="table">
                    <thead><tr><th>Date</th><th>Type</th><th>Item</th><th>Property</th><th class="text-right">Still to be deducted</th><th class="text-right">To the owner</th></tr></thead>
                    <tbody>
                    @foreach ($row['items'] as $item)
                        <tr>
                            <td class="whitespace-nowrap">{{ \Carbon\Carbon::parse($item['date'])->format('d M Y') }}</td>
                            <td>{{ $kinds[$item['kind']] }}</td>
                            <td>
                                @if ($item['kind'] === 'stay' && $item['reservation_id'])<a class="text-brand-600 hover:underline" href="{{ route('reservations.show', $item['reservation_id']) }}">{{ $item['label'] }}</a>
                                    <div class="text-xs text-slate-500">{{ $item['check_in'] }} → {{ $item['check_out'] }}</div>
                                @else{{ $item['label'] }} <span class="text-xs text-slate-500">{{ $item['ref'] ?? '' }}</span>@endif
                            </td>
                            <td>{{ $item['property'] ?? '' }}</td>
                            <td class="text-right tabular-nums">{{ ($item['pending_deductions'] ?? 0) ? $f($item['pending_deductions']) : '' }}</td>
                            <td class="text-right tabular-nums">{{ $f($item['amount']) }}</td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
        </details>
    @endforeach
</x-layouts.app>
