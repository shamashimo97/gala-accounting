@php
    use App\Support\Money;
    $f = fn (int $fils) => Money::format(Money::decimal($fils));
    $tones = ['green' => 'bg-emerald-100 text-emerald-800', 'amber' => 'bg-amber-100 text-amber-800', 'red' => 'bg-red-100 text-red-800', 'slate' => 'bg-slate-100 text-slate-700'];
@endphp
<x-layouts.app title="Expense register">
    <x-slot:subtitle>Every posted company expense under its permanent register number, in the order it was recorded, with the VAT return its input VAT is claimed in.</x-slot:subtitle>
    <x-slot:actions>
        <a class="btn btn-secondary" href="{{ route('expenses.register', $filters + ['format' => 'csv']) }}">Download CSV</a>
        <a class="btn btn-secondary" href="{{ route('expenses.index') }}">Company expenses</a>
    </x-slot:actions>

    <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-5">
        <a class="kpi tone-amber" href="{{ route('expenses.register', ['claim_status' => 'scheduled']) }}"><div class="kpi-label">Input VAT to claim (open returns)</div><div class="kpi-value kpi-value-sm">{{ $f($summary['scheduled']) }}</div></a>
        <a class="kpi tone-green" href="{{ route('expenses.register', ['claim_status' => 'filed']) }}"><div class="kpi-label">Claimed in filed returns</div><div class="kpi-value kpi-value-sm">{{ $f($summary['filed']) }}</div></a>
        <a class="kpi {{ $summary['disclosure'] ? 'tone-red' : 'tone-green' }}" href="{{ route('expenses.register', ['claim_status' => 'disclosure']) }}"><div class="kpi-label">Needs a voluntary disclosure</div><div class="kpi-value kpi-value-sm">{{ $f($summary['disclosure']) }}</div></a>
        <a class="kpi" href="{{ route('expenses.register', ['claim_status' => 'claimed_outside']) }}"><div class="kpi-label">Claimed outside this system</div><div class="kpi-value kpi-value-sm">{{ $f($summary['claimed_outside']) }}</div></a>
        <div class="kpi {{ $summary['unpaid_too_long'] ? 'tone-red' : 'tone-green' }}"><div class="kpi-label">Claimed, supplier unpaid 6+ months</div><div class="kpi-value kpi-value-sm">{{ $f($summary['unpaid_too_long']) }}</div><div class="kpi-hint">FTA: repay this input VAT unless paid</div></div>
    </div>

    <div class="card p-4 text-sm {{ $problems ? 'border-red-300 bg-red-50' : '' }}">
        @if ($problems)
            <p class="font-semibold text-red-800">Numbering check failed</p>
            <ul class="mt-1 list-disc pl-5 text-red-800">@foreach ($problems as $p)<li>{{ $p }}</li>@endforeach</ul>
        @else
            <p class="text-emerald-800"><span class="font-semibold">Numbering check passed.</span> Register numbers run from PUR-000001 with no gap or duplicate, each issued in the order it was recorded. Reversed expenses keep their number.</p>
        @endif
    </div>

    <form method="GET" class="flex flex-wrap items-end gap-3">
        <div class="w-40">
            <label class="label" for="claim_period">VAT claim period</label>
            <select class="input" id="claim_period" name="claim_period">
                <option value="">All</option>
                @foreach ($periods as $p)<option value="{{ $p }}" @selected(($filters['claim_period'] ?? '') === $p)>{{ $p }}</option>@endforeach
            </select>
        </div>
        <div class="w-56">
            <label class="label" for="claim_status">Claim status</label>
            <select class="input" id="claim_status" name="claim_status">
                <option value="">All</option>
                @foreach (['scheduled' => 'To claim (open return)', 'filed' => 'Filed', 'disclosure' => 'Needs voluntary disclosure', 'claimed_outside' => 'Claimed outside this system', 'no_vat' => 'No VAT to claim', 'reversed' => 'Reversed'] as $k => $l)<option value="{{ $k }}" @selected(($filters['claim_status'] ?? '') === $k)>{{ $l }}</option>@endforeach
            </select>
        </div>
        <div><label class="label" for="from">Invoice from</label><input class="input" type="date" id="from" name="from" value="{{ $filters['from'] ?? '' }}"></div>
        <div><label class="label" for="to">Invoice to</label><input class="input" type="date" id="to" name="to" value="{{ $filters['to'] ?? '' }}"></div>
        <div class="w-28"><label class="label" for="year">CT year</label><input class="input" id="year" name="year" inputmode="numeric" value="{{ $filters['year'] ?? '' }}"></div>
        <button class="btn btn-secondary">Filter</button>
        @if (array_filter($filters))<a class="btn btn-secondary" href="{{ route('expenses.register') }}">Clear</a>@endif
    </form>

    <div class="card overflow-x-auto">
        <table class="table">
            <thead><tr><th>Register no</th><th>Supplier · invoice</th><th>Invoice date</th><th>Received</th><th class="text-right">Total</th><th class="text-right">Recoverable VAT</th><th>VAT claim</th><th>Corporate tax</th><th>Bill</th></tr></thead>
            <tbody>
            @forelse ($rows as $r)
                <tr @class(['text-slate-400' => $r['reversed']])>
                    <td class="whitespace-nowrap"><a class="font-mono text-xs font-medium text-brand-600 hover:underline" href="{{ route('expenses.show', $r['expense']) }}">{{ $r['register_no'] }}</a><div class="text-xs text-slate-500">{{ $r['registered_at']?->timezone(config('gala.timezone'))->format('d M Y H:i') }}</div></td>
                    <td>{{ $r['supplier'] }}<div class="text-xs text-slate-500">{{ $r['invoice_no'] }}@if ($r['trn']) · TRN {{ $r['trn'] }}@endif</div></td>
                    <td class="whitespace-nowrap">{{ $r['invoice_date'] ? \Carbon\Carbon::parse($r['invoice_date'])->format('d M Y') : '—' }}</td>
                    <td class="whitespace-nowrap">{{ $r['received_on'] ? \Carbon\Carbon::parse($r['received_on'])->format('d M Y') : '—' }}</td>
                    <td class="text-right tabular-nums">{{ $f($r['gross']) }}</td>
                    <td class="text-right tabular-nums">{{ $r['recoverable'] ? $f($r['recoverable']) : '—' }}</td>
                    <td class="whitespace-nowrap"><span class="badge {{ $tones[$r['status']['tone']] }}">{{ $r['status']['label'] }}</span>
                        @if ($r['unpaid_too_long'])<div class="text-xs text-red-700">Supplier unpaid 6+ months</div>@endif</td>
                    <td class="whitespace-nowrap text-xs">{{ $r['ct_year'] }} · {{ $ctTreatments[$r['ct_treatment']] ?? $r['ct_treatment'] }}<div class="text-slate-500">Deductible {{ $f($r['ct_deductible']) }}</div></td>
                    <td class="whitespace-nowrap text-xs">
                        @if ($r['has_invoice'])<span class="text-emerald-700">Attached</span>@else<span class="text-amber-800">Missing</span>@endif
                        @if ($r['source_url'])· <a class="text-brand-600 hover:underline" href="{{ $r['source_url'] }}" target="_blank" rel="noopener">Drive</a>@endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="9" class="text-slate-500">No posted expenses match.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
</x-layouts.app>
