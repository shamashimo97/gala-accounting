@php
    use App\Support\Money;
    $f = fn (int $fils) => Money::format(Money::decimal($fils));
    $m = \Carbon\CarbonImmutable::parse($report['month'].'-01');
    $t = $report['totals'];
    $badge = ['matched' => 'bg-emerald-100 text-emerald-800', 'no_charge' => 'bg-slate-100 text-slate-700', 'underpaid' => 'bg-amber-100 text-amber-800',
        'overpaid' => 'bg-red-100 text-red-800', 'cancelled_charged' => 'bg-red-100 text-red-800'];
    $word = ['matched' => 'Matches', 'no_charge' => 'No charge recorded', 'underpaid' => 'Paid less than collected', 'overpaid' => 'Paid more than collected', 'cancelled_charged' => 'Cancelled stay, charged'];
    $rows = collect($report['rows'])->when($show === 'flagged', fn ($c) => $c->where('status', '!=', 'matched'));
@endphp
<x-layouts.app title="Cleaning check">
    <x-slot:subtitle>Per reservation: the cleaning fee the guest paid against what the cleaning company charged for that clean. Stays by check-out month, as on the self-billed cleaning invoice. Upload the cleaning company's job list, or add a charge on a row.</x-slot:subtitle>

    <form method="GET" class="flex flex-wrap items-end gap-3">
        <div class="w-44"><label class="label" for="month">Check-out month</label><input class="input" type="month" id="month" name="month" value="{{ $report['month'] }}"></div>
        <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="show" value="flagged" @checked($show === 'flagged')> Only differences</label>
        <button class="btn btn-secondary">Show</button>
        <a class="btn btn-secondary" href="{{ route('reconcile.cleaning', ['month' => $m->subMonth()->format('Y-m'), 'show' => $show]) }}">Previous month</a>
        <a class="btn btn-secondary" href="{{ route('reconcile.cleaning', ['month' => $m->addMonth()->format('Y-m'), 'show' => $show]) }}">Next month</a>
    </form>

    <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-5">
        <div class="card p-4"><div class="text-xs text-slate-500">Collected from guests</div><div class="text-lg font-semibold tabular-nums">{{ $f($t['collected']) }}</div></div>
        <div class="card p-4"><div class="text-xs text-slate-500">Charged by the cleaners</div><div class="text-lg font-semibold tabular-nums">{{ $f($t['charged']) }}</div>@if ($t['unmatched'])<div class="text-xs text-amber-700">+ {{ $f($t['unmatched']) }} not matched to a stay</div>@endif</div>
        <div class="card p-4"><div class="text-xs text-slate-500">Collected − charged</div><div @class(['text-lg font-semibold tabular-nums', 'text-emerald-700' => $t['difference'] === 0, 'text-red-700' => $t['difference'] < 0, 'text-amber-700' => $t['difference'] > 0])>{{ $f($t['difference']) }}</div><div class="text-xs text-slate-500">{{ $t['flagged'] }} stay(s) flagged, {{ $t['no_charge'] }} without a charge</div></div>
        <div class="card p-4 lg:col-span-2"><div class="text-xs text-slate-500">Self-billed cleaning invoice for {{ $report['label'] }}</div>
            @forelse ($report['self_billed'] as $e)
                <div class="text-sm"><a class="font-medium text-brand-600 hover:underline" href="{{ route('expenses.show', $e) }}">{{ $e->ref }}</a> {{ $e->supplier->name }} · {{ Money::format($e->gross) }} · {{ $e->status }}{{ $e->paid_on ? ', paid '.$e->paid_on->format('d M Y') : ', not paid yet' }}</div>
                @if (Money::fils($e->gross) !== $t['charged'] && $t['charged'] > 0)<div class="text-xs text-amber-700">Differs from the cleaners' charges by {{ $f(Money::fils($e->gross) - $t['charged']) }}.</div>@endif
            @empty
                <div class="text-sm text-slate-500">Not booked yet (it is worked out on the 1st of the next month).</div>
            @endforelse
        </div>
    </div>

    @php $bank = $report['bank']; @endphp
    <div class="card overflow-x-auto">
        <div class="card-header"><h2 class="card-title">Paid to the cleaning company from the bank{{ $bank['supplier'] ? ' ('.$bank['supplier']->name.', bank words "'.$bank['pattern'].'")' : '' }}</h2></div>
        @if ($bank['supplier'])
            <div class="grid gap-4 p-4 sm:grid-cols-4">
                <div><div class="text-xs text-slate-500">Paid in {{ $report['label'] }}</div><div class="font-semibold tabular-nums">{{ $f($bank['paid_in_month']) }}</div></div>
                <div><div class="text-xs text-slate-500">Cleaning collected, all stays to month end</div><div class="font-semibold tabular-nums">{{ $f($bank['collected_to_date']) }}</div></div>
                <div><div class="text-xs text-slate-500">Paid to the cleaners, to date</div><div class="font-semibold tabular-nums">{{ $f($bank['paid_to_date']) }}</div></div>
                <div><div class="text-xs text-slate-500">Position</div><div @class(['font-semibold tabular-nums', 'text-amber-700' => $bank['position'] > 0, 'text-red-700' => $bank['position'] < 0, 'text-emerald-700' => $bank['position'] === 0])>{{ $f($bank['position']) }}</div>
                    <div class="text-xs text-slate-500">{{ $bank['position'] > 0 ? 'still owed to the cleaners' : ($bank['position'] < 0 ? 'paid more than collected' : 'even') }}</div></div>
            </div>
            @if ($bank['lines']->isNotEmpty())
                <table class="table"><tbody>
                @foreach ($bank['lines'] as $l)<tr><td class="whitespace-nowrap">{{ $l->booked_on->format('d M Y') }}</td><td class="text-right tabular-nums">{{ Money::format($l->amount) }}</td><td class="text-xs">{{ \Illuminate\Support\Str::limit($l->narrative(), 80) }}</td><td>{{ $l->status }}</td></tr>@endforeach
                </tbody></table>
            @endif
        @else
            <p class="p-4 text-sm text-slate-500">Set the words that identify payments to the cleaning company on the bank statement.</p>
        @endif
        @can('record-payouts')
            <form method="POST" action="{{ route('reconcile.cleaning.bank-words') }}" class="flex gap-2 border-t border-slate-100 p-4">@csrf
                <input class="input w-48" name="bank_pattern" value="{{ $bank['pattern'] }}" placeholder="e.g. KALYANI" aria-label="Bank words"><button class="btn btn-secondary">Save bank words</button>
            </form>
        @endcan
    </div>

    <div class="card overflow-x-auto">
        <table class="table">
            <thead><tr><th>Check-out</th><th>Reservation</th><th>Property</th><th class="text-right">Collected</th><th class="text-right">Charged</th><th class="text-right">Difference</th><th>Status</th>@can('record-payouts')<th>Add a charge</th>@endcan</tr></thead>
            <tbody>
            @forelse ($rows as $row)
                @php $r = $row['reservation']; @endphp
                <tr>
                    <td class="whitespace-nowrap">{{ $r->check_out->format('d M Y') }}</td>
                    <td><a class="text-brand-600 hover:underline" href="{{ route('reservations.show', $r) }}">{{ $r->hostaway_reservation_id }}</a>@if ($r->status->value !== 'confirmed')<div class="text-xs text-red-700">{{ $r->status->value }}</div>@endif</td>
                    <td>{{ $row['property'] }}</td>
                    <td class="text-right tabular-nums">{{ $f($row['collected']) }}</td>
                    <td class="text-right tabular-nums">{{ $f($row['charged']) }}
                        @foreach ($row['charges'] as $c)
                            <div class="flex items-center justify-end gap-1 text-xs text-slate-500">{{ $c->service_date->format('d M') }} {{ Money::format($c->amount) }} {{ $c->reference }}
                                @can('record-payouts')<form method="POST" action="{{ route('reconcile.cleaning.void', $c) }}">@csrf<button class="text-red-600 hover:underline" title="Remove">×</button></form>@endcan
                            </div>
                        @endforeach
                    </td>
                    <td class="text-right font-medium tabular-nums">{{ $f($row['difference']) }}</td>
                    <td><span class="badge {{ $badge[$row['status']] }}">{{ $word[$row['status']] }}</span></td>
                    @can('record-payouts')
                        <td><form method="POST" action="{{ route('reconcile.cleaning.store', $r) }}" class="flex gap-1">@csrf
                            <input class="input w-24 py-0 text-xs" name="amount" inputmode="decimal" placeholder="AED" aria-label="Amount" required>
                            <input class="input w-24 py-0 text-xs" name="reference" placeholder="Ref" aria-label="Reference">
                            <button class="btn btn-secondary py-0 text-xs">Add</button></form></td>
                    @endcan
                </tr>
            @empty
                <tr><td colspan="8" class="text-slate-500">No stays with cleaning checked out in {{ $report['label'] }}.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>

    @if ($report['unmatched']->isNotEmpty())
        <div class="card overflow-x-auto">
            <div class="card-header"><h2 class="card-title">Charges not matched to a stay</h2></div>
            <table class="table">
                <thead><tr><th>Date</th><th class="text-right">Amount</th><th>Reference</th><th>From</th><th>Note</th>@can('record-payouts')<th>Match to reservation</th>@endcan</tr></thead>
                <tbody>
                @foreach ($report['unmatched'] as $c)
                    <tr>
                        <td class="whitespace-nowrap">{{ $c->service_date->format('d M Y') }}</td>
                        <td class="text-right tabular-nums">{{ Money::format($c->amount) }}</td>
                        <td>{{ $c->reference }}</td><td>{{ $c->upload_name ?? 'Entered' }}</td><td class="text-xs">{{ $c->notes }}</td>
                        @can('record-payouts')
                            <td><form method="POST" action="{{ route('reconcile.cleaning.assign', $c) }}" class="flex gap-1">@csrf
                                <input class="input w-36 py-0 text-xs" name="reservation" placeholder="Hostaway id or code" aria-label="Reservation" required><button class="btn btn-secondary py-0 text-xs">Match</button></form></td>
                        @endcan
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
    @endif

    @can('record-payouts')
        <div class="card p-5">
            <h2 class="card-title mb-1">Upload the cleaning company's job list</h2>
            <p class="mb-3 text-xs text-slate-500">CSV or Excel with a heading row: Reservation (Hostaway id or confirmation code), Date, Amount, and optionally Reference and Property. A row with no reservation is matched on property and check-out date. Uploading the same job twice adds it once.</p>
            <form method="POST" action="{{ route('reconcile.cleaning.import') }}" enctype="multipart/form-data" class="flex flex-wrap items-end gap-3">@csrf
                <input class="input w-80" type="file" name="file" accept=".csv,.txt,.xlsx" required aria-label="Job list">
                <button class="btn btn-primary">Upload</button>
            </form>
        </div>
    @endcan
</x-layouts.app>
