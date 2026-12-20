@php
    use App\Support\Money;
    $f = fn (int $fils) => Money::format(Money::decimal($fils));
    $badge = ['surplus' => 'bg-amber-100 text-amber-800', 'deficit' => 'bg-red-100 text-red-800', 'balanced' => 'bg-emerald-100 text-emerald-800', 'waived' => 'bg-sky-100 text-sky-800'];
    $word = ['surplus' => 'Surplus: owed to DTCM', 'deficit' => 'Deficit: overpaid', 'balanced' => 'Balanced', 'waived' => 'Waived by DTCM'];
    $t = $report['totals'];
@endphp
<x-layouts.app title="Tourism Dirham reconciliation">
    <x-slot:subtitle>Tourism Dirham and municipality fees guests paid, month by month and property by property, against the payments made to DTCM with their proofs. Surplus = collected and not yet paid to DTCM; deficit = paid more than was collected.</x-slot:subtitle>

    <form method="GET" class="flex flex-wrap items-end gap-3">
        <div class="w-40"><label class="label" for="from">From</label><input class="input" type="month" id="from" name="from" value="{{ $report['from'] }}"></div>
        <div class="w-40"><label class="label" for="to">To</label><input class="input" type="month" id="to" name="to" value="{{ $report['to'] }}"></div>
        <div class="w-56"><label class="label" for="basis">Month of the stay by</label>
            <select class="input" id="basis" name="basis">
                <option value="check_in" @selected($report['basis'] === 'check_in')>Check-in date</option>
                <option value="check_out" @selected($report['basis'] === 'check_out')>Check-out date</option>
            </select></div>
        <button class="btn btn-secondary">Show</button>
    </form>

    <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-5">
        <div class="card p-4"><div class="text-xs text-slate-500">Brought forward</div><div class="text-lg font-semibold tabular-nums">{{ $f($report['opening']) }}</div></div>
        <div class="card p-4"><div class="text-xs text-slate-500">Collected from guests</div><div class="text-lg font-semibold tabular-nums">{{ $f($t['collected']) }}</div></div>
        <div class="card p-4"><div class="text-xs text-slate-500">Paid to DTCM</div><div class="text-lg font-semibold tabular-nums">{{ $f($t['remitted']) }}</div></div>
        <div class="card p-4"><div class="text-xs text-slate-500">Position now (carried)</div>
            <div @class(['text-lg font-semibold tabular-nums', 'text-amber-700' => $t['closing'] > 0, 'text-red-700' => $t['closing'] < 0, 'text-emerald-700' => $t['closing'] === 0])>{{ $f($t['closing']) }}</div>
            <div class="text-xs text-slate-500">{{ $t['closing'] > 0 ? 'surplus: still to pay DTCM' : ($t['closing'] < 0 ? 'deficit: paid more than collected' : 'nothing open') }}</div></div>
        <div class="card p-4"><div class="text-xs text-slate-500">Govt fees held in the ledger (2100)</div><div class="text-lg font-semibold tabular-nums">{{ $f($report['held_in_ledger']) }}</div><div class="text-xs text-slate-500">moves when a stay is invoiced</div></div>
    </div>

    <div class="card overflow-x-auto">
        <div class="card-header"><h2 class="card-title">Month by month</h2></div>
        <table class="table">
            <thead><tr><th>Month</th><th class="text-right">Stays</th><th class="text-right">Tourism Dirham</th><th class="text-right">Municipality</th><th class="text-right">Collected</th><th class="text-right">Paid to DTCM</th><th class="text-right">Surplus / (deficit)</th><th class="text-right">Running</th><th>Status</th><th></th></tr></thead>
            <tbody>
            @foreach ($report['periods'] as $p)
                <tr>
                    <td class="whitespace-nowrap font-medium">{{ $p['label'] }}<div class="text-xs text-slate-500">pay by {{ \Carbon\Carbon::parse($p['due_by'])->format('d M') }}</div></td>
                    <td class="text-right tabular-nums">{{ $p['reservations'] }}</td>
                    <td class="text-right tabular-nums">{{ $f($p['collected']['tourism_dirham']) }}</td>
                    <td class="text-right tabular-nums">{{ $f($p['collected']['municipality_fee']) }}</td>
                    <td class="text-right font-medium tabular-nums">{{ $f($p['collected']['total']) }}</td>
                    <td class="text-right tabular-nums">{{ $f($p['remitted']) }}</td>
                    <td class="text-right font-medium tabular-nums">{{ $f($p['position']) }}</td>
                    <td class="text-right tabular-nums">{{ $f($p['running']) }}</td>
                    <td><span class="badge {{ $badge[$p['status']] }}">{{ $word[$p['status']] }}</span>
                        @if ($p['waiver'] && $p['collected']['total'] > 0)<div class="text-xs text-amber-800">{{ $f($p['collected']['total']) }} collected from guests in a waived month</div>@endif
                        @foreach ($p['payments'] as $pay)<div class="text-xs text-slate-500">{{ $pay->ref }} · {{ $pay->kind === 'waiver' ? 'notice' : ($methods[$pay->method] ?? $pay->method) }}@foreach ($pay->attachments as $a) · <a class="text-brand-600 hover:underline" href="{{ route('attachments.download', $a) }}">proof</a>@endforeach</div>@endforeach</td>
                    <td class="text-right"><a class="text-brand-600 hover:underline" href="{{ request()->fullUrlWithQuery(['period' => $open === $p['period'] ? null : $p['period']]) }}#month">{{ $open === $p['period'] ? 'Hide' : 'Properties' }}</a></td>
                </tr>
            @endforeach
            </tbody>
            <tfoot><tr class="font-semibold"><td colspan="4">Total</td><td class="text-right tabular-nums">{{ $f($t['collected']) }}</td><td class="text-right tabular-nums">{{ $f($t['remitted']) }}</td><td class="text-right tabular-nums">{{ $f($t['position']) }}</td><td class="text-right tabular-nums">{{ $f($t['closing']) }}</td><td colspan="2"></td></tr></tfoot>
        </table>
    </div>

    @if ($open && isset($report['properties'][$open]))
        @php $month = collect($report['periods'])->firstWhere('period', $open); $group = $report['properties'][$open]; @endphp
        <div class="card overflow-x-auto" id="month">
            <div class="card-header"><h2 class="card-title">{{ $month['label'] }} by property</h2></div>
            <table class="table">
                <thead><tr><th>Property</th><th class="text-right">Stays</th><th class="text-right">Collected</th><th class="text-right">Paid for this property</th><th class="text-right">Surplus / (deficit)</th><th>Reservations</th></tr></thead>
                <tbody>
                @forelse ($group['rows'] as $row)
                    <tr>
                        <td>{{ $row['property'] }}</td>
                        <td class="text-right tabular-nums">{{ $row['reservations'] }}</td>
                        <td class="text-right tabular-nums">{{ $f($row['collected']) }}</td>
                        <td class="text-right tabular-nums">{{ $f($row['remitted']) }}</td>
                        <td class="text-right tabular-nums">{{ $f($row['position']) }}</td>
                        <td class="text-xs text-slate-600">
                            @foreach ($row['lines'] as $l)<a class="text-brand-600 hover:underline" href="{{ route('reservations.show', $l['reservation_id']) }}">{{ $l['hostaway_reservation_id'] }}</a> {{ $f($l['total']) }}@if (! $loop->last), @endif @endforeach
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="6" class="text-slate-500">No government fees collected this month.</td></tr>
                @endforelse
                </tbody>
                @if ($group['unsplit'] !== 0)
                    <tfoot><tr><td colspan="3">Paid for all properties together (not split by property)</td><td class="text-right tabular-nums">{{ $f($group['unsplit']) }}</td><td colspan="2"></td></tr></tfoot>
                @endif
            </table>
            @if ($month['payments']->isNotEmpty())
                <div class="border-t border-slate-100 p-4 text-sm">
                    <div class="mb-2 font-medium">DTCM payments for {{ $month['label'] }}</div>
                    @foreach ($month['payments'] as $pay)
                        <div class="flex flex-wrap items-center gap-2 py-1">
                            <span class="font-medium">{{ $pay->ref }}</span> {{ $pay->paid_on->format('d M Y') }} · {{ Money::format($pay->amount) }} · ref {{ $pay->reference }} · {{ $pay->property?->official_name ?? 'all properties' }}
                            @foreach ($pay->attachments as $file)<a class="text-brand-600 hover:underline" href="{{ route('attachments.download', $file) }}">proof</a>@endforeach
                            @if ($pay->journalEntry)<span class="badge bg-emerald-100 text-emerald-800">In the bank: {{ $pay->journalEntry->ref }}</span>@else<span class="badge bg-amber-100 text-amber-800">No bank payment tied yet</span>@endif
                            @can('record-payouts')
                                <form method="POST" action="{{ route('reconcile.tourism-dirham.reverse', $pay) }}" class="flex gap-1">@csrf<input class="input py-0 text-xs" name="reason" placeholder="Reason" aria-label="Reason" required><button class="btn btn-danger py-0 text-xs">Reverse</button></form>
                            @endcan
                        </div>
                    @endforeach
                </div>
            @endif
        </div>
    @endif

    @if (count($report['unproven']) || count($report['unbanked']))
        <div class="card overflow-x-auto">
            <div class="card-header"><h2 class="card-title">To tie up</h2></div>
            <table class="table">
                <thead><tr><th>What</th><th>Date</th><th class="text-right">Amount</th><th>Detail</th><th></th></tr></thead>
                <tbody>
                @foreach ($report['unproven'] as $e)
                    <tr><td><span class="badge bg-amber-100 text-amber-800">Bank payment, no proof</span></td><td class="whitespace-nowrap">{{ \Carbon\Carbon::parse($e['date'])->format('d M Y') }}</td><td class="text-right tabular-nums">{{ $f($e['amount']) }}</td>
                        <td>{{ $e['ref'] }} · {{ $e['description'] }} {{ $e['bank_reference'] ? '· '.$e['bank_reference'] : '' }}</td><td class="text-xs text-slate-500">Record the DTCM payment below with its proof: it ties up by amount and date.</td></tr>
                @endforeach
                @foreach ($report['unbanked'] as $r)
                    <tr><td><span class="badge bg-amber-100 text-amber-800">Proof, no bank payment</span></td><td class="whitespace-nowrap">{{ $r->paid_on->format('d M Y') }}</td><td class="text-right tabular-nums">{{ Money::format($r->amount) }}</td>
                        <td>{{ $r->ref }} · {{ $r->period }} · ref {{ $r->reference }}</td>
                        <td>
                            @can('record-payouts')
                                @if ($ledgerPayments->isNotEmpty())
                                    <form method="POST" action="{{ route('reconcile.tourism-dirham.link', $r) }}" class="flex gap-1">@csrf
                                        <select class="input py-0 text-xs" name="journal_entry_id" aria-label="Bank payment">
                                            @foreach ($ledgerPayments as $e)<option value="{{ $e['entry_id'] }}">{{ $e['ref'] }} {{ \Carbon\Carbon::parse($e['date'])->format('d M') }} {{ $f($e['amount']) }}</option>@endforeach
                                        </select><button class="btn btn-secondary py-0 text-xs">Tie</button></form>
                                @else<span class="text-xs text-slate-500">Ties up when the bank line is imported and matched as government fees.</span>@endif
                            @endcan
                        </td></tr>
                @endforeach
                </tbody>
            </table>
        </div>
    @endif

    @can('record-payouts')
        <div class="card p-5">
            <h2 class="card-title mb-1">Monthly DTCM upload</h2>
            <p class="mb-3 text-sm text-slate-600">Each month, upload what DTCM issued: the payment receipt, or the waiver notice for a month DTCM waived. A bank payment ties to its bank line; a card payment is posted here (no bank line will come).</p>
            <form method="POST" action="{{ route('reconcile.tourism-dirham.store') }}" enctype="multipart/form-data" class="grid gap-3 sm:grid-cols-6">@csrf
                <div><label class="label" for="kind">What</label>
                    <select class="input" id="kind" name="kind">
                        <option value="payment" @selected(old('kind') !== 'waiver')>Payment to DTCM</option>
                        <option value="waiver" @selected(old('kind') === 'waiver')>Month waived by DTCM</option>
                    </select></div>
                <div><label class="label" for="period">Month it covers</label><input class="input" type="month" id="period" name="period" value="{{ old('period', $open ?? now()->subMonth()->format('Y-m')) }}" required></div>
                <div class="sm:col-span-2"><label class="label" for="property_id">Property</label>
                    <select class="input" id="property_id" name="property_id"><option value="">All properties (one payment)</option>
                        @foreach ($properties as $p)<option value="{{ $p->id }}" @selected(old('property_id') == $p->id)>{{ $p->official_name }}</option>@endforeach
                    </select></div>
                <div class="sm:col-span-2"><label class="label" for="method">Paid by</label>
                    <select class="input" id="method" name="method">
                        @foreach ($methods as $k => $l)<option value="{{ $k }}" @selected(old('method') === $k)>{{ $l }}</option>@endforeach
                    </select></div>
                <div class="sm:col-span-2"><label class="label" for="bank_account_id">Company card (if paid by card)</label>
                    <select class="input" id="bank_account_id" name="bank_account_id"><option value="">—</option>
                        @foreach ($cards as $c)<option value="{{ $c->id }}" @selected(old('bank_account_id') == $c->id)>{{ $c->name }}</option>@endforeach
                    </select>
                    @if ($cards->isEmpty())<p class="help">No card set up yet: add one under Bank → Accounts (type Card), or choose the owner's personal card.</p>@endif
                    @error('bank_account_id')<p class="error">{{ $message }}</p>@enderror</div>
                <x-field name="amount" label="Amount (AED, blank if waived)" inputmode="decimal" />
                <x-field name="paid_on" label="Paid on / notice date" type="date" :value="$today" required />
                <x-field name="reference" label="DTCM reference" />
                <div class="sm:col-span-3"><label class="label" for="proof">Receipt or waiver notice</label><input class="input" type="file" id="proof" name="proof" required>@error('proof')<p class="error">{{ $message }}</p>@enderror</div>
                <div class="sm:col-span-2"><x-field name="notes" label="Notes (optional)" /></div>
                <div class="flex items-end"><button class="btn btn-primary">Record</button></div>
            </form>
        </div>
    @endcan
</x-layouts.app>
