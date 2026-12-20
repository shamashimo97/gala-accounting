<x-layouts.app :title="$property->official_name">
    <x-slot:subtitle>{{ $property->code }} · {{ $property->landlord->code }} · {{ $property->landlord->legal_name }} · {{ $property->status->label() }}</x-slot:subtitle>
    <x-slot:actions>
        <a class="btn btn-secondary" href="{{ route('landlords.show', $property->landlord) }}">Landlord</a>
        @can('manage-masterdata')<a class="btn btn-primary" href="{{ route('properties.edit', $property) }}">Edit</a>@endcan
    </x-slot:actions>

    <div class="grid gap-6 lg:grid-cols-3">
        <div class="card p-5 lg:col-span-2">
            <h2 class="card-title mb-3">Invoice details</h2>
            <dl class="grid gap-x-8 gap-y-2 text-sm sm:grid-cols-2">
                <div class="flex justify-between gap-4 sm:col-span-2"><dt class="text-slate-500">Invoice address</dt><dd class="text-right font-medium">{{ $property->invoiceAddress() ?? 'Missing' }}</dd></div>
                <div class="flex justify-between gap-4"><dt class="text-slate-500">Title deed no.</dt><dd>{{ $property->title_deed_no ?? '—' }}</dd></div>
                <div class="flex justify-between gap-4"><dt class="text-slate-500">Plot no.</dt><dd>{{ $property->plot_no ?? '—' }}</dd></div>
                <div class="flex justify-between gap-4"><dt class="text-slate-500">DTCM permit no.</dt><dd>{{ $property->dtcm_permit_no ?? '—' }}</dd></div>
                <div class="flex justify-between gap-4"><dt class="text-slate-500">Type</dt><dd>{{ $property->property_type ? ucfirst($property->property_type) : '—' }}{{ $property->bedrooms !== null ? ' · '.$property->bedrooms.' BR' : '' }}</dd></div>
                <div class="flex justify-between gap-4"><dt class="text-slate-500">Size</dt><dd>{{ $property->size_sqft !== null ? number_format((float) $property->size_sqft, 2).' sq ft' : '—' }}</dd></div>
                <div class="flex justify-between gap-4"><dt class="text-slate-500">Fee in force today</dt><dd>{{ $currentAgreement?->summary() ?? 'None' }}</dd></div>
            </dl>
        </div>
        <div class="card p-5">
            <h2 class="card-title mb-3">Data completeness</h2>
            @if ($issues === [])
                <span class="badge bg-emerald-100 text-emerald-800">Profile complete</span>
            @else
                <ul class="space-y-1.5 text-sm">
                    @foreach ($issues as $issue)
                        <li class="flex items-start gap-2">
                            <span @class(['badge mt-0.5 shrink-0', 'bg-red-100 text-red-800' => $issue['blocking'], 'bg-amber-100 text-amber-800' => ! $issue['blocking']])>{{ $issue['blocking'] ? 'Blocks invoicing' : 'Missing' }}</span>
                            <span>@if (($issue['level'] ?? null) === 'landlord')<a class="text-brand-600 hover:underline" href="{{ route('landlords.show', $property->landlord) }}">Landlord</a>: @endif{{ $issue['label'] }}</span>
                        </li>
                    @endforeach
                </ul>
            @endif
        </div>
    </div>

    <div class="card overflow-hidden">
        <div class="card-header"><h2 class="card-title">Management fee agreements</h2></div>
        <table class="table">
            <thead><tr><th>Valid from</th><th>Valid to</th><th>Fee</th><th>Basis</th><th>VAT</th><th>Source</th><th>Status</th><th></th></tr></thead>
            <tbody>
            @forelse ($property->feeAgreements->sortByDesc('valid_from') as $agreement)
                <tr>
                    <td class="whitespace-nowrap">{{ $agreement->valid_from->format('d M Y') }}</td>
                    <td class="whitespace-nowrap">{{ $agreement->valid_to?->format('d M Y') ?? 'Open-ended' }}</td>
                    <td class="font-medium text-slate-900 tabular-nums">{{ $agreement->fee_percent }}%</td>
                    <td>{{ config('gala.settings.fee_basis_default.options')[$agreement->fee_basis->value] }}</td>
                    <td>{{ $agreement->vat_mode->value === 'exclusive' ? 'Plus VAT' : 'VAT included' }}</td>
                    <td>{{ ucfirst($agreement->source) }}</td>
                    <td>
                        @if ($agreement->isConfirmed())
                            <span class="badge bg-emerald-100 text-emerald-800">Confirmed</span>
                            <div class="text-xs text-slate-500">{{ $agreement->confirmedBy?->name }}</div>
                        @else
                            <span class="badge bg-amber-100 text-amber-800">Needs confirmation</span>
                        @endif
                    </td>
                    <td class="text-right">
                        @if (! $agreement->isConfirmed())
                            @can('manage-fee-agreements')
                                <form method="POST" action="{{ route('fee-agreements.confirm', $agreement) }}">@csrf
                                    <button class="btn btn-secondary">Confirm</button>
                                </form>
                            @endcan
                        @endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="8" class="text-slate-500">No fee agreement yet. This property cannot be invoiced until one is in force.</td></tr>
            @endforelse
            </tbody>
        </table>
        @can('manage-fee-agreements')
            <form method="POST" action="{{ route('fee-agreements.store', $property) }}" class="grid items-end gap-4 border-t border-slate-200 p-5 md:grid-cols-6">
                @csrf
                <x-field name="fee_percent" label="Fee %" inputmode="decimal" placeholder="20" required />
                <x-select name="vat_mode" label="VAT" :options="['exclusive' => 'Plus VAT (exclusive)', 'inclusive' => 'VAT included (inclusive)']" />
                <div class="md:col-span-2">
                    <x-select name="fee_basis" label="Fee basis" :options="config('gala.settings.fee_basis_default.options')" :value="app(\App\Services\Settings::class)->get('fee_basis_default')" />
                </div>
                <x-field name="valid_from" label="Valid from" type="date" required />
                <x-field name="valid_to" label="Valid to (optional)" type="date" />
                <div class="md:col-span-6 flex items-center justify-between gap-4">
                    <p class="help">A reservation always uses the agreement in force on its check-in date. Adding a new agreement end-dates the current open-ended one the day before.</p>
                    <button class="btn btn-secondary shrink-0">Add agreement</button>
                </div>
            </form>
        @endcan
    </div>

    <div class="grid gap-6 lg:grid-cols-2">
        <div class="card overflow-hidden">
            <div class="card-header"><h2 class="card-title">Hostaway listings</h2></div>
            <table class="table">
                <tbody>
                @forelse ($property->listings as $listing)
                    <tr>
                        <td class="font-mono text-xs">{{ $listing->hostaway_listing_id }}</td>
                        <td>{{ $listing->name }}</td>
                        <td class="text-right">
                            @can('manage-masterdata')
                                <form method="POST" action="{{ route('listings.unmap', $listing) }}">@csrf<button class="btn btn-secondary">Unmap</button></form>
                            @endcan
                        </td>
                    </tr>
                @empty
                    <tr><td class="text-slate-500">No listing mapped. Reservations cannot reach this property yet.</td></tr>
                @endforelse
                </tbody>
            </table>
            @can('manage-masterdata')
                @if ($unmappedListings->isNotEmpty())
                    <form method="POST" action="" class="flex items-end gap-3 border-t border-slate-200 p-5" onsubmit="this.action = this.listing.value">
                        @csrf
                        <input type="hidden" name="property_id" value="{{ $property->id }}">
                        <div class="min-w-0 flex-1">
                            <label class="label" for="listing">Map an unmapped listing</label>
                            <select class="input" id="listing" name="listing">
                                @foreach ($unmappedListings as $listing)
                                    <option value="{{ route('listings.map', $listing) }}">{{ $listing->hostaway_listing_id }} · {{ $listing->name }}</option>
                                @endforeach
                            </select>
                        </div>
                        <button class="btn btn-secondary">Map</button>
                    </form>
                @endif
            @endcan
        </div>

        <div class="card overflow-hidden">
            <div class="card-header"><h2 class="card-title">Status history</h2></div>
            <table class="table">
                <tbody>
                @foreach ($property->statusHistory->reverse() as $row)
                    <tr>
                        <td class="whitespace-nowrap">{{ $row->effective_from->format('d M Y') }}</td>
                        <td><span class="badge bg-slate-100 text-slate-600">{{ $row->status->label() }}</span></td>
                        <td class="text-slate-500">{{ $row->note }}{{ $row->changedBy ? ' · '.$row->changedBy->name : '' }}</td>
                    </tr>
                @endforeach
                </tbody>
            </table>
            @can('manage-masterdata')
                <form method="POST" action="{{ route('properties.status', $property) }}" class="grid items-end gap-3 border-t border-slate-200 p-5 sm:grid-cols-4">
                    @csrf
                    <x-select name="status" label="New status" :options="collect($statuses)->mapWithKeys(fn ($s) => [$s->value => $s->label()])->all()" :value="$property->status" />
                    <x-field name="effective_from" label="Effective from" type="date" :value="\App\Support\Dubai::today()->toDateString()" :max="\App\Support\Dubai::today()->toDateString()" required />
                    <x-field name="note" label="Note" />
                    <button class="btn btn-secondary">Change status</button>
                </form>
            @endcan
        </div>
    </div>

    <x-attachments :attachments="$property->attachments" target-type="property" :target-id="$property->id" :types="$attachmentTypes" />

    @if ($property->notes)
        <div class="card p-5 text-sm whitespace-pre-line text-slate-700">{{ $property->notes }}</div>
    @endif
</x-layouts.app>
