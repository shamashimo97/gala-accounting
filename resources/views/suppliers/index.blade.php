<x-layouts.app title="Suppliers">
    <x-slot:subtitle>Who Gala Guests buys from. A supplier's TRN is needed to recover input VAT on their invoices.</x-slot:subtitle>
    <x-slot:actions>
        @can('manage-expenses')<a class="btn btn-primary" href="{{ route('suppliers.create') }}">Add supplier</a>@endcan
    </x-slot:actions>

    <div class="card overflow-x-auto">
        <table class="table">
            <thead><tr><th>Name</th><th>Country</th><th>TRN</th><th class="text-right">Expenses</th><th>Status</th><th></th></tr></thead>
            <tbody>
            @forelse ($suppliers as $supplier)
                <tr>
                    <td class="font-medium">{{ $supplier->name }}</td>
                    <td>{{ $supplier->country === 'AE' ? 'UAE · '.$supplier->emirate : $supplier->country }}</td>
                    <td class="font-mono text-xs">{{ $supplier->trn ?? '—' }}</td>
                    <td class="text-right tabular-nums"><a class="text-brand-600 hover:underline" href="{{ route('expenses.index', ['supplier_id' => $supplier->id]) }}">{{ $supplier->expenses_count }}</a></td>
                    <td>@if ($supplier->active)<span class="badge bg-emerald-100 text-emerald-800">Active</span>@else<span class="badge bg-slate-100 text-slate-600">Inactive</span>@endif</td>
                    <td class="text-right">@can('manage-expenses')<a class="text-brand-600 hover:underline" href="{{ route('suppliers.edit', $supplier) }}">Edit</a>@endcan</td>
                </tr>
            @empty
                <tr><td colspan="6" class="text-slate-500">No suppliers yet. Add one before booking an expense.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
</x-layouts.app>
