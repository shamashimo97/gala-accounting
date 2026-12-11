<x-layouts.app title="Landlords">
    <x-slot:subtitle>{{ $landlords->count() }} {{ Str::plural('landlord', $landlords->count()) }}{{ $search !== '' ? ' matching "'.$search.'"' : '' }}</x-slot:subtitle>
    <x-slot:actions>
        @can('manage-masterdata')<a class="btn btn-primary" href="{{ route('landlords.create') }}">Add landlord</a>@endcan
    </x-slot:actions>

    <form method="GET" class="flex gap-3">
        <input class="input max-w-sm" name="q" value="{{ $search }}" placeholder="Search by name or code">
        <button class="btn btn-secondary">Search</button>
    </form>

    <div class="card overflow-hidden">
        <table class="table">
            <thead><tr><th>Code</th><th>Legal name</th><th>Type</th><th>VAT</th><th>Properties</th><th>Status</th></tr></thead>
            <tbody>
            @forelse ($landlords as $landlord)
                <tr>
                    <td class="font-mono text-xs whitespace-nowrap">{{ $landlord->code }}</td>
                    <td><a class="font-medium text-brand-600 hover:underline" href="{{ route('landlords.show', $landlord) }}">{{ $landlord->legal_name }}</a></td>
                    <td>{{ $landlord->type->label() }}</td>
                    <td>
                        @if ($landlord->vat_registered === null)
                            <span class="badge bg-amber-100 text-amber-800">Not confirmed</span>
                        @elseif ($landlord->vat_registered)
                            <span class="badge bg-emerald-100 text-emerald-800">Registered</span>
                            <span class="ml-1 font-mono text-xs text-slate-500">{{ $landlord->trn }}</span>
                        @else
                            <span class="badge bg-slate-100 text-slate-600">Not registered</span>
                        @endif
                    </td>
                    <td>{{ $landlord->properties_count }}</td>
                    <td><span class="badge bg-slate-100 text-slate-600">{{ $landlord->status->label() }}</span></td>
                </tr>
            @empty
                <tr><td colspan="6" class="text-slate-500">No landlords yet. Add one, or bulk load from the Import screen.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
</x-layouts.app>
