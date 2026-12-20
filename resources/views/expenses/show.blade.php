@php use App\Support\Money; $fx = $expense->currency !== 'AED'; @endphp
<x-layouts.app :title="$expense->ref.' · '.$expense->supplier->name">
    <x-slot:subtitle>Supplier invoice {{ $expense->supplier_invoice_no ?? 'not entered yet' }}{{ $expense->invoice_date ? ', dated '.$expense->invoice_date->format('d M Y') : '' }}.</x-slot:subtitle>
    <x-slot:actions>
        <a class="btn btn-secondary" href="{{ route('expenses.index') }}">All expenses</a>
        @can('manage-expenses')
            @if ($expense->status === 'draft')<a class="btn btn-secondary" href="{{ route('expenses.edit', $expense) }}">Edit draft</a>@endif
        @endcan
    </x-slot:actions>

    <div class="grid gap-4 lg:grid-cols-3">
        <div class="card p-5 lg:col-span-2">
            <dl class="grid grid-cols-[10rem_1fr] gap-x-4 gap-y-2 text-sm">
                <dt class="text-slate-500">Status</dt><dd><x-expense-status :expense="$expense" /></dd>
                @if ($expense->register_no)<dt class="text-slate-500">Register no</dt><dd class="font-mono text-xs">{{ $expense->register_no }} · recorded {{ $expense->registered_at?->timezone(config('gala.timezone'))->format('d M Y H:i') }}</dd>@endif
                @if ($expense->received_on)<dt class="text-slate-500">Invoice received</dt><dd>{{ $expense->received_on->format('d M Y') }}</dd>@endif
                @if ($expense->source_url)<dt class="text-slate-500">Bill on file</dt><dd><a class="text-brand-600 hover:underline" href="{{ $expense->source_url }}" target="_blank" rel="noopener">Open in Google Drive</a></dd>@endif
                <dt class="text-slate-500">Corporate tax</dt><dd>{{ $ctTreatments[$expense->ct_treatment] ?? $expense->ct_treatment }}</dd>
                <dt class="text-slate-500">Supplier</dt><dd>{{ $expense->supplier->name }} · {{ $expense->supplier->country === 'AE' ? 'UAE, '.$expense->supplier->emirate : $expense->supplier->country }}</dd>
                <dt class="text-slate-500">Supplier TRN</dt><dd class="font-mono text-xs">{{ $expense->supplier->trn ?? 'None on file' }}</dd>
                @if ($fx)<dt class="text-slate-500">Currency</dt><dd>{{ $expense->currency }} at {{ rtrim(rtrim($expense->fx_rate, '0'), '.') }} AED</dd>@endif
                @if ($expense->cost_centre)<dt class="text-slate-500">Cost centre</dt><dd>{{ $expense->cost_centre }}</dd>@endif
                @if ($expense->posted_on)<dt class="text-slate-500">Posted</dt><dd>{{ $expense->posted_on->format('d M Y') }} by {{ $expense->postedBy?->name ?? 'system' }} · <a class="text-brand-600 hover:underline" href="{{ route('ledger.entry', $expense->journal_entry_id) }}">{{ $expense->journalEntry->ref }}</a>
                    @if ($expense->posted_on->format('Y-m-d') !== $expense->invoice_date->format('Y-m-d'))<div class="text-xs text-slate-500">The invoice month was already locked, so it was posted on the day it was entered.</div>@endif</dd>@endif
                @if ($expense->isPaid())<dt class="text-slate-500">Paid</dt><dd>{{ $expense->paid_on->format('d M Y') }} · {{ $expense->payment_reference }} · <a class="text-brand-600 hover:underline" href="{{ route('ledger.entry', $expense->payment_entry_id) }}">{{ $expense->paymentEntry->ref }}</a></dd>@endif
                @if ($expense->reversal_reason)<dt class="text-slate-500">Reversed because</dt><dd>{{ $expense->reversal_reason }}</dd>@endif
                @if ($expense->notes)<dt class="text-slate-500">Notes</dt><dd>{{ $expense->notes }}</dd>@endif
            </dl>
        </div>
        <div class="card p-5 text-sm">
            <div class="flex justify-between"><span class="text-slate-500">Net</span><span class="tabular-nums">{{ Money::format($expense->net) }}</span></div>
            <div class="mt-1 flex justify-between"><span class="text-slate-500">VAT charged by supplier</span><span class="tabular-nums">{{ Money::format($expense->vat) }}</span></div>
            <div class="mt-2 flex justify-between border-t border-slate-200 pt-2 text-base font-semibold"><span>Payable (AED)</span><span class="tabular-nums">{{ Money::format($expense->gross) }}</span></div>
        </div>
    </div>


    @if ($claim && $claim['recoverable'] > 0)
        @php $tones = ['green' => 'bg-emerald-100 text-emerald-800', 'amber' => 'bg-amber-100 text-amber-800', 'red' => 'bg-red-100 text-red-800', 'slate' => 'bg-slate-100 text-slate-700']; @endphp
        <div class="card space-y-3 p-5 text-sm">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <h2 class="card-title">Input VAT claim</h2>
                <span class="badge {{ $tones[$claim['status']['tone']] }}">{{ $claim['status']['label'] }}</span>
            </div>
            <p class="text-slate-600">Recoverable VAT {{ Money::format(Money::decimal($claim['recoverable'])) }}. The claim window opens in {{ $claim['eligible_from'] ?? '—' }} (the later of the invoice date and the day it was received) and, by the FTA rule, also covers the next period.
                @if ($expense->vat_claim_note)<br>Note: {{ $expense->vat_claim_note }}@endif</p>
            @if ($claim['unpaid_too_long'])<p class="text-red-700">The supplier is still unpaid more than six months after the invoice date. Unless it is paid, this input VAT must be repaid to the FTA.</p>@endif
            @if ($claim['locked'])
                <p class="text-slate-600">The {{ $expense->vat_claim_period }} return is filed{{ $expense->vatClaimReturn?->fta_reference ? ' (FTA reference '.$expense->vatClaimReturn->fta_reference.')' : '' }}. This claim is locked and cannot be claimed again.</p>
            @elseif ($expense->status === 'posted')
                @can('manage-expenses')
                    <form method="POST" action="{{ route('expenses.vat-claim', $expense) }}" class="flex flex-wrap items-end gap-3">@csrf
                        <div class="w-80">
                            <label class="label" for="target">Claim in</label>
                            <select class="input" id="target" name="target">
                                @foreach ($claim['options'] as $p => $basis)<option value="{{ $p }}" @selected($expense->vat_claim_period === $p)>{{ $p }} · {{ \App\Services\Vat\InputVatClaims::BASES[$basis] }}</option>@endforeach
                                <option value="voluntary_disclosure" @selected($expense->vat_claim_basis === 'voluntary_disclosure')>Not here: needs a voluntary disclosure</option>
                                <option value="claimed_outside" @selected($expense->vat_claim_basis === 'claimed_outside')>Already claimed in a return filed outside this system</option>
                            </select>
                        </div>
                        <div class="w-72"><x-field name="note" label="Note (needed unless claimed in its window)" :value="$expense->vat_claim_note" /></div>
                        <button class="btn btn-secondary">Save claim</button>
                    </form>
                @endcan
            @endif
            @if ($claim['moves']->isNotEmpty())
                <p class="text-xs text-slate-500">Claim entries: @foreach ($claim['moves'] as $m)<a class="text-brand-600 hover:underline" href="{{ route('ledger.entry', $m->id) }}">{{ $m->ref }}</a> ({{ $m->entry_date->format('d M Y') }})@if (! $loop->last), @endif @endforeach</p>
            @endif
        </div>
    @endif

    @if ($expense->register_no)
        @can('manage-expenses')
            <form method="POST" action="{{ route('expenses.register-details', $expense) }}" class="card flex flex-wrap items-end gap-3 p-5">@csrf
                <div class="w-80"><x-select name="ct_treatment" label="Corporate tax" :options="$ctTreatments" :value="$expense->ct_treatment" /></div>
                <div class="min-w-72 flex-1"><x-field name="source_url" label="Bill in Google Drive (link)" :value="$expense->source_url" /></div>
                <button class="btn btn-secondary">Save</button>
            </form>
        @endcan
    @endif

    <div class="card overflow-x-auto">
        <div class="card-header"><h2 class="card-title">Lines</h2></div>
        <table class="table">
            <thead><tr><th>Description</th><th>Category</th><th>VAT treatment</th><th>Tax code</th>@if ($fx)<th class="text-right">Net {{ $expense->currency }}</th>@endif<th class="text-right">Net AED</th><th class="text-right">VAT AED</th></tr></thead>
            <tbody>
            @foreach ($expense->lines as $line)
                <tr>
                    <td>{{ $line->description }}</td>
                    <td>{{ $line->account->name }}</td>
                    <td>{{ $line->vat_treatment->label() }}@if ($line->vat_treatment->selfAccounted())<div class="text-xs text-slate-500">Gala accounts for this VAT itself: it is both output and input VAT, and is not paid to the supplier.</div>@endif</td>
                    <td class="font-mono text-xs">{{ $line->tax_code }}</td>
                    @if ($fx)<td class="text-right tabular-nums">{{ Money::format($line->net_fcy) }}</td>@endif
                    <td class="text-right tabular-nums">{{ Money::format($line->net) }}</td>
                    <td class="text-right tabular-nums">{{ Money::format($line->vat) }}</td>
                </tr>
            @endforeach
            </tbody>
        </table>
    </div>

    <div class="card overflow-x-auto">
        <div class="card-header"><h2 class="card-title">Supplier invoice</h2></div>
        <ul class="divide-y divide-slate-100 text-sm">
            @forelse ($expense->attachments->whereNull('archived_at') as $attachment)
                <li class="flex justify-between px-4 py-3"><a class="font-medium text-brand-600 hover:underline" href="{{ route('attachments.download', $attachment) }}">{{ $attachment->original_name }}</a><span class="text-xs text-slate-500">{{ number_format($attachment->size / 1024, 0) }} KB · {{ $attachment->uploader?->name }}</span></li>
            @empty
                <li class="px-4 py-3 text-amber-800">No invoice attached yet. It is required before posting.</li>
            @endforelse
        </ul>
        @can('manage-expenses')
            <form method="POST" enctype="multipart/form-data" action="{{ route('expenses.attach', $expense) }}" class="flex flex-wrap items-end gap-3 border-t border-slate-100 px-4 py-3">@csrf
                <div><label class="label" for="file">Attach a file</label><input class="input" type="file" id="file" name="file" accept=".pdf,.jpg,.jpeg,.png,.heic" required></div>
                <button class="btn btn-secondary">Attach</button>
            </form>
        @endcan
    </div>

    @can('manage-expenses')
        @if ($expense->status === 'draft')
            <div class="card flex flex-wrap items-center justify-between gap-3 p-5">
                <p class="text-sm text-slate-600">Posting records the expense and its VAT in the ledger. After that it cannot be edited, only reversed.</p>
                <div class="flex gap-2">
                    <form method="POST" action="{{ route('expenses.destroy', $expense) }}">@csrf @method('DELETE')<button class="btn btn-secondary">Discard draft</button></form>
                    <form method="POST" action="{{ route('expenses.post', $expense) }}">@csrf<button class="btn btn-primary">Post expense</button></form>
                </div>
            </div>
        @elseif ($expense->status === 'posted')
            <div class="grid gap-4 lg:grid-cols-2">
                @unless ($expense->isPaid())
                    <form method="POST" action="{{ route('expenses.pay', $expense) }}" class="card space-y-3 p-5">@csrf
                        <h2 class="card-title">Record payment to the supplier</h2>
                        <p class="text-sm text-slate-600">The payment itself is made in the bank. This records it.</p>
                        <div class="grid gap-3 sm:grid-cols-2">
                            <x-field name="date" label="Paid on" type="date" :value="\App\Support\Dubai::today()->toDateString()" required />
                            <x-field name="reference" label="Bank reference" required />
                        </div>
                        <button class="btn btn-primary">Mark as paid</button>
                    </form>
                @endunless
                <form method="POST" action="{{ route('expenses.reverse', $expense) }}" class="card space-y-3 p-5">@csrf
                    <h2 class="card-title">Reverse this expense</h2>
                    <p class="text-sm text-slate-600">Posts opposite entries dated today. The original stays on record.</p>
                    <x-field name="reason" label="Reason" required />
                    <button class="btn btn-secondary">Reverse</button>
                </form>
            </div>
        @endif
    @endcan
</x-layouts.app>
