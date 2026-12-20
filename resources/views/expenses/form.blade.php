@php
    $lines = old('lines', $expense->exists ? $expense->lines->map(fn ($l) => ['description' => $l->description, 'account' => $l->account->code, 'vat_treatment' => $l->vat_treatment->value, 'net' => $l->net_fcy, 'vat' => $l->vat_treatment->supplierChargesVat() ? $l->vat_fcy : ''])->all() : []);
    $rows = max(5, count($lines) + 2);
@endphp
<x-layouts.app :title="$expense->exists ? 'Edit '.$expense->ref : 'Book company expense'">
    <x-slot:subtitle>Saved as a draft first. Nothing reaches the ledger until you post it, and the supplier's invoice must be attached before posting.</x-slot:subtitle>

    <form method="POST" enctype="multipart/form-data" action="{{ $expense->exists ? route('expenses.update', $expense) : route('expenses.store') }}" class="space-y-6">
        @csrf
        @if ($expense->exists) @method('PUT') @endif

        <div class="card grid gap-4 p-5 sm:grid-cols-2 lg:grid-cols-4">
            <div class="sm:col-span-2">
                <x-select name="supplier_id" label="Supplier" :options="$suppliers->mapWithKeys(fn ($s) => [$s->id => $s->name.($s->trn ? '' : ' (no TRN)').($s->isForeign() ? ' · '.$s->country : '')])->all()" :value="$expense->supplier_id" placeholder="Choose a supplier" required />
                @can('manage-expenses')<p class="help"><a class="text-brand-600 hover:underline" href="{{ route('suppliers.create') }}">Add a new supplier</a></p>@endcan
            </div>
            <x-field name="supplier_invoice_no" label="Supplier invoice no." :value="$expense->supplier_invoice_no" />
            <x-field name="invoice_date" label="Invoice date" type="date" :value="$expense->invoice_date?->format('Y-m-d')" max="{{ $today }}" help="The expense is recorded on this date." />
            <x-field name="received_on" label="Invoice received on" type="date" :value="$expense->received_on?->format('Y-m-d')" max="{{ $today }}" help="If it arrived late. Its input VAT is claimed in the period it was received, or the next one." />
            <x-field name="currency" label="Currency" :value="$expense->currency" maxlength="3" />
            <x-field name="fx_rate" label="AED per unit (if not AED)" :value="$expense->currency === 'AED' ? '' : rtrim(rtrim($expense->fx_rate, '0'), '.')" inputmode="decimal" help="Use the UAE Central Bank rate for the invoice date." />
            <x-select name="cost_centre" label="Cost centre (optional)" :options="array_combine($costCentres, $costCentres)" :value="$expense->cost_centre" placeholder="None" />
            <div>
                <label class="label" for="file">Supplier invoice (PDF or image)</label>
                <input class="input" type="file" id="file" name="file" accept=".pdf,.jpg,.jpeg,.png,.heic">
                @error('file')<p class="error">{{ $message }}</p>@enderror
            </div>
            <x-select name="ct_treatment" label="Corporate tax" :options="$ctTreatments" :value="$expense->ct_treatment ?? 'deductible'" />
            <div class="sm:col-span-2"><x-field name="source_url" label="Bill in Google Drive (link, optional)" :value="$expense->source_url" /></div>
            <div class="sm:col-span-2 lg:col-span-4"><x-field name="notes" label="Notes" :value="$expense->notes" /></div>
        </div>

        <fieldset class="card overflow-x-auto">
            <legend class="sr-only">Lines</legend>
            <div class="card-header"><h2 class="card-title">Lines</h2><span class="text-xs text-slate-500">Amounts in the invoice currency. Leave VAT empty to use 5%. Empty rows are ignored.</span></div>
            <table class="table">
                <thead><tr><th>Description</th><th>Category</th><th>VAT treatment</th><th class="text-right">Net</th><th class="text-right">VAT</th></tr></thead>
                <tbody>
                @for ($i = 0; $i < $rows; $i++)
                    <tr>
                        <td><input class="input" name="lines[{{ $i }}][description]" value="{{ $lines[$i]['description'] ?? '' }}" aria-label="Line {{ $i + 1 }} description"></td>
                        <td>
                            <select class="input" name="lines[{{ $i }}][account]" aria-label="Line {{ $i + 1 }} category">
                                <option value=""></option>
                                @foreach ($accounts as $account)<option value="{{ $account->code }}" @selected(($lines[$i]['account'] ?? '') === $account->code)>{{ $account->name }}</option>@endforeach
                            </select>
                        </td>
                        <td>
                            <select class="input" name="lines[{{ $i }}][vat_treatment]" aria-label="Line {{ $i + 1 }} VAT treatment">
                                @foreach ($treatments as $treatment)<option value="{{ $treatment->value }}" @selected(($lines[$i]['vat_treatment'] ?? 'standard_recoverable') === $treatment->value)>{{ $treatment->label() }}</option>@endforeach
                            </select>
                        </td>
                        <td><input class="input text-right tabular-nums" inputmode="decimal" name="lines[{{ $i }}][net]" value="{{ $lines[$i]['net'] ?? '' }}" aria-label="Line {{ $i + 1 }} net amount"></td>
                        <td><input class="input text-right tabular-nums" inputmode="decimal" name="lines[{{ $i }}][vat]" value="{{ $lines[$i]['vat'] ?? '' }}" aria-label="Line {{ $i + 1 }} VAT"></td>
                    </tr>
                @endfor
                </tbody>
            </table>
        </fieldset>

        <div class="flex gap-2">
            <button class="btn btn-primary">Save draft</button>
            <a class="btn btn-secondary" href="{{ $expense->exists ? route('expenses.show', $expense) : route('expenses.index') }}">Cancel</a>
        </div>
    </form>
</x-layouts.app>
