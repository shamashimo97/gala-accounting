<x-layouts.app :title="$supplier->exists ? 'Edit supplier' : 'Add supplier'">
    <form method="POST" action="{{ $supplier->exists ? route('suppliers.update', $supplier) : route('suppliers.store') }}" class="card max-w-3xl space-y-4 p-5">
        @csrf
        @if ($supplier->exists) @method('PUT') @endif
        <x-field name="name" label="Legal name" :value="$supplier->name" required />
        <div class="grid gap-4 sm:grid-cols-3">
            <x-field name="country" label="Country code" :value="$supplier->country" maxlength="2" help="AE for the UAE. Two letters, for example IE or US." required />
            <x-select name="emirate" label="Emirate (UAE suppliers)" :options="array_combine(\App\Models\Supplier::EMIRATES, \App\Models\Supplier::EMIRATES)" :value="$supplier->emirate" placeholder="Not in the UAE" />
            <x-field name="trn" label="TRN" :value="$supplier->trn" inputmode="numeric" maxlength="15" help="15 digits. Needed to recover input VAT." />
        </div>
        <x-field name="address" label="Address" :value="$supplier->address" />
        <x-field name="email" label="Email" type="email" :value="$supplier->email" />
        <x-field name="notes" label="Notes" :value="$supplier->notes" />
        <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="active" value="1" @checked(old('active', $supplier->active))> Active</label>
        <div class="flex gap-2">
            <button class="btn btn-primary">Save supplier</button>
            <a class="btn btn-secondary" href="{{ route('suppliers.index') }}">Cancel</a>
        </div>
    </form>
</x-layouts.app>
