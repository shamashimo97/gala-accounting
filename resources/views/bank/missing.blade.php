@php use App\Support\Money; use Illuminate\Support\Str; @endphp
<x-layouts.app title="Missing money">
    <x-slot:subtitle>Money that should have reached the bank and has not. Expedia counts as missing 35 days after check-out, everything else 10 days after it was due (both are settings).</x-slot:subtitle>
    <x-slot:actions>
        <a class="btn btn-secondary" href="{{ route('bank.reports.export', ['report' => 'missing-money', 'to' => \App\Support\Dubai::today()->toDateString()]) }}">Export XLSX</a>
        <a class="btn btn-secondary" href="{{ route('bank.expected') }}">Expected payouts</a>
    </x-slot:actions>

    <div class="grid gap-4 sm:grid-cols-3">
        <div class="card p-5"><div class="text-xs font-medium tracking-wide text-slate-500 uppercase">Missing</div><div class="mt-2 text-2xl font-semibold tabular-nums {{ $rows->isEmpty() ? 'text-slate-900' : 'text-red-700' }}">{{ Money::format($total) }}</div><div class="mt-1 text-xs text-slate-500">{{ $rows->count() }} {{ Str::plural('receipt', $rows->count()) }}</div></div>
        <div class="card p-5"><div class="text-xs font-medium tracking-wide text-slate-500 uppercase">Oldest</div><div class="mt-2 text-2xl font-semibold tabular-nums text-slate-900">{{ $rows->max('days_late') ?? 0 }} days</div><div class="mt-1 text-xs text-slate-500">Since it was expected</div></div>
        <div class="card p-5"><div class="text-xs font-medium tracking-wide text-slate-500 uppercase">Due, not yet late</div><div class="mt-2 text-2xl font-semibold tabular-nums text-slate-900">{{ $late->count() }}</div><div class="mt-1 text-xs text-slate-500">Expected date has passed, still inside the allowance</div></div>
    </div>

    <div class="card overflow-x-auto">
        <div class="card-header"><h2 class="card-title">Missing, oldest first</h2></div>
        <table class="table">
            <thead><tr><th>Expected</th><th>Age</th><th>From</th><th>Description</th><th class="text-right">Expected</th><th class="text-right">Received</th><th class="text-right">Outstanding</th><th></th></tr></thead>
            <tbody>
            @forelse ($rows as $m)
                <tr>
                    <td class="whitespace-nowrap">{{ $m->expected_date->format('d M Y') }}</td>
                    <td class="whitespace-nowrap"><span class="badge {{ $m->days_late > 30 ? 'bg-red-100 text-red-800' : 'bg-amber-100 text-amber-800' }}">{{ $m->days_late }} days</span></td>
                    <td>{{ $m->channel?->name ?? $m->sourceLabel() }}</td>
                    <td>@if ($m->reservation_id)<a class="font-medium text-brand-600 hover:underline" href="{{ route('reservations.show', $m->reservation_id) }}">{{ $m->description }}</a>@else{{ $m->description }}@endif<div class="text-xs text-slate-500">{{ $m->reference }}</div></td>
                    <td class="text-right tabular-nums">{{ Money::format($m->bankAmount()) }}</td>
                    <td class="text-right tabular-nums">{{ Money::fils($m->matched_amount) ? Money::format($m->matched_amount) : '' }}</td>
                    <td class="text-right font-semibold tabular-nums text-red-700">{{ Money::format($m->outstanding) }}</td>
                    <td class="text-right">
                        @can('manage-bank')
                            @if ($handAccounts->isNotEmpty())
                                <details class="mb-1 text-left"><summary class="cursor-pointer text-brand-600">Paid in cash or crypto</summary>
                                    <form method="POST" action="{{ route('bank.expected.by-hand', $m) }}" enctype="multipart/form-data" class="mt-2 w-64 space-y-2">@csrf
                                        <select class="input" name="bank_account_id">@foreach ($handAccounts as $a)<option value="{{ $a->id }}">{{ $a->name }}</option>@endforeach</select>
                                        <input class="input" type="date" name="date" value="{{ \App\Support\Dubai::today()->toDateString() }}" required>
                                        <input class="input" name="amount" value="{{ Money::decimal(Money::fils($m->expected_net) - Money::fils($m->matched_amount)) }}" required>
                                        <input class="input" name="note" placeholder="Note (optional)">
                                        <input class="input" type="file" name="receipt">
                                        <p class="help">Recorded on that account and matched to this booking. It stops showing as missing.</p>
                                        <button class="btn btn-primary">Record and match</button>
                                    </form></details>
                            @endif
                            <details class="text-left"><summary class="cursor-pointer text-brand-600">Write off</summary>
                                <form method="POST" action="{{ route('bank.expected.write-off', $m) }}" class="mt-2 w-64 space-y-2">@csrf
                                    <input class="input" name="reason" placeholder="Why it will not be received" required>
                                    <p class="help">@if ($m->source === 'channel_payout')Moves the amount from OTA Receivable to OTA Variance. VAT is not changed.@else Closes the expectation. Nothing is posted.@endif</p>
                                    <button class="btn btn-danger">Write off</button>
                                </form></details>
                        @endcan
                    </td>
                </tr>
            @empty
                <tr><td colspan="8" class="text-slate-500">Nothing is missing.</td></tr>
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
</x-layouts.app>
