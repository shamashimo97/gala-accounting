@php use App\Support\Money; @endphp
<table class="table lines">
    <thead><tr><th>Date</th><th>Expense or extra</th><th>Category</th><th class="num text-right">Amount</th></tr></thead>
    <tbody>
    @forelse ($s['expenses'] ?? [] as $e)
        <tr>
            <td class="whitespace-nowrap">{{ \Carbon\CarbonImmutable::parse($e['date'])->format('d M Y') }}</td>
            <td>{{ $e['concept'] }}@if ($e['hostaway_reservation_id']) <span class="small text-xs text-slate-500">· reservation {{ $e['hostaway_reservation_id'] }}</span>@endif</td>
            <td>{{ $e['category'] ?? '' }}</td>
            <td class="num text-right tabular-nums">{{ Money::format($e['amount']) }}</td>
        </tr>
    @empty
        <tr><td colspan="4" class="text-slate-500">No expenses or extras this month.</td></tr>
    @endforelse
    </tbody>
    @if (($s['expenses'] ?? []) !== [])
        <tfoot><tr class="total font-semibold"><td colspan="3">Total expenses and extras</td><td class="num text-right tabular-nums">{{ Money::format($s['expenses_total']) }}</td></tr></tfoot>
    @endif
</table>
