<x-layouts.app :title="$landlord->exists ? 'Edit '.$landlord->legal_name : 'Add landlord'">
    <x-slot:subtitle>{{ $landlord->exists ? $landlord->code.' · the code can never change' : 'A landlord code is assigned automatically and can never change.' }}</x-slot:subtitle>

    <form method="POST" action="{{ $landlord->exists ? route('landlords.update', $landlord) : route('landlords.store') }}" class="space-y-6">
        @csrf
        @if ($landlord->exists) @method('PUT') @endif

        <div class="card">
            <div class="card-header"><h2 class="card-title">Identity</h2></div>
            <div class="grid gap-4 p-5 md:grid-cols-2">
                <x-field name="legal_name" label="Full legal name" :value="$landlord->legal_name" required help="Exactly as on the title deed or trade licence. Printed on invoices as the supplier." />
                <x-select name="type" label="Type" :options="['individual' => 'Individual', 'company' => 'Company']" :value="$landlord->type ?? 'individual'" />
                <x-select name="id_document_type" label="ID document" :options="['emirates_id' => 'Emirates ID', 'passport' => 'Passport', 'trade_licence' => 'Trade licence']" :value="$landlord->id_document_type" placeholder="Not recorded" />
                <x-field name="id_document_ref" label="ID document reference" :placeholder="$landlord->exists && filled($landlord->id_document_ref) ? 'Stored. Leave blank to keep it.' : ''" autocomplete="off" help="Stored encrypted, never shown again and never printed on any document." />
                <x-field name="email" label="Email" type="email" :value="$landlord->email" />
                <x-field name="phone" label="Phone" :value="$landlord->phone" help="Contact details are for Gala's use only and never appear on invoices." />
                @if ($landlord->exists)
                    <x-select name="status" label="Status" :options="['active' => 'Active', 'inactive' => 'Inactive', 'offboarded' => 'Offboarded']" :value="$landlord->status" />
                @endif
            </div>
        </div>

        <div class="card">
            <div class="card-header"><h2 class="card-title">VAT</h2></div>
            <div class="grid gap-4 p-5 md:grid-cols-2">
                <x-select name="vat_registered" label="VAT registered" :options="['1' => 'Yes', '0' => 'No']" :value="$landlord->vat_registered" placeholder="Not confirmed yet" help="Registered: guest documents are Tax Invoices with VAT. Not registered: plain Invoices with no VAT." />
                <x-field name="trn" label="TRN" :value="$landlord->trn" inputmode="numeric" maxlength="15" help="15 digits. Required when VAT registered." />
                <x-select name="vat_period_type" label="VAT return period" :options="['quarterly' => 'Quarterly', 'monthly' => 'Monthly']" :value="$landlord->vat_period_type" placeholder="Not recorded" />
                <x-select name="vat_stagger" label="Quarter stagger" :options="['jan_mar' => 'Jan–Mar, Apr–Jun, …', 'feb_apr' => 'Feb–Apr, May–Jul, …', 'mar_may' => 'Mar–May, Jun–Aug, …']" :value="$landlord->vat_stagger" placeholder="Not recorded" />
                <x-select name="gala_files_return" label="Gala files this landlord's VAT return" :options="['0' => 'No', '1' => 'Yes (appointed as tax agent)']" :value="$landlord->gala_files_return ?? false" />
            </div>
        </div>

        <div class="card">
            <div class="card-header"><h2 class="card-title">Payout bank details</h2></div>
            <div class="grid gap-4 p-5 md:grid-cols-2">
                <x-field name="bank_account_name" label="Account name" :value="$landlord->bank_account_name" />
                <x-field name="bank_name" label="Bank" :value="$landlord->bank_name" />
                <x-field name="bank_iban" label="IBAN" :value="$landlord->bank_iban" />
                <x-field name="bank_swift" label="SWIFT / BIC" :value="$landlord->bank_swift" />
                <x-select name="payout_rule" label="Payout rule" :options="\App\Models\Landlord::PAYOUT_RULES" :value="$landlord->payout_rule ?? 'monthly'" help="The owner balance is carried from statement to statement. Held: Gala keeps the balance for the owner and it is not flagged as unpaid." />
                <x-field name="payout_note" label="Payout note" :value="$landlord->payout_note" help="Shown on the owner balance, e.g. why funds are held." />
            </div>
        </div>

        <div class="card p-5">
            <label class="label" for="notes">Notes</label>
            <textarea class="input" id="notes" name="notes" rows="3">{{ old('notes', $landlord->notes) }}</textarea>
        </div>

        <div class="flex justify-end gap-3">
            <a class="btn btn-secondary" href="{{ $landlord->exists ? route('landlords.show', $landlord) : route('landlords.index') }}">Cancel</a>
            <button class="btn btn-primary">{{ $landlord->exists ? 'Save changes' : 'Create landlord' }}</button>
        </div>
    </form>
</x-layouts.app>
