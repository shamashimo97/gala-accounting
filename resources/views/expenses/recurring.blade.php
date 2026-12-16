@php
    use App\Support\Money;
    $f = fn (int $fils) => Money::format(Money::decimal($fils));
    $m = \Carbon\CarbonImmutable::parse($schedule['month'].'-01');
    $badge = ['paid' => 'bg-emerald-100 text-emerald-800', 'paid_in_bank' => 'bg-emerald-100 text-emerald-800', 'in_bank' => 'bg-amber-100 text-amber-800',
        'booked' => 'bg-slate-100 text-slate-700', 'due' => 'bg-amber-100 text-amber-800', 'overdue' => 'bg-red-100 text-red-800', 'upcoming' => 'bg-slate-100 text-slate-700'];
    $word = ['paid' => 'Paid', 'paid_in_bank' => 'Paid (booked from the bank)', 'in_bank' => 'In the bank, not booked', 'booked' => 'Booked, not paid',
        'due' => 'Due', 'overdue' => 'Overdue', 'upcoming' => 'Upcoming'];
    $vatDefault = fn (string $country) => 'out_of_scope'; // Owner, 2026-12-16: foreign SaaS charge their own VAT; UAE VAT not applicable
@endphp
<x-layouts.app title="Recurring bills">
    <x-slot:subtitle>Bills that repeat every month (Hostaway, PriceLabs, the revenue manager, the accountant, SwiftStay…). Each month shows whether it is paid. "Mark paid" books and pays it in one step; when the bank statement is uploaded, its line is matched to the bill by the bank words on the rule.</x-slot:subtitle>
    <x-slot:actions><a class="btn btn-secondary" href="{{ route('expenses.index') }}">All expenses</a></x-slot:actions>

    <form method="GET" class="flex flex-wrap items-end gap-3">
        <div class="w-44"><label class="label" for="month">Month</label><input class="input" type="month" id="month" name="month" value="{{ $schedule['month'] }}"></div>
        <button class="btn btn-secondary">Show</button>
        <a class="btn btn-secondary" href="{{ route('expenses.recurring', ['month' => $m->subMonth()->format('Y-m')]) }}">Previous month</a>
        <a class="btn btn-secondary" href="{{ route('expenses.recurring', ['month' => $m->addMonth()->format('Y-m')]) }}">Next month</a>
        @can('manage-expenses')
            @if (collect($schedule['rows'])->contains('state', 'in_bank'))
                <form method="POST" action="{{ route('expenses.recurring.from-bank-all') }}" class="ml-auto">@csrf<input type="hidden" name="from" value="{{ $schedule['month'] }}"><button class="btn btn-primary">Book everything found in the bank</button></form>
            @endif
        @endcan
    </form>

    <div class="card overflow-x-auto">
        <div class="card-header"><h2 class="card-title">{{ $schedule['label'] }}: {{ $f($schedule['totals']['paid']) }} paid of {{ $f($schedule['totals']['expected']) }}, {{ $schedule['totals']['open'] }} open</h2></div>
        <table class="table">
            <thead><tr><th>Due</th><th>Payee</th><th>Bill</th><th class="text-right">Amount</th><th>Status</th><th></th></tr></thead>
            <tbody>
            @forelse ($schedule['rows'] as $row)
                @php $rule = $row['rule']; $e = $row['expense']; $line = $row['line']; @endphp
                <tr>
                    <td class="whitespace-nowrap">{{ $row['due']->format('d M') }}</td>
                    <td>{{ $rule->supplier->name }}<div class="text-xs text-slate-500">{{ $rule->bank_pattern ? 'bank words: '.$rule->bank_pattern : 'no bank words set' }}</div></td>
                    <td>{{ $rule->description }}<div class="text-xs text-slate-500">{{ $rule->account->name }} · {{ $rule->vat_treatment->label() }}</div></td>
                    <td class="text-right tabular-nums">{{ $f($row['amount']) }}</td>
                    <td>
                        <span class="badge {{ $badge[$row['state']] }}">{{ $word[$row['state']] }}</span>
                        @if ($e)<div class="text-xs"><a class="text-brand-600 hover:underline" href="{{ route('expenses.show', $e) }}">{{ $e->ref }}</a>{{ $e->paid_on ? ' · paid '.$e->paid_on->format('d M').' · '.$e->payment_reference : '' }}</div>@endif
                        @if ($line)<div class="text-xs text-slate-500">Bank {{ $line->booked_on->format('d M') }} {{ Money::format($line->amount) }} · {{ \Illuminate\Support\Str::limit($line->narrative(), 40) }}</div>@endif
                        @if ($row['invoice_missing'])<div class="text-xs text-amber-700">Invoice missing: attach it on the expense.</div>@endif
                    </td>
                    <td class="text-right">
                        @can('manage-expenses')
                            @if ($row['state'] === 'in_bank')
                                <form method="POST" action="{{ route('expenses.recurring.from-bank', [$rule, $line]) }}">@csrf<button class="btn btn-primary">Book from bank</button></form>
                            @elseif (! in_array($row['state'], ['paid', 'paid_in_bank'], true))
                                <details class="text-left">
                                    <summary class="btn btn-primary cursor-pointer">Mark paid</summary>
                                    <form method="POST" action="{{ route('expenses.recurring.paid', $rule) }}" enctype="multipart/form-data" class="mt-2 grid w-72 gap-2">@csrf
                                        <input type="hidden" name="month" value="{{ $schedule['month'] }}">
                                        <label class="text-xs">Amount (AED)<input class="input" name="amount" inputmode="decimal" value="{{ Money::decimal($row['amount']) }}"></label>
                                        <label class="text-xs">Paid on<input class="input" type="date" name="paid_on" value="{{ min($row['due']->toDateString(), $today) }}" required></label>
                                        <label class="text-xs">Bank reference (optional)<input class="input" name="reference"></label>
                                        <label class="text-xs">Paid from<select class="input" name="bank_account_id">@foreach ($bankAccounts as $b)<option value="{{ $b->id }}" @selected($b->type === 'combined')>{{ $b->name }}</option>@endforeach</select></label>
                                        <label class="text-xs">Invoice (optional, can follow)<input class="input" type="file" name="invoice"></label>
                                        <button class="btn btn-primary">Confirm paid</button>
                                    </form>
                                </details>
                            @endif
                        @endcan
                    </td>
                </tr>
            @empty
                <tr><td colspan="6" class="text-slate-500">No recurring bills set up yet. Add them from the bank statement below.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>

    @can('manage-expenses')
        @php $new = collect($detected)->whereNull('rule'); @endphp
        @if ($new->isNotEmpty())
            <div class="card overflow-x-auto">
                <div class="card-header"><h2 class="card-title">Found on the bank statement: payments that repeat every month</h2></div>
                <table class="table">
                    <thead><tr><th>Payee</th><th>Months seen</th><th class="text-right">Usual amount</th><th>Day</th><th>Set up as a monthly bill</th></tr></thead>
                    <tbody>
                    @foreach ($new as $d)
                        <tr>
                            <td class="font-medium">{{ $d['name'] }}<div class="text-xs text-slate-500">bank words: {{ $d['pattern'] }}</div></td>
                            <td class="text-xs">{{ implode(', ', $d['months']) }}</td>
                            <td class="text-right tabular-nums">{{ $f($d['amount']) }}@if ($d['min'] !== $d['max'])<div class="text-xs text-slate-500">{{ $f($d['min']) }}–{{ $f($d['max']) }}</div>@endif</td>
                            <td>{{ $d['day'] }}</td>
                            <td>
                                <form method="POST" action="{{ route('expenses.recurring.detected') }}" class="flex flex-wrap gap-1">@csrf
                                    <input class="input w-32 py-0 text-xs" name="name" value="{{ $d['name'] }}" aria-label="Payee">
                                    <input class="input w-28 py-0 text-xs" name="pattern" value="{{ $d['pattern'] }}" aria-label="Bank words">
                                    <input class="input w-24 py-0 text-xs" name="amount" value="{{ Money::decimal($d['amount']) }}" aria-label="Amount">
                                    <input class="input w-14 py-0 text-xs" name="day" value="{{ min(28, $d['day']) }}" aria-label="Due day">
                                    <select class="input w-40 py-0 text-xs" name="account" aria-label="Category">@foreach ($accounts as $a)<option value="{{ $a->code }}" @selected($a->code === $d['account'])>{{ $a->name }}</option>@endforeach</select>
                                    <select class="input w-44 py-0 text-xs" name="vat_treatment" aria-label="VAT treatment">@foreach ($treatments as $tr)<option value="{{ $tr->value }}" @selected($tr->value === $vatDefault($d['country']))>{{ $tr->label() }}</option>@endforeach</select>
                                    <input type="hidden" name="country" value="{{ $d['country'] }}">
                                    <input type="hidden" name="first_month" value="{{ $d['months'][0] }}">
                                    <button class="btn btn-secondary py-0 text-xs">Add</button>
                                </form>
                            </td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    @endcan

    <div class="card overflow-x-auto">
        <div class="card-header"><h2 class="card-title">All recurring bills</h2></div>
        <table class="table">
            <thead><tr><th>Supplier</th><th>Description</th><th>Category</th><th>VAT treatment</th><th class="text-right">Net</th><th>Repeats</th><th>Due day and bank words</th><th></th></tr></thead>
            <tbody>
            @forelse ($rules as $rule)
                <tr @class(['text-slate-400' => ! $rule->active])>
                    <td>{{ $rule->supplier->name }}</td><td>{{ $rule->description }}</td><td>{{ $rule->account->name }}</td><td>{{ $rule->vat_treatment->label() }}</td>
                    <td class="text-right tabular-nums">{{ Money::format($rule->net) }}</td><td>{{ ucfirst($rule->frequency) }}</td>
                    <td>
                        @can('manage-expenses')
                            <form method="POST" action="{{ route('expenses.recurring.matching', $rule) }}" class="flex gap-1">@csrf
                                <input class="input w-14 py-0 text-xs" name="due_day" value="{{ $rule->due_day ?? $rule->next_due->format('j') }}" aria-label="Due day">
                                <input class="input w-32 py-0 text-xs" name="bank_pattern" value="{{ $rule->bank_pattern }}" placeholder="Bank words" aria-label="Bank words">
                                <button class="btn btn-secondary py-0 text-xs">Save</button></form>
                        @else {{ $rule->due_day }} · {{ $rule->bank_pattern }} @endcan
                    </td>
                    <td class="text-right">@can('manage-expenses')<form method="POST" action="{{ route('expenses.recurring.toggle', $rule) }}">@csrf<button class="btn btn-secondary">{{ $rule->active ? 'Switch off' : 'Switch on' }}</button></form>@endcan</td>
                </tr>
            @empty
                <tr><td colspan="8" class="text-slate-500">No recurring bills yet.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>

    @can('manage-expenses')
        <form method="POST" action="{{ route('expenses.recurring.store') }}" class="card grid gap-4 p-5 sm:grid-cols-2 lg:grid-cols-4">@csrf
            <h2 class="card-title sm:col-span-2 lg:col-span-4">Add a recurring bill by hand</h2>
            <x-select name="supplier_id" label="Supplier" :options="$suppliers->pluck('name', 'id')->all()" placeholder="Choose a supplier" required />
            <x-field name="description" label="Description" required />
            <x-select name="account" label="Category" :options="$accounts->pluck('name', 'code')->all()" placeholder="Choose a category" required />
            <x-select name="vat_treatment" label="VAT treatment" :options="collect($treatments)->mapWithKeys(fn ($t) => [$t->value => $t->label()])->all()" />
            <x-field name="net" label="Net amount (AED)" inputmode="decimal" required />
            <x-select name="frequency" label="Repeats" :options="['monthly' => 'Monthly', 'quarterly' => 'Quarterly', 'yearly' => 'Yearly']" />
            <x-field name="next_due" label="First due date" type="date" :value="$today" required />
            <x-select name="cost_centre" label="Cost centre (optional)" :options="array_combine($costCentres, $costCentres)" placeholder="None" />
            <x-field name="due_day" label="Due day of the month (optional)" inputmode="numeric" />
            <x-field name="bank_pattern" label="Words on the bank statement (optional)" />
            <div class="sm:col-span-2 lg:col-span-4"><button class="btn btn-primary">Add recurring bill</button></div>
        </form>
    @endcan
</x-layouts.app>
