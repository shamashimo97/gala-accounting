<x-layouts.app title="Listing mapping">
    @php
        $unmapped = $listings->filter(fn ($l) => $l->property_id === null && ! $l->internal_only)->count();
    @endphp
    <x-slot:subtitle>{{ $listings->count() }} Hostaway {{ Str::plural('listing', $listings->count()) }} · {{ $unmapped }} unmapped · unmapped listings block invoicing</x-slot:subtitle>

    @can('manage-masterdata')
        <div class="card">
            <div class="card-header"><h2 class="card-title">Add a listing by hand</h2></div>
            <form method="POST" action="{{ route('listings.store') }}" class="flex flex-wrap items-end gap-4 p-5">
                @csrf
                <div class="w-48"><x-field name="hostaway_listing_id" label="Hostaway listing ID" inputmode="numeric" required /></div>
                <div class="min-w-64 flex-1"><x-field name="name" label="Listing name in Hostaway" required /></div>
                <button class="btn btn-secondary">Add listing</button>
            </form>
            <p class="help px-5 pb-4">The Hostaway sync (phase 3) fills this list automatically.</p>
        </div>
    @endcan

    <div class="card overflow-x-auto">
        <table class="table">
            <thead><tr><th>Hostaway ID</th><th>Listing name</th><th>State</th><th>Property</th><th></th></tr></thead>
            <tbody>
            @forelse ($listings as $listing)
                <tr>
                    <td class="font-mono text-xs whitespace-nowrap">{{ $listing->hostaway_listing_id }}</td>
                    <td class="font-medium text-slate-900">{{ $listing->name }}</td>
                    <td class="whitespace-nowrap">
                        @if ($listing->internal_only)
                            <span class="badge bg-slate-100 text-slate-600">Internal only</span>
                            <div class="text-xs text-slate-500">{{ $listing->internal_only_reason }}</div>
                        @elseif ($listing->property_id)
                            <span class="badge bg-emerald-100 text-emerald-800">Mapped</span>
                        @else
                            <span class="badge bg-red-100 text-red-800">Unmapped</span>
                        @endif
                    </td>
                    <td>
                        @if ($listing->property)
                            <a class="text-brand-600 hover:underline" href="{{ route('properties.show', $listing->property) }}">{{ $listing->property->official_name }}</a>
                            <div class="text-xs text-slate-500">{{ $listing->property->landlord->code }} · {{ $listing->property->landlord->legal_name }}</div>
                        @elseif (! $listing->internal_only && auth()->user()->can('manage-masterdata'))
                            <form method="POST" action="{{ route('listings.map', $listing) }}" class="flex gap-2">
                                @csrf
                                <select class="input w-72" name="property_id" required aria-label="Property for listing {{ $listing->hostaway_listing_id }}">
                                    <option value="">Choose a property</option>
                                    @foreach ($properties as $property)
                                        <option value="{{ $property->id }}">{{ $property->official_name }} ({{ $property->landlord->code }})</option>
                                    @endforeach
                                </select>
                                <button class="btn btn-secondary">Map</button>
                            </form>
                        @endif
                    </td>
                    <td class="text-right">
                        @can('manage-masterdata')
                            @if ($listing->property_id)
                                <form method="POST" action="{{ route('listings.unmap', $listing) }}">@csrf<button class="btn btn-secondary">Unmap</button></form>
                            @elseif ($listing->internal_only)
                                <form method="POST" action="{{ route('listings.internal-only', $listing) }}">@csrf
                                    <input type="hidden" name="internal_only" value="0">
                                    <button class="btn btn-secondary">Clear flag</button>
                                </form>
                            @else
                                <form method="POST" action="{{ route('listings.internal-only', $listing) }}" class="flex justify-end gap-2">@csrf
                                    <input type="hidden" name="internal_only" value="1">
                                    <input class="input w-48" name="internal_only_reason" placeholder="Reason" required aria-label="Reason listing {{ $listing->hostaway_listing_id }} is internal only">
                                    <button class="btn btn-secondary whitespace-nowrap">Internal only</button>
                                </form>
                            @endif
                        @endcan
                    </td>
                </tr>
            @empty
                <tr><td colspan="5" class="text-slate-500">No Hostaway listings recorded yet.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
</x-layouts.app>
