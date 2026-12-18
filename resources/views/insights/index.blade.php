@php
    use App\Support\Money;
    $f = fn ($fils) => $fils === null ? '–' : ($fils < 0 ? '('.Money::format(Money::decimal(-$fils)).')' : Money::format(Money::decimal($fils)));
    $k = $i['kpis']; $pos = $i['position'];
    $delta = function (array $pair) {
        if ($pair[1] === null || $pair[1] === 0) return null;
        return round(($pair[0] - $pair[1]) / abs($pair[1]) * 100, 1);
    };
    $max = max(1, collect($i['trend'])->max(fn ($m) => max($m['revenue'], $m['expenses'])));
@endphp
<x-layouts.app title="Company insights">
    <x-slot:subtitle>Gala Guests' own performance, {{ $i['period']['label'] }}{{ $i['period']['compare'] ? ', against '.$i['period']['compare']['label'] : '' }}. Visible to the super admin only.</x-slot:subtitle>
    <x-slot:actions>
        <a class="btn btn-secondary" href="{{ route('financials.index', array_filter(['preset' => $filters['preset'] ?? null, 'from' => $filters['from'] ?? null, 'to' => $filters['to'] ?? null])) }}">Financial statements</a>
    </x-slot:actions>

    <form method="GET" class="flex flex-wrap items-end gap-3">
        <div class="w-44">
            <label class="label" for="preset">Period</label>
            <select class="input" id="preset" name="preset">
                @foreach (['ytd' => 'Year to date', 'this_month' => 'This month', 'last_month' => 'Last month', 'this_quarter' => 'This quarter', 'last_quarter' => 'Last quarter', 'last_year' => 'Last financial year'] as $value => $label)
                    <option value="{{ $value }}" @selected(($filters['preset'] ?? 'ytd') === $value)>{{ $label }}</option>
                @endforeach
            </select>
        </div>
        <div class="w-40"><label class="label" for="from">Or from</label><input class="input" type="date" id="from" name="from" value="{{ $filters['from'] ?? '' }}"></div>
        <div class="w-40"><label class="label" for="to">To</label><input class="input" type="date" id="to" name="to" value="{{ $filters['to'] ?? '' }}"></div>
        <div class="w-52">
            <label class="label" for="compare">Compare with</label>
            <select class="input" id="compare" name="compare">
                <option value="last_year" @selected(($filters['compare'] ?? 'last_year') === 'last_year')>Same period last year</option>
                <option value="previous" @selected(($filters['compare'] ?? '') === 'previous')>Previous period</option>
            </select>
        </div>
        <button class="btn btn-secondary">Show</button>
    </form>

    <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
        @foreach ([['Revenue', $k['revenue']], ['Management fees', $k['management_fees']], ['Expenses', $k['expenses']], ['Net profit', $k['net_profit']]] as [$label, $pair])
            @php $d = $delta($pair); @endphp
            <div class="kpi tone-{{ ['Revenue' => 'blue', 'Management fees' => 'orange', 'Expenses' => 'amber', 'Net profit' => 'green'][$label] }}">
                <div class="kpi-label">{{ $label }}</div>
                <div class="kpi-value kpi-value-sm">{{ $f($pair[0]) }}</div>
                <div class="kpi-hint">
                    @if ($d !== null)<span @class(['font-semibold', 'text-emerald-700' => ($label === 'Expenses' ? $d <= 0 : $d >= 0), 'text-red-700' => ($label === 'Expenses' ? $d > 0 : $d < 0)])>{{ $d >= 0 ? '+' : '' }}{{ $d }}%</span> vs {{ $f($pair[1]) }}@else No comparative @endif
                </div>
            </div>
        @endforeach
    </div>

    <div class="grid gap-4 lg:grid-cols-3">
        <div class="card p-4">
            <div class="text-sm font-semibold text-brand-950">Margin</div>
            <div class="mt-1 text-3xl font-semibold tabular-nums">{{ $k['margin'] === null ? '–' : $k['margin'].'%' }}</div>
            <div class="mt-2 text-xs text-slate-500">Net profit as a share of revenue. Gross profit {{ $f($k['gross_profit'][0]) }} after direct costs (cleaning, referral fees, OTA variance). Cleaning recovered {{ $f($k['cleaning_recovery'][0]) }}.</div>
        </div>
        <div class="card p-4 lg:col-span-2">
            <div class="text-sm font-semibold text-brand-950">Position at {{ \Carbon\CarbonImmutable::parse($i['period']['to'])->format('j M Y') }}</div>
            <dl class="mt-2 grid grid-cols-2 gap-x-6 gap-y-1 text-sm">
                <dt class="text-slate-500">Gala's own cash</dt><dd class="text-right tabular-nums">{{ $f($pos['own_cash']) }}</dd>
                <dt class="text-slate-500">Client money in bank</dt><dd class="text-right tabular-nums">{{ $f($pos['client_bank']) }}</dd>
                <dt class="text-slate-500">Owed to landlords</dt><dd class="text-right tabular-nums">{{ $f($pos['client_liability']) }}</dd>
                <dt class="text-slate-500">Due from OTAs</dt><dd class="text-right tabular-nums">{{ $f($pos['ota_receivable']) }}</dd>
                <dt class="text-slate-500">Owed to suppliers</dt><dd class="text-right tabular-nums">{{ $f($pos['suppliers_payable']) }}</dd>
                <dt class="text-slate-500">Govt fees to remit</dt><dd class="text-right tabular-nums">{{ $f($pos['govt_fees_payable']) }}</dd>
                <dt class="text-slate-500">VAT due to FTA (net)</dt><dd class="text-right tabular-nums">{{ $f($pos['vat_payable']) }}</dd>
                <dt class="text-slate-500">Uncategorised (suspense)</dt><dd @class(['text-right tabular-nums', 'font-semibold text-amber-700' => $pos['suspense'] !== 0])>{{ $f($pos['suspense']) }}</dd>
            </dl>
        </div>
    </div>

    <div class="card p-4">
        <div class="text-sm font-semibold text-brand-950">Last 12 months</div>
        <div class="mt-1 flex gap-4 text-xs text-slate-500"><span><span class="inline-block h-2 w-3 rounded-sm bg-brand-600"></span> Revenue</span><span><span class="inline-block h-2 w-3 rounded-sm bg-orange-500"></span> Expenses</span></div>
        <div class="mt-3 flex h-40 items-end gap-2">
            @foreach ($i['trend'] as $m)
                <div class="flex flex-1 flex-col items-center gap-1" title="{{ $m['month'] }}: revenue {{ $f($m['revenue']) }}, expenses {{ $f($m['expenses']) }}, profit {{ $f($m['profit']) }}">
                    <div class="flex h-32 w-full items-end justify-center gap-0.5">
                        <div class="w-1/2 rounded-t bg-brand-600" style="height: {{ max(0, $m['revenue']) / $max * 100 }}%"></div>
                        <div class="w-1/2 rounded-t bg-orange-500" style="height: {{ max(0, $m['expenses']) / $max * 100 }}%"></div>
                    </div>
                    <div class="text-[10px] text-slate-500">{{ substr($m['month'], 0, 3) }}</div>
                </div>
            @endforeach
        </div>
        <div class="mt-3 overflow-x-auto">
            <table class="table text-xs">
                <thead><tr><th>Month</th>@foreach ($i['trend'] as $m)<th class="text-right">{{ $m['month'] }}</th>@endforeach</tr></thead>
                <tbody>
                @foreach (['revenue' => 'Revenue', 'expenses' => 'Expenses', 'profit' => 'Profit'] as $key => $label)
                    <tr @class(['font-semibold' => $key === 'profit'])><td>{{ $label }}</td>@foreach ($i['trend'] as $m)<td class="text-right tabular-nums">{{ $f($m[$key]) }}</td>@endforeach</tr>
                @endforeach
                </tbody>
            </table>
        </div>
    </div>

    <div class="card overflow-x-auto">
        <div class="px-4 pt-4 text-sm font-semibold text-brand-950">Expenses by category</div>
        <table class="table">
            <thead><tr><th>Code</th><th>Category</th><th class="text-right">This period</th><th class="text-right">Comparative</th><th class="w-1/3">Share</th></tr></thead>
            <tbody>
            @forelse ($i['expenses'] as $e)
                <tr><td>{{ $e['code'] }}</td><td>{{ $e['name'] }}</td><td class="text-right tabular-nums">{{ $f($e['amount']) }}</td><td class="text-right tabular-nums">{{ $f($e['compare']) }}</td>
                    <td><div class="flex items-center gap-2"><div class="h-2 rounded bg-orange-500" style="width: {{ max(0, $e['share']) }}%"></div><span class="text-xs text-slate-500">{{ $e['share'] }}%</span></div></td></tr>
            @empty
                <tr><td colspan="5" class="text-slate-500">No expenses booked in this period.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>

    <div class="grid gap-4 xl:grid-cols-2">
        <div class="card overflow-x-auto">
            <div class="px-4 pt-4 text-sm font-semibold text-brand-950">Profitability by owner</div>
            <table class="table">
                <thead><tr><th>Owner</th><th class="text-right">Rental revenue</th><th class="text-right">Gala fee</th><th class="text-right">Fee %</th><th class="text-right">Net to owner</th></tr></thead>
                <tbody>
                @forelse ($i['landlords'] as $l)
                    <tr><td><a class="text-brand-600 hover:underline" href="{{ route('financials.index', ['landlord_id' => $l['id']] + array_filter(['preset' => $filters['preset'] ?? null, 'from' => $filters['from'] ?? null, 'to' => $filters['to'] ?? null])) }}">{{ $l['code'] }}</a> <span class="text-slate-500">{{ $l['name'] }}</span></td>
                        <td class="text-right tabular-nums">{{ $f($l['revenue']) }}</td><td class="text-right tabular-nums">{{ $f($l['fee']) }}</td>
                        <td class="text-right tabular-nums">{{ $l['fee_share'] === null ? '–' : $l['fee_share'].'%' }}</td><td class="text-right tabular-nums">{{ $f($l['net_to_owner']) }}</td></tr>
                @empty
                    <tr><td colspan="5" class="text-slate-500">No owner activity in this period.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
        <div class="card overflow-x-auto">
            <div class="px-4 pt-4 text-sm font-semibold text-brand-950">Profitability by unit</div>
            <table class="table">
                <thead><tr><th>Unit</th><th class="text-right">Bookings</th><th class="text-right">Rental revenue</th><th class="text-right">Mgmt fee</th><th class="text-right">Cleaning</th><th class="text-right">Gala income</th></tr></thead>
                <tbody>
                @forelse ($i['properties'] as $u)
                    <tr><td>{{ $u['name'] }}</td><td class="text-right tabular-nums">{{ $u['bookings'] }}</td><td class="text-right tabular-nums">{{ $f($u['revenue']) }}</td>
                        <td class="text-right tabular-nums">{{ $f($u['fee']) }}</td><td class="text-right tabular-nums">{{ $f($u['cleaning']) }}</td><td class="text-right font-semibold tabular-nums">{{ $f($u['gala_income']) }}</td></tr>
                @empty
                    <tr><td colspan="6" class="text-slate-500">No unit activity in this period.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
    </div>
    <p class="text-xs text-slate-500">All figures in AED, VAT excluded, from the posted journals (accrual basis). Unit figures cover bookings on mapped listings only.</p>
</x-layouts.app>
