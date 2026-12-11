<x-layouts.app :title="$property->exists ? 'Edit '.$property->official_name : 'Add property'">
    <x-slot:subtitle>Use the official name from the title deed, not the Hostaway nickname.</x-slot:subtitle>

    <form method="POST" action="{{ $property->exists ? route('properties.update', $property) : route('properties.store') }}" class="space-y-6">
        @csrf
        @if ($property->exists) @method('PUT') @endif

        <div class="card">
            <div class="card-header"><h2 class="card-title">Property</h2></div>
            <div class="grid gap-4 p-5 md:grid-cols-2">
                @if ($property->exists)
                    <div>
                        <span class="label">Landlord</span>
                        <div class="input bg-slate-50 text-slate-600">{{ $property->landlord->code }} · {{ $property->landlord->legal_name }}</div>
                        <p class="help">A property cannot be moved to another landlord.</p>
                    </div>
                @else
                    <x-select name="landlord_id" label="Landlord" :options="$landlords->mapWithKeys(fn ($l) => [$l->id => $l->code.' · '.$l->legal_name])->all()" :value="$property->landlord_id" placeholder="Choose a landlord" required help="Fixed once the property is created." />
                @endif
                <x-field name="official_name" label="Official property name" :value="$property->official_name" required />
                <x-field name="building" label="Building" :value="$property->building" />
                <x-field name="unit_no" label="Unit no." :value="$property->unit_no" />
                <x-field name="community" label="Community" :value="$property->community" help="e.g. Business Bay" />
                <x-select name="property_type" label="Property type" :options="['studio' => 'Studio', 'apartment' => 'Apartment', 'townhouse' => 'Townhouse', 'villa' => 'Villa', 'other' => 'Other']" :value="$property->property_type" placeholder="Not recorded" />
                <x-field name="bedrooms" label="Bedrooms" type="number" min="0" max="20" :value="$property->bedrooms" />
                <x-field name="size_sqft" label="Size (sq ft)" :value="$property->size_sqft" inputmode="decimal" />
                @unless ($property->exists)
                    <x-select name="status" label="Status" :options="['onboarding' => 'Onboarding', 'active' => 'Active', 'inactive' => 'Inactive']" value="onboarding" />
                @endunless
            </div>
        </div>

        <div class="card">
            <div class="card-header"><h2 class="card-title">Title, permit and invoice address</h2></div>
            <div class="grid gap-4 p-5 md:grid-cols-2">
                <x-field name="title_deed_no" label="Title deed no." :value="$property->title_deed_no" />
                <x-field name="plot_no" label="Plot no." :value="$property->plot_no" />
                <x-field name="dtcm_permit_no" label="DTCM permit no." :value="$property->dtcm_permit_no" />
                <x-field name="invoice_address_override" label="Invoice address override" :value="$property->invoice_address_override" help="Leave blank to use &quot;Building Unit, Community, Dubai, UAE&quot;." />
            </div>
        </div>

        <div class="card p-5">
            <label class="label" for="notes">Notes</label>
            <textarea class="input" id="notes" name="notes" rows="3">{{ old('notes', $property->notes) }}</textarea>
        </div>

        <div class="flex justify-end gap-3">
            <a class="btn btn-secondary" href="{{ $property->exists ? route('properties.show', $property) : route('properties.index') }}">Cancel</a>
            <button class="btn btn-primary">{{ $property->exists ? 'Save changes' : 'Create property' }}</button>
        </div>
    </form>
</x-layouts.app>
