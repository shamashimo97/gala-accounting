@php use App\Support\Money; @endphp
<x-layouts.app title="Company expenses">
    <x-slot:subtitle>Gala Guests' own costs. A draft can be edited; a posted expense can only be reversed.</x-slot:subtitle>
    <x-slot:actions>
        <a class="btn btn-secondary" href="{{ route('expenses.recurring') }}">Recurring bills</a>
        @can('manage-expenses')<a class="btn btn-primary" href="{{ route('expenses.create') }}">Book expense</a>@endcan
    </x-slot:actions>

    <div class="grid gap-4 sm:grid-cols-2">
        <a class="card p-4 hover:bg-slate-50" href="{{ route('expenses.index', ['status' => 'draft']) }}"><div class="text-xs text-slate-500">Drafts waiting to be posted</div><div class="mt-1 text-2xl font-semibold tabular-nums">{{ $drafts }}</div></a>
        <a class="card p-4 hover:bg-slate-50" href="{{ route('expenses.index', ['paid' => 'no']) }}"><div class="text-xs text-slate-500">Owed to suppliers</div><div class="mt-1 text-2xl font-semibold tabular-nums">{{ Money::format($unpaid) }}</div></a>
    </div>

    <form method="GET" class="flex flex-wrap items-end gap-3">
        <div class="w-40">
            <label class="label" for="status">Status</label>
            <select class="input" id="status" name="status">
                <option value="">All</option>
                @foreach (['draft' => 'Draft', 'posted' => 'Posted', 'reversed' => 'Reversed'] as $key => $label)<option value="{{ $key }}" @selected(($filters['status'] ?? '') === $key)>{{ $label }}</option>@endforeach
            </select>
        </div>
        <div class="w-64">
            <label class="label" for="supplier_id">Supplier</label>
            <select class="input" id="supplier_id" name="supplier_id">
                <option value="">All suppliers</option>
                @foreach ($suppliers as $supplier)<option value="{{ $supplier->id }}" @selected((string) ($filters['supplier_id'] ?? '') === (string) $supplier->id)>{{ $supplier->name }}</option>@endforeach
            </select>
        </div>
        <div class="w-40">
            <label class="label" for="month">Invoice month</label>
            <input class="input" type="month" id="month" name="month" value="{{ $filters['month'] ?? '' }}">
        </div>
        <button class="btn btn-secondary">Filter</button>
        @if (array_filter($filters))<a class="btn btn-secondary" href="{{ route('expenses.index') }}">Clear</a>@endif
    </form>

    <div class="card overflow-x-auto">
        <table class="table">
            <thead><tr><th>Our ref</th><th>Supplier</th><th>Invoice</th><th>Invoice date</th><th class="text-right">Net</th><th class="text-right">VAT</th><th class="text-right">Total</th><th>Status</th></tr></thead>
            <tbody>
            @forelse ($expenses as $expense)
                <tr>
                    <td class="whitespace-nowrap"><a class="font-medium text-brand-600 hover:underline" href="{{ route('expenses.show', $expense) }}">{{ $expense->ref }}</a></td>
                    <td>{{ $expense->supplier->name }}</td>
                    <td>{{ $expense->supplier_invoice_no ?? '—' }}</td>
                    <td class="whitespace-nowrap">{{ $expense->invoice_date?->format('d M Y') ?? '—' }}</td>
                    <td class="text-right tabular-nums">{{ Money::format($expense->net) }}</td>
                    <td class="text-right tabular-nums">{{ Money::format($expense->vat) }}</td>
                    <td class="text-right font-medium tabular-nums">{{ Money::format($expense->gross) }}</td>
                    <td class="whitespace-nowrap"><x-expense-status :expense="$expense" />
                        @if ($expense->status === 'draft' && ! $expense->attachments_count)<span class="badge bg-amber-100 text-amber-800">No invoice attached</span>@endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="8" class="text-slate-500">No expenses match.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>

    {{ $expenses->links() }}
</x-layouts.app>
