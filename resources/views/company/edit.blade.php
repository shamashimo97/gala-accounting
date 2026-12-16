<x-layouts.app title="Company profile">
    <x-slot:subtitle>Gala Guests' own details, printed on every document as agent and as supplier of the management fee.</x-slot:subtitle>

    <form method="POST" action="{{ route('company.update') }}" class="space-y-6">
        @csrf @method('PUT')
        <fieldset @disabled(! auth()->user()->can('manage-company')) class="space-y-6">
            <div class="card">
                <div class="card-header">
                    <h2 class="card-title">Legal details</h2>
                    @cannot('manage-company')<span class="badge bg-slate-100 text-slate-600">View only</span>@endcannot
                </div>
                <div class="grid gap-4 p-5 md:grid-cols-2">
                    <x-field name="legal_name" label="Legal name" :value="$company->legal_name" required help="Exactly as on the trade licence." />
                    <x-field name="trade_licence_no" label="Trade licence no." :value="$company->trade_licence_no" />
                    <x-field name="trn" label="TRN" :value="$company->trn" inputmode="numeric" maxlength="15" help="15 digits." />
                    <x-field name="email" label="Contact email" type="email" :value="$company->email" />
                    <x-field name="phone" label="Contact phone" :value="$company->phone" />
                    <x-field name="trade_licence_authority" label="Licensing authority" :value="$company->trade_licence_authority" help="For e-invoicing, e.g. Dubai Department of Economy and Tourism." />
                    <x-field name="address_street" label="Street and building (e-invoicing)" :value="$company->address_street" />
                    <x-field name="address_city" label="City (e-invoicing)" :value="$company->address_city ?? 'Dubai'" />
                    <div>
                        <label class="label" for="emirate">Emirate (e-invoicing)</label>
                        <select class="input" id="emirate" name="emirate">
                            @foreach (\App\Services\EInvoicing\PintAe::EMIRATES as $code => $name)<option value="{{ $code }}" @selected(old('emirate', $company->emirate ?? 'DXB') === $code)>{{ $name }}</option>@endforeach
                        </select>
                    </div>
                    <div class="md:col-span-2">
                        <label class="label" for="address">Registered address</label>
                        <textarea class="input" id="address" name="address" rows="2">{{ old('address', $company->address) }}</textarea>
                        @error('address')<p class="error">{{ $message }}</p>@enderror
                    </div>
                </div>
            </div>

            <div class="card">
                <div class="card-header"><h2 class="card-title">Bank details</h2></div>
                <div class="grid gap-4 p-5 md:grid-cols-2">
                    <x-field name="bank_account_name" label="Account name" :value="$company->bank_account_name" />
                    <x-field name="bank_name" label="Bank" :value="$company->bank_name" />
                    <x-field name="bank_iban" label="IBAN" :value="$company->bank_iban" />
                    <x-field name="bank_swift" label="SWIFT / BIC" :value="$company->bank_swift" />
                </div>
            </div>

            <div class="card p-5">
                <label class="label" for="invoice_footer">Invoice footer text</label>
                <textarea class="input" id="invoice_footer" name="invoice_footer" rows="3">{{ old('invoice_footer', $company->invoice_footer) }}</textarea>
            </div>
        </fieldset>

        @can('manage-company')
            <div class="flex justify-end"><button class="btn btn-primary">Save company profile</button></div>
        @endcan
    </form>
</x-layouts.app>
