<x-layouts.app title="Properties">
    <x-slot:subtitle>{{ $rows->count() }} {{ Str::plural('property', $rows->count()) }} · {{ $rows->where('blocking', 0)->count() }} ready to invoice</x-slot:subtitle>
    <x-slot:actions>
        <a class="btn btn-secondary" href="{{ route('properties.export-ids') }}">Download property IDs</a>
        @can('manage-masterdata')<a class="btn btn-primary" href="{{ route('properties.create') }}">Add property</a>@endcan
    </x-slot:actions>

    <form method="GET" class="flex flex-wrap gap-3">
        <input class="input max-w-sm" name="q" value="{{ $search }}" placeholder="Search property ID, property or landlord">
        <select class="input w-44" name="status">
            <option value="">All statuses</option>
            @foreach ($statuses as $option)<option value="{{ $option->value }}" @selected($status === $option->value)>{{ $option->label() }}</option>@endforeach
        </select>
        <button class="btn btn-secondary">Filter</button>
    </form>

    <div class="card overflow-hidden">
        <table class="table">
            <thead><tr><th>ID</th><th>Official name</th><th>Landlord</th><th>Invoice address</th><th>Status</th><th>Data</th></tr></thead>
            <tbody>
            @forelse ($rows as $row)
                @php
                    $property = $row['property'];
                @endphp
                <tr>
                    <td class="font-mono text-xs whitespace-nowrap">{{ $property->code }}</td>
                    <td><a class="font-medium text-brand-600 hover:underline" href="{{ route('properties.show', $property) }}">{{ $property->official_name }}</a></td>
                    <td><span class="font-mono text-xs text-slate-500">{{ $property->landlord->code }}</span> {{ $property->landlord->legal_name }}</td>
                    <td>{{ $property->invoiceAddress() ?? '—' }}</td>
                    <td><span class="badge bg-slate-100 text-slate-600">{{ $property->status->label() }}</span></td>
                    <td class="whitespace-nowrap">
                        @if ($row['issues'] === [])
                            <span class="badge bg-emerald-100 text-emerald-800">Profile complete</span>
                        @elseif ($row['blocking'] > 0)
                            <span class="badge bg-red-100 text-red-800">{{ $row['blocking'] }} blocking</span>
                            @if (count($row['issues']) > $row['blocking'])<span class="badge bg-amber-100 text-amber-800">{{ count($row['issues']) - $row['blocking'] }} other</span>@endif
                        @else
                            <span class="badge bg-amber-100 text-amber-800">{{ count($row['issues']) }} missing</span>
                        @endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="6" class="text-slate-500">No properties match. Add one, or bulk load from the Import screen.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
</x-layouts.app>
