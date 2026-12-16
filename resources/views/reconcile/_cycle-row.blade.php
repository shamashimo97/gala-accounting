@php
    $badge = ['settled' => 'bg-emerald-100 text-emerald-800', 'open' => 'bg-slate-100 text-slate-700', 'due' => 'bg-amber-100 text-amber-800',
        'part_paid' => 'bg-amber-100 text-amber-800', 'underpaid' => 'bg-red-100 text-red-800', 'overpaid' => 'bg-red-100 text-red-800'];
    $word = ['settled' => 'Settled', 'open' => 'Cycle running', 'due' => 'Due now', 'part_paid' => 'Part paid', 'underpaid' => 'Underpaid', 'overpaid' => 'Overpaid'];
@endphp
<tr>
    <td class="whitespace-nowrap">
        @isset($owner)<a class="font-medium text-brand-600 hover:underline" href="{{ route('reconcile.owner-payouts.landlord', $owner) }}">{{ $owner->code }}</a> · {{ $owner->legal_name }}
        @else<span class="font-medium">{{ $row['start']->format('d M') }} – {{ $row['end']->format('d M Y') }}</span><div class="text-xs text-slate-500">paid on {{ $row['pay_day']->format('d M Y') }}</div>@endisset
    </td>
    <td class="text-right tabular-nums">{{ $f($row['carried']) }}</td>
    <td class="text-right tabular-nums">{{ $f($row['earned']) }}</td>
    <td class="text-right font-medium tabular-nums">{{ $f($row['owed']) }}</td>
    <td class="text-right tabular-nums">{{ $f($row['paid']) }}</td>
    <td class="text-right font-medium tabular-nums">{{ $f($row['difference']) }}</td>
    <td><span class="badge {{ $badge[$row['status']] }}">{{ $word[$row['status']] }}</span></td>
    <td class="text-xs text-slate-600">@forelse ($row['payouts'] as $p){{ \Carbon\Carbon::parse($p['date'])->format('d M') }} {{ $f($p['amount']) }} ({{ $p['ref'] }})@if (! $loop->last)<br>@endif @empty — @endforelse</td>
</tr>
