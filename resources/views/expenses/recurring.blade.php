@php use App\Support\Money; @endphp
<x-layouts.app title="Recurring bills">
    <x-slot:subtitle>Bills that repeat, such as rent, internet and software. Each time one falls due a draft expense is created; it still needs the actual invoice attached before it can be posted.</x-slot:subtitle>
    <x-slot:actions><a class="btn btn-secondary" href="{{ route('expenses.index') }}">All expenses</a></x-slot:actions>

    <div class="card overflow-x-auto">
        <table class="table">
            <thead><tr><th>Supplier</th><th>Description</th><th>Category</th><th>VAT treatment</th><th class="text-right">Net</th><th>Repeats</th><th>Next due</th><th></th></tr></thead>
            <tbody>
            @forelse ($rules as $rule)
                <tr @class(['text-slate-400' => ! $rule->active])>
                    <td>{{ $rule->supplier->name }}</td><td>{{ $rule->description }}</td><td>{{ $rule->account->name }}</td><td>{{ $rule->vat_treatment->label() }}</td>
                    <td class="text-right tabular-nums">{{ Money::format($rule->net) }}</td><td>{{ ucfirst($rule->frequency) }}</td><td class="whitespace-nowrap">{{ $rule->next_due->format('d M Y') }}</td>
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
            <h2 class="card-title sm:col-span-2 lg:col-span-4">Add a recurring bill</h2>
            <x-select name="supplier_id" label="Supplier" :options="$suppliers->pluck('name', 'id')->all()" placeholder="Choose a supplier" required />
            <x-field name="description" label="Description" required />
            <x-select name="account" label="Category" :options="$accounts->pluck('name', 'code')->all()" placeholder="Choose a category" required />
            <x-select name="vat_treatment" label="VAT treatment" :options="collect($treatments)->mapWithKeys(fn ($t) => [$t->value => $t->label()])->all()" />
            <x-field name="net" label="Net amount (AED)" inputmode="decimal" required />
            <x-select name="frequency" label="Repeats" :options="['monthly' => 'Monthly', 'quarterly' => 'Quarterly', 'yearly' => 'Yearly']" />
            <x-field name="next_due" label="First due date" type="date" :value="$today" required />
            <x-select name="cost_centre" label="Cost centre (optional)" :options="array_combine($costCentres, $costCentres)" placeholder="None" />
            <div class="sm:col-span-2 lg:col-span-4"><button class="btn btn-primary">Add recurring bill</button></div>
        </form>
    @endcan
</x-layouts.app>
