<x-layouts.app title="Master-data completeness">
    <x-slot:subtitle>{{ $complete }} of {{ $rows->count() }} {{ Str::plural('property', $rows->count()) }} complete · {{ $blocked }} blocked from invoicing</x-slot:subtitle>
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
        <table class="table">
            <thead><tr><th>Property</th><th>Landlord</th><th>Blocks invoicing</th><th>Also missing</th></tr></thead>
            <tbody>
            @forelse ($rows as $row)
                <tr>
                    <td class="whitespace-nowrap">
                        <a class="font-medium text-brand-600 hover:underline" href="{{ route('properties.show', $row['property']) }}">{{ $row['property']->official_name }}</a>
                        <div class="text-xs text-slate-500">{{ $row['property']->status->label() }}</div>
                    </td>
                    <td><span class="font-mono text-xs text-slate-500">{{ $row['property']->landlord->code }}</span> {{ $row['property']->landlord->legal_name }}</td>
                    <td>
                        @forelse (array_filter($row['issues'], fn ($i) => $i['blocking']) as $issue)
                            <div class="text-red-800">{{ $issue['label'] }}</div>
                        @empty
                            <span class="badge bg-emerald-100 text-emerald-800">Ready to invoice</span>
                        @endforelse
                    </td>
                    <td class="text-slate-600">
                        @foreach (array_filter($row['issues'], fn ($i) => ! $i['blocking']) as $issue)
                            <div>{{ $issue['label'] }}</div>
                        @endforeach
                    </td>
                </tr>
            @empty
                <tr><td colspan="4" class="text-slate-500">No properties yet. Add one, or bulk load from the Import screen.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
</x-layouts.app>
