@php
    use App\Support\Money;
    use App\Services\Vat\VatReturnBuilder as V;
    $stateBadge = [
        'confirmed' => ['bg-emerald-100 text-emerald-800', 'Confirmed'],
        'changed' => ['bg-red-100 text-red-800', 'Changed since confirmed'],
        'open' => ['bg-amber-100 text-amber-800', 'To confirm'],
        'nil' => ['bg-slate-100 text-slate-600', 'Nil'],
    ];
    $sources = function (array $c) {
        $parts = [];
        foreach (['tax_invoices' => 'tax invoice', 'credit_notes' => 'credit note', 'expenses' => 'expense', 'reversals' => 'expense reversal'] as $key => $word) {
            if ($c[$key] > 0) { $parts[] = $c[$key].' '.$word.($c[$key] === 1 ? '' : 's'); }
        }
        return $parts ? implode(' · ', $parts) : 'No source lines';
    };
    $editable = ! $record->isFiled() && $canFile;
@endphp

<div class="card overflow-x-auto" id="accountant-review">
    <div class="card-header">
        <h2 class="card-title">Accountant review</h2>
        <span class="text-xs text-slate-500">Each box of the VAT201 form, what is in it and where it comes from. Tick a box once you have checked its lines; a box that changes afterwards must be confirmed again.</span>
    </div>

    <div class="border-b border-slate-100 px-4 py-3 text-sm text-slate-700">
        <strong>Pro formas are not on the return.</strong> A pro forma is not a tax invoice, so it creates no VAT until its tax invoice is issued; VAT follows the tax invoice date.
        @if ($proFormas['count'] > 0)
            {{ $proFormas['count'] }} {{ $landlord ? 'guest' : 'management-fee' }} pro forma(s) for supplies in this period are still open: net {{ Money::format($proFormas['net']) }}, VAT {{ Money::format($proFormas['vat']) }}.
            They reach the return of the period in which they are converted. <a class="text-brand-600 hover:underline" href="{{ $proFormas['url'] }}">See the pro formas</a>.
        @else
            None are open for supplies in this period.
        @endif
        @if ($questionsUrl)
            <div class="mt-2">Open tax treatment questions for the accountant: <a class="text-brand-600 hover:underline" href="{{ $questionsUrl }}">Accountant questions</a>.</div>
        @endif
    </div>

    <form method="POST" action="{{ route('vat.returns.confirm', $record) }}">@csrf
        <table class="table">
            <thead><tr>
                @if ($editable)<th class="w-10"><span class="sr-only">Tick</span></th>@endif
                <th class="w-12">Box</th><th>Description and what goes here</th>
                <th class="text-right">Amount</th><th class="text-right">VAT</th><th class="text-right">Adjustment</th>
                <th>Built from</th><th>Status</th>@if ($editable)<th>Note</th>@endif
            </tr></thead>
            <tbody>
            @foreach ($review as $box => $row)
                @php [$cls, $text] = $stateBadge[$row['state']]; $has = fn ($f) => in_array($f, $row['fields'], true); @endphp
                <tr @class(['text-slate-400' => $row['state'] === 'nil'])>
                    @if ($editable)<td><input type="checkbox" name="boxes[]" value="{{ $box }}" aria-label="Confirm Box {{ $box }}" @checked($row['state'] === 'open' || $row['state'] === 'changed')></td>@endif
                    <td class="font-mono text-xs">{{ $box }}</td>
                    <td class="max-w-md">{{ $row['label'] }}<div class="text-xs text-slate-500">{{ $row['guidance'] }}</div></td>
                    <td class="text-right tabular-nums">{{ $has('amount') ? Money::format($row['amount']) : '—' }}</td>
                    <td class="text-right tabular-nums">{{ $has('vat') ? Money::format($row['vat']) : '—' }}</td>
                    <td class="text-right tabular-nums">{{ $has('adjustment') ? Money::format($row['adjustment']) : '—' }}</td>
                    <td class="text-xs">
                        @if (array_sum($row['composition']) > 0)
                            <a class="text-brand-600 hover:underline" href="{{ $landlord ? route('vat.landlord.box', [$landlord, $r['period'], $box]) : route('vat.gala.box', [$r['period'], $box]) }}">{{ $sources($row['composition']) }}</a>
                        @else {{ $sources($row['composition']) }} @endif
                    </td>
                    <td class="text-xs">
                        <span class="badge {{ $cls }}">{{ $text }}</span>
                        @if ($row['confirmation'])
                            <div class="mt-1 text-slate-500">{{ $row['confirmation']->confirmedBy?->name }} · @dubai($row['confirmation']->confirmed_at)</div>
                            @if ($row['confirmation']->note)<div class="mt-1 text-slate-700">“{{ $row['confirmation']->note }}”</div>@endif
                        @endif
                    </td>
                    @if ($editable)<td><input class="input w-48 text-xs" name="box_notes[{{ $box }}]" placeholder="Note (optional)" aria-label="Note on Box {{ $box }}"></td>@endif
                </tr>
            @endforeach
            <tr class="font-semibold"><td @if ($editable) colspan="2" @endif class="font-mono text-xs">12–14</td><td>Net VAT due: due {{ Money::format($r['totals']['12']['vat']) }} − recoverable {{ Money::format($r['totals']['13']['vat']) }}</td><td></td><td class="text-right tabular-nums">{{ Money::format($r['totals']['14']['vat']) }}</td><td colspan="{{ $editable ? 4 : 3 }}" class="text-xs font-normal text-slate-500">Calculated from the boxes above.</td></tr>
            </tbody>
        </table>
        @can('manage-vat')
            @if ($editable)
                <div class="border-t border-slate-100 px-4 py-3"><button class="btn btn-primary">Confirm ticked boxes</button></div>
            @endif
        @endcan
    </form>
</div>

<div class="card" id="accountant-notes">
    <div class="card-header"><h2 class="card-title">Accountant notes</h2><span class="text-xs text-slate-500">Kept with the return, never edited. Notes can be added after filing.</span></div>
    <div class="divide-y divide-slate-100">
        @forelse ($notes as $note)
            <div class="px-4 py-3 text-sm">
                <div class="text-xs text-slate-500">{{ $note->user?->name }} · @dubai($note->created_at)@if ($note->box) · Box {{ $note->box }}@endif</div>
                <div class="mt-1 whitespace-pre-line text-slate-800">{{ $note->body }}</div>
            </div>
        @empty
            <p class="px-4 py-3 text-sm text-slate-500">No notes yet.</p>
        @endforelse
    </div>
    @can('manage-vat')
        <form method="POST" action="{{ route('vat.returns.notes', $record) }}" class="grid gap-3 border-t border-slate-100 p-4 lg:grid-cols-6">@csrf
            <div><x-select name="box" label="About" :options="['' => 'The whole return'] + collect(array_keys(V::FORM_FIELDS))->mapWithKeys(fn ($b) => [(string) $b => 'Box '.$b])->all() + ['14' => 'Box 14']" /></div>
            <div class="lg:col-span-4"><label class="label" for="note_body">Note</label><textarea class="input" id="note_body" name="body" rows="2" required>{{ old('body') }}</textarea></div>
            <div class="flex items-end"><button class="btn btn-secondary">Add note</button></div>
        </form>
    @endcan
</div>
