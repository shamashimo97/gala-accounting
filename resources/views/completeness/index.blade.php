<x-layouts.app title="Master-data completeness">
    <x-slot:subtitle>{{ $complete }} of {{ $rows->count() }} {{ Str::plural('property', $rows->count()) }} complete · {{ $blocked }} blocked from invoicing · {{ $landlordRows->count() }} of {{ $landlordCount }} {{ Str::plural('landlord', $landlordCount) }} missing data</x-slot:subtitle>
    <x-slot:actions>
        <a class="btn btn-secondary" href="{{ route('completeness.export') }}">Export CSV</a>
    </x-slot:actions>

    @if ($companyMissing !== [])
        <div class="rounded-2xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">
            <span class="font-semibold">Gala Guests' own profile is incomplete:</span> {{ implode(', ', $companyMissing) }}.
            No tax invoice can be issued until the TRN and address are set.
            <a class="underline" href="{{ route('company.edit') }}">Open company profile</a>
        </div>
    @endif

    <div class="card overflow-hidden">
        <div class="card-header">
            <h2 class="card-title">Landlords</h2>
            <p class="text-xs text-slate-500">Filled once on the landlord, it clears for every unit they own. Individuals need an Emirates ID or passport; only companies need a trade licence.</p>
        </div>
        <table class="table">
            <thead><tr><th>Landlord</th><th>Units</th><th>Blocks invoicing</th><th>Also missing</th><th></th></tr></thead>
            <tbody>
            @forelse ($landlordRows as $row)
                <tr>
                    <td class="whitespace-nowrap">
                        <a class="font-medium text-brand-600 hover:underline" href="{{ route('landlords.show', $row['landlord']) }}">{{ $row['landlord']->legal_name }}</a>
                        <div class="text-xs text-slate-500"><span class="font-mono">{{ $row['landlord']->code }}</span> · {{ $row['landlord']->type->label() }}</div>
                    </td>
                    <td class="text-slate-600">
                        <details>
                            <summary class="cursor-pointer">{{ $row['properties']->count() }} {{ Str::plural('unit', $row['properties']->count()) }}</summary>
                            @foreach ($row['properties'] as $property)
                                <div class="text-xs">{{ $property->official_name }}</div>
                            @endforeach
                        </details>
                    </td>
                    <td>
                        @foreach (array_filter($row['issues'], fn ($i) => $i['blocking']) as $issue)
                            <div class="text-red-800">{{ $issue['label'] }}</div>
                        @endforeach
                    </td>
                    <td class="text-slate-600">
                        @foreach (array_filter($row['issues'], fn ($i) => ! $i['blocking']) as $issue)
                            <div>{{ $issue['label'] }}</div>
                        @endforeach
                    </td>
                    <td class="text-right whitespace-nowrap">
                        @can('manage-masterdata')
                            <a class="btn btn-secondary" href="{{ route('landlords.edit', $row['landlord']) }}">Fill in</a>
                        @endcan
                    </td>
                </tr>
            @empty
                <tr><td colspan="5"><span class="badge bg-emerald-100 text-emerald-800">Every landlord is complete</span></td></tr>
            @endforelse
            </tbody>
        </table>
    </div>

    <div class="card overflow-hidden">
        <div class="card-header">
            <h2 class="card-title">Units</h2>
            <p class="text-xs text-slate-500">Only what belongs to the unit itself: address, DTCM permit, title deed, management agreement, listing and fee.</p>
        </div>
        <table class="table">
            <thead><tr><th>Property</th><th>Landlord</th><th>Blocks invoicing</th><th>Also missing</th></tr></thead>
            <tbody>
            @forelse ($unitRows as $row)
                <tr>
                    <td class="whitespace-nowrap">
                        <a class="font-medium text-brand-600 hover:underline" href="{{ route('properties.show', $row['property']) }}">{{ $row['property']->official_name }}</a>
                        <div class="text-xs text-slate-500"><span class="font-mono">{{ $row['property']->code }}</span> · {{ $row['property']->status->label() }}</div>
                    </td>
                    <td><span class="font-mono text-xs text-slate-500">{{ $row['property']->landlord->code }}</span> {{ $row['property']->landlord->legal_name }}</td>
                    <td>
                        @forelse (array_filter($row['issues'], fn ($i) => $i['blocking']) as $issue)
                            <div class="text-red-800">{{ $issue['label'] }}</div>
                        @empty
                            <span class="text-xs text-slate-400">Nothing on the unit</span>
                        @endforelse
                    </td>
                    <td class="text-slate-600">
                        @foreach (array_filter($row['issues'], fn ($i) => ! $i['blocking']) as $issue)
                            <div>{{ $issue['label'] }}</div>
                        @endforeach
                    </td>
                </tr>
            @empty
                <tr><td colspan="4" class="text-slate-500">{{ $rows->isEmpty() ? 'No properties yet. Add one, or bulk load from the Import screen.' : 'Every unit is complete.' }}</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
</x-layouts.app>
