@php use App\Support\Money; use Illuminate\Support\Str; @endphp
<x-layouts.app title="Expected payouts">
    <x-slot:subtitle>Everything the bank should show: channel payouts, payouts to landlords, Gala's fees moving to the operating account, supplier bills, Tourism Dirham and VAT.</x-slot:subtitle>
    <x-slot:actions>
        <a class="btn btn-secondary" href="{{ route('bank.reports', ['report' => 'expected-vs-received']) }}">Expected vs received</a>
        <a class="btn btn-secondary" href="{{ route('bank.missing') }}">Missing money</a>
    </x-slot:actions>

    @include('bank._tiles')

    <div class="grid gap-4 xl:grid-cols-2">
        <div class="card overflow-x-auto">
            <div class="card-header"><h2 class="card-title">Cash forecast</h2><span class="text-xs text-slate-500">From what is still expected</span></div>
            <table class="table">
                <thead><tr><th>Week</th><th class="text-right">In</th><th class="text-right">Out</th><th class="text-right">Net</th></tr></thead>
                <tbody>
                @foreach ($forecast as $row)
                    <tr><td>{{ $row['label'] }}</td><td class="text-right tabular-nums text-emerald-700">{{ Money::format($row['in']) }}</td><td class="text-right tabular-nums text-red-700">{{ Money::format($row['out']) }}</td>
                        <td class="text-right font-medium tabular-nums">{{ Money::format($row['net']) }}</td></tr>
                @endforeach
                </tbody>
            </table>
        </div>
        <div class="space-y-4">
            <div class="card overflow-x-auto">
                <div class="card-header"><h2 class="card-title">How long channels take to pay</h2><span class="text-xs text-slate-500">Receipts of the last 90 days</span></div>
                <table class="table">
                    <thead><tr><th>Channel</th><th class="text-right">Receipts</th><th class="text-right">Days from check-in</th><th class="text-right">Days against expected</th></tr></thead>
                    <tbody>
                    @forelse ($daysToPay as $row)
                        <tr><td>{{ $row['channel'] }}</td><td class="text-right tabular-nums">{{ $row['receipts'] }}</td><td class="text-right tabular-nums">{{ $row['days_from_check_in'] ?? '—' }}</td>
                            <td class="text-right tabular-nums {{ $row['days_against_expected'] > 0 ? 'text-red-700' : '' }}">{{ $row['days_against_expected'] > 0 ? '+' : '' }}{{ $row['days_against_expected'] }}</td></tr>
                    @empty
                        <tr><td colspan="4" class="text-slate-500">No channel receipt has been matched yet.</td></tr>
                    @endforelse
                    </tbody>
                </table>
            </div>
            <div class="card overflow-x-auto">
                <div class="card-header"><h2 class="card-title">Owed by channels, by age</h2></div>
                <table class="table">
                    <thead><tr><th>Channel</th>@foreach (\App\Services\Bank\BankReports::BUCKETS as $bucket)<th class="text-right">{{ $bucket }}</th>@endforeach<th class="text-right">Total</th></tr></thead>
                    <tbody>
                    @forelse ($ageing as $row)
                        <tr><td>{{ $row['channel'] }} <span class="text-xs text-slate-500">({{ $row['count'] }})</span></td>@foreach (\App\Services\Bank\BankReports::BUCKETS as $bucket)<td class="text-right tabular-nums">{{ Money::fils($row[$bucket]) ? Money::format($row[$bucket]) : '' }}</td>@endforeach
                            <td class="text-right font-medium tabular-nums">{{ Money::format($row['total']) }}</td></tr>
                    @empty
                        <tr><td colspan="8" class="text-slate-500">Nothing is owed by a channel.</td></tr>
                    @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <div class="card overflow-x-auto">
        <div class="card-header">
            <h2 class="card-title">Register</h2>
            <form method="GET" class="flex items-center gap-2">
                <select class="input w-40" name="status" onchange="this.form.submit()" aria-label="Status">@foreach (['open' => 'Open', 'matched' => 'Matched', 'written_off' => 'Written off', 'all' => 'All'] as $key => $label)<option value="{{ $key }}" @selected($status === $key)>{{ $label }}</option>@endforeach</select>
                <select class="input w-56" name="source" onchange="this.form.submit()" aria-label="Kind"><option value="">All kinds</option>@foreach (\App\Models\ExpectedMovement::SOURCES as $key => $label)<option value="{{ $key }}" @selected($source === $key)>{{ $label }}</option>@endforeach</select>
                <select class="input w-44" name="channel" onchange="this.form.submit()" aria-label="Channel"><option value="">All channels</option>@foreach ($channels as $id => $name)<option value="{{ $id }}" @selected((string) request('channel') === (string) $id)>{{ $name }}</option>@endforeach</select>
            </form>
        </div>
        <table class="table">
            <thead><tr><th>Expected</th><th>Kind</th><th>Description</th><th>Account</th><th class="text-right">Gross</th><th class="text-right">Deductions</th><th class="text-right">Net expected</th><th class="text-right">Matched</th><th>Status</th></tr></thead>
            <tbody>
            @forelse ($movements as $m)
                <tr>
                    <td class="whitespace-nowrap">{{ $m->expected_date->format('d M Y') }}<div class="text-xs text-slate-500">±{{ $m->tolerance_days }} days</div></td>
                    <td>{{ $m->sourceLabel() }}<div class="text-xs text-slate-500">{{ $m->direction === 'in' ? 'Money in' : 'Money out' }}</div></td>
                    <td>@if ($m->reservation_id)<a class="font-medium text-brand-600 hover:underline" href="{{ route('reservations.show', $m->reservation_id) }}">{{ $m->description }}</a>@else<span class="font-medium text-slate-900">{{ $m->description }}</span>@endif
                        <div class="text-xs text-slate-500">{{ $m->channel?->name }} {{ $m->landlord?->code }} @if ($m->reference) · {{ $m->reference }}@endif @if ($m->batch_reference) · batch {{ $m->batch_reference }}@endif
                            @if ($m->estimate) · <span class="text-amber-700">estimate</span>@endif @if ($m->reported_net !== null) · payout report {{ Money::format($m->reported_net) }}@endif</div></td>
                    <td>{{ ['client_money' => 'Client money', 'operating' => 'Operating', 'any' => 'Either'][$m->account_type] ?? $m->account_type }}</td>
                    <td class="text-right tabular-nums">{{ Money::format($m->gross) }}</td>
                    <td class="text-right tabular-nums">{{ Money::fils($m->deductions) ? Money::format($m->deductions) : '' }}</td>
                    <td class="text-right font-medium tabular-nums">{{ Money::format($m->expected_net) }}</td>
                    <td class="text-right tabular-nums">{{ Money::fils($m->matched_amount) ? Money::format($m->matched_amount) : '' }}</td>
                    <td>@include('bank._status', ['status' => $m->status, 'label' => $m->statusLabel()])</td>
                </tr>
            @empty
                <tr><td colspan="9" class="text-slate-500">Nothing here.</td></tr>
            @endforelse
            </tbody>
        </table>
        <div class="px-5 py-3">{{ $movements->links() }}</div>
    </div>

    @can('manage-bank')
        <form method="POST" action="{{ route('bank.expected.store') }}" class="card space-y-4 p-5">@csrf
            <h2 class="card-title">Add an expected movement by hand</h2>
            <p class="text-sm text-slate-600">For something the system cannot know about, such as a deposit refund or a one-off receipt. It posts to the ledger account you choose when a bank line is matched to it.</p>
            <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                <x-select name="direction" label="Direction" :options="['in' => 'Money in', 'out' => 'Money out']" />
                <x-select name="account_type" label="Bank account" :options="['operating' => 'Operating (Gala\'s own money)', 'client_money' => 'Client money (landlords\' money)']" />
                <x-field name="amount" label="Amount (AED)" required />
                <x-field name="expected_date" label="Expected date" type="date" required />
                <div class="sm:col-span-2"><x-field name="description" label="Description" required /></div>
                <x-field name="reference" label="Reference the bank will show" />
                <x-select name="category" label="Kind" :options="collect(\App\Models\BankLineMatch::EXPLANATIONS)->except(['transfer', 'suspense'])->all()" value="other" />
                <x-select name="gl_account" label="Ledger account" :options="$glAccounts" placeholder="Choose (for Other)" />
                <x-select name="landlord_id" label="Landlord" :options="$landlords" placeholder="None" />
                <x-select name="channel_id" label="Channel" :options="$channels" placeholder="None" />
            </div>
            <button class="btn btn-primary">Add</button>
        </form>
    @endcan
</x-layouts.app>
