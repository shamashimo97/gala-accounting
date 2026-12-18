@php
    use App\Support\Money;
    $m = \Carbon\CarbonImmutable::parse($month.'-01');
@endphp
<x-layouts.app title="Owner expenses">
    <x-slot:subtitle>Expenses and extras charged to owners, from Hostaway "Expenses &amp; Extras" or entered here. They go on the monthly property statement only: never into the ledger, VAT or invoices.</x-slot:subtitle>
    <x-slot:actions>
        @can('manage-statements')
            @if ($configured)<form method="POST" action="{{ route('owner-expenses.pull') }}">@csrf<button class="btn btn-primary">Pull from Hostaway</button></form>@endif
        @endcan
    </x-slot:actions>

    @can('manage-statements')
        <form method="POST" action="{{ route('expense-sheets.upload') }}" enctype="multipart/form-data" class="card flex flex-wrap items-end gap-3 p-4">
            @csrf
            <div><label class="label" for="sheet-file">Upload expense sheet or SOA (CSV / Excel)</label><input class="input" type="file" id="sheet-file" name="file" accept=".csv,.xlsx,.txt" required></div>
            <div class="w-72"><label class="label" for="sheet-property">Whole sheet is for (optional)</label>
                <select class="input" id="sheet-property" name="property_id"><option value="">Detect per line</option>
                    @foreach ($properties as $p)<option value="{{ $p->id }}">{{ $p->code }} · {{ $p->official_name }}</option>@endforeach
                </select></div>
            <button class="btn btn-primary">Read sheet</button>
            <p class="w-full text-xs text-slate-500">Each line is matched by property ID, building + unit, or full name. A unit number alone (e.g. 504 in two buildings) is never applied: you confirm it on the next screen.</p>
            @error('file')<p class="w-full text-sm text-red-700">{{ $message }}</p>@enderror
        </form>
    @endcan

    <form method="GET" class="flex flex-wrap items-end gap-3">
        <div class="w-44"><label class="label" for="month">Month</label><input class="input" type="month" id="month" name="month" value="{{ $month }}"></div>
        <div class="w-72"><label class="label" for="property_id">Property</label>
            <select class="input" id="property_id" name="property_id"><option value="">All properties</option>
                @foreach ($properties as $p)<option value="{{ $p->id }}" @selected($property?->id === $p->id)>{{ $p->code }} · {{ $p->official_name }}</option>@endforeach
            </select></div>
        <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="show" value="unassigned" @checked(request('show') === 'unassigned')> No property yet</label>
        <button class="btn btn-secondary">Show</button>
        <a class="btn btn-secondary" href="{{ route('owner-expenses.index', ['month' => $m->subMonth()->format('Y-m'), 'property_id' => $property?->id]) }}">Previous month</a>
        <a class="btn btn-secondary" href="{{ route('owner-expenses.index', ['month' => $m->addMonth()->format('Y-m'), 'property_id' => $property?->id]) }}">Next month</a>
    </form>

    <div class="card overflow-x-auto">
        <table class="table">
            <thead><tr><th>Date</th><th>Property</th><th>Expense or extra</th><th>Category</th><th class="text-right">Amount</th><th>Source</th><th>On statement</th>@can('manage-statements')<th></th>@endcan</tr></thead>
            <tbody>
            @forelse ($rows as $e)
                @php $prop = $e->resolvedProperty(); @endphp
                <tr @class(['text-slate-400' => $e->excluded || $e->hidden_in_hostaway])>
                    <td class="whitespace-nowrap">{{ $e->expense_date->format('d M Y') }}</td>
                    <td>
                        @if ($prop)<a class="text-brand-600 hover:underline" href="{{ route('property-statements.show', [$prop, $e->expense_date->format('Y-m')]) }}">{{ $prop->official_name }}</a>
                        @else<span class="badge bg-amber-100 text-amber-800">No property</span> <span class="text-xs text-slate-500">listing {{ $e->hostaway_listing_id ?? '—' }}</span>@endif
                        @can('manage-statements')
                            <form method="POST" action="{{ route('owner-expenses.assign', $e) }}" class="mt-1 flex gap-1">@csrf
                                <select class="input py-0 text-xs" name="property_id" aria-label="Property"><option value="">{{ $e->property_id ? 'Use the listing' : 'Choose property' }}</option>
                                    @foreach ($properties as $p)<option value="{{ $p->id }}" @selected($e->property_id === $p->id)>{{ $p->official_name }}</option>@endforeach
                                </select><button class="btn btn-secondary py-0 text-xs">Set</button>
                            </form>
                        @endcan
                    </td>
                    <td>{{ $e->concept }}@if ($e->hostaway_reservation_id)<div class="text-xs text-slate-500">reservation {{ $e->hostaway_reservation_id }}</div>@endif</td>
                    <td>{{ $e->category }}</td>
                    <td class="text-right tabular-nums">{{ Money::format($e->amount) }}</td>
                    <td class="text-sm">{{ $e->source === 'hostaway' ? 'Hostaway #'.$e->hostaway_expense_id : 'Entered by '.($e->createdBy?->name ?? '—') }}</td>
                    <td class="text-sm">
                        @if ($e->hidden_in_hostaway) Hidden in Hostaway
                        @elseif ($e->excluded) Excluded: {{ $e->excluded_reason }}
                        @else Yes @endif
                    </td>
                    @can('manage-statements')
                        <td>
                            <form method="POST" action="{{ route('owner-expenses.exclude', $e) }}" class="flex gap-1">@csrf
                                @if ($e->excluded)<input type="hidden" name="exclude" value="0"><button class="btn btn-secondary text-xs">Put back</button>
                                @else<input type="hidden" name="exclude" value="1"><input class="input py-0 text-xs" name="reason" placeholder="Reason" aria-label="Reason" required><button class="btn btn-secondary text-xs">Exclude</button>@endif
                            </form>
                        </td>
                    @endcan
                </tr>
            @empty
                <tr><td colspan="8" class="text-slate-500">No owner expenses or extras in {{ $m->format('F Y') }}.</td></tr>
            @endforelse
            </tbody>
            @if ($rows->isNotEmpty())
                <tfoot><tr class="font-semibold"><td colspan="4">Total on statements</td><td class="text-right tabular-nums">{{ Money::format($rows->where('excluded', false)->where('hidden_in_hostaway', false)->sum(fn ($e) => (float) $e->amount)) }}</td><td colspan="3"></td></tr></tfoot>
            @endif
        </table>
    </div>

    @can('manage-statements')
        <div class="card p-5">
            <h2 class="card-title mb-3">Add an expense or extra not in Hostaway</h2>
            <form method="POST" action="{{ route('owner-expenses.store') }}" class="grid gap-3 sm:grid-cols-6">@csrf
                <div class="sm:col-span-2"><label class="label" for="new_property">Property</label>
                    <select class="input" id="new_property" name="property_id" required><option value="">Choose</option>
                        @foreach ($properties as $p)<option value="{{ $p->id }}" @selected(old('property_id', $property?->id) == $p->id)>{{ $p->official_name }}</option>@endforeach
                    </select></div>
                <x-field name="expense_date" label="Date" type="date" required />
                <div><label class="label" for="kind">Type</label><select class="input" id="kind" name="kind"><option value="expense">Expense (deducted)</option><option value="extra">Extra (added)</option></select></div>
                <x-field name="amount" label="Amount (AED)" required />
                <x-field name="category" label="Category" />
                <div class="sm:col-span-5"><x-field name="concept" label="Description" required /></div>
                <div class="flex items-end"><button class="btn btn-primary">Add</button></div>
            </form>
        </div>
    @endcan
</x-layouts.app>
