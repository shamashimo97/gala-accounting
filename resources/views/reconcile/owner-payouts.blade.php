@php
    use App\Support\Money;
    $f = fn (int $fils) => Money::format(Money::decimal($fils));
    $prev = $summary['start']->subMonthNoOverflow()->format('Y-m');
    $next = $summary['start']->addMonthNoOverflow()->format('Y-m');
@endphp
<x-layouts.app title="Owner payout cycles">
    <x-slot:subtitle>Payouts run on a cycle: stays from the 15th to the 14th, paid on the 15th. For each owner, what was owed for the cycle less what was paid must come to zero. Any difference is flagged and carried into the next cycle. Statements stay per calendar month.</x-slot:subtitle>

    <form method="GET" class="flex flex-wrap items-end gap-3">
        <div class="w-48"><label class="label" for="cycle">Cycle starting</label><input class="input" type="month" id="cycle" name="cycle" value="{{ $cycle }}"></div>
        <button class="btn btn-secondary">Show</button>
        <a class="btn btn-secondary" href="{{ route('reconcile.owner-payouts', ['cycle' => $prev]) }}">Previous cycle</a>
        <a class="btn btn-secondary" href="{{ route('reconcile.owner-payouts', ['cycle' => $next]) }}">Next cycle</a>
    </form>

    <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
        <div class="card p-4"><div class="text-xs text-slate-500">Cycle</div><div class="text-lg font-semibold">{{ $summary['start']->format('d M') }} – {{ $summary['end']->format('d M Y') }}</div><div class="text-xs text-slate-500">paid on {{ $summary['pay_day']->format('d M Y') }}</div></div>
        <div class="card p-4"><div class="text-xs text-slate-500">Owed to owners</div><div class="text-lg font-semibold tabular-nums">{{ $f($summary['totals']['owed']) }}</div></div>
        <div class="card p-4"><div class="text-xs text-slate-500">Paid</div><div class="text-lg font-semibold tabular-nums">{{ $f($summary['totals']['paid']) }}</div></div>
        <div class="card p-4"><div class="text-xs text-slate-500">Net (should be zero)</div><div @class(['text-lg font-semibold tabular-nums', 'text-emerald-700' => $summary['totals']['difference'] === 0, 'text-red-700' => $summary['totals']['difference'] !== 0])>{{ $f($summary['totals']['difference']) }}</div><div class="text-xs text-slate-500">{{ $summary['totals']['flagged'] }} owner(s) flagged</div></div>
    </div>

    <div class="card overflow-x-auto">
        <table class="table">
            <thead><tr><th>Owner</th><th class="text-right">Carried in</th><th class="text-right">Earned in cycle</th><th class="text-right">Owed</th><th class="text-right">Paid</th><th class="text-right">Difference</th><th>Status</th><th>Payouts</th></tr></thead>
            <tbody>
            @forelse ($summary['rows'] as $row)
                @include('reconcile._cycle-row', ['row' => $row, 'f' => $f, 'owner' => $row['landlord']])
            @empty
                <tr><td colspan="8" class="text-slate-500">Nothing owed or paid in this cycle.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    <p class="text-xs text-slate-500">Earned = each stay supplied in the cycle at its full net to the owner (rent and guest VAT less OTA charges, management fee, cleaning and government fees, including deductions still to be invoiced), plus owner expenses and extras and other adjustments dated in the cycle. Paid = payouts dated from the payout day to the day before the next one.</p>
</x-layouts.app>
