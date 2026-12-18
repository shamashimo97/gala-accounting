@php
    use App\Support\Money;
    use App\Models\VatReturn;
    use App\Models\VatAdjustment;
    use App\Services\Vat\VatReturnBuilder as V;
    $due = \Carbon\CarbonImmutable::parse($r['due']);
    $who = $landlord ? $landlord->legal_name : 'Gala Guests Vacation Homes';
    $page = fn (string $period) => $landlord ? route('vat.landlord', [$landlord, $period]) : route('vat.gala', $period);
    $boxUrl = fn (string $box) => $landlord ? route('vat.landlord.box', [$landlord, $r['period'], $box]) : route('vat.gala.box', [$r['period'], $box]);
    $exportUrl = fn (?string $format = null) => $landlord ? route('vat.landlord.export', array_filter([$landlord, $r['period'], 'format' => $format])) : route('vat.gala.export', array_filter([$r['period'], 'format' => $format]));
    $advance = fn (string $action) => route('vat.returns.advance', [$record, $action]);
    $badge = ['draft' => 'bg-slate-100 text-slate-700', 'reviewed' => 'bg-sky-100 text-sky-800', 'ready_to_file' => 'bg-amber-100 text-amber-800', 'filed' => 'bg-emerald-100 text-emerald-800', 'paid' => 'bg-emerald-100 text-emerald-800'][$record->status];
    $payable = Money::fils($r['totals']['14']['vat']);
@endphp
<x-layouts.app :title="'VAT return '.$r['period'].($landlord ? ' · '.$landlord->code : '')">
    <x-slot:subtitle>{{ $who }}@if ($r['taxable_person']['trn']) · TRN {{ $r['taxable_person']['trn'] }}@endif · {{ $r['label'] }} · return and payment due by {{ $due->format('d M Y') }}. Laid out like the FTA's VAT201 form.</x-slot:subtitle>
    <x-slot:actions>
        <a class="btn btn-secondary" href="{{ route('vat.index') }}">VAT overview</a>
        <a class="btn btn-secondary" href="{{ $page($previous) }}">{{ $previous }}</a>
        @if ($r['period'] !== $current)<a class="btn btn-secondary" href="{{ $page($next) }}">{{ $next }}</a>@endif
        @can('manage-vat')@if ($canFile && (! $landlord || $landlord->vat_registered))<a class="btn btn-secondary" href="{{ $landlord ? route('vat.landlord.file', [$landlord, $r['period']]) : route('vat.gala.file', $r['period']) }}">EmaraTax copy sheet</a>@endif @endcan
        <a class="btn btn-secondary" href="{{ $exportUrl() }}">CSV</a>
        <a class="btn btn-secondary" href="{{ $exportUrl('json') }}">JSON</a>
    </x-slot:actions>

    @if ($errors->any())
        <div class="rounded-2xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800" role="alert">
            <ul class="list-disc space-y-1 pl-5">@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
        </div>
    @endif

    @if ($landlord && ! $landlord->vat_registered)
        <div class="rounded-2xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900" role="alert">This landlord is not VAT-registered, so there is no return to file. Guest invoices in this landlord's name carry no VAT.</div>
    @endif

    @if ($changedSinceFiling)
        <div class="rounded-2xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800" role="alert">The figures below no longer equal what was filed on {{ $record->filed_on->format('d M Y') }}. Something changed in a filed period. Find out what, and correct it through the next return or a voluntary disclosure.</div>
    @elseif ($changedSinceReady)
        <div class="rounded-2xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900" role="alert">The figures changed after this return was marked ready to file. Send it back to draft and review it again before filing.</div>
    @elseif ($r['ok'])
        <div class="rounded-2xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800">Every figure ties to the ledger.@unless ($ended) The period has not ended, so these figures can still change.@endunless</div>
    @else
        <div class="rounded-2xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800" role="alert">This return does not tie to the ledger. It is not ready to file. See the tie-out below.</div>
    @endif

    @foreach ($r['warnings'] as $warning)
        <div class="rounded-2xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900" role="alert">
            <strong>{{ $warning['channel'] }} host commissions of {{ Money::format($warning['amount']) }}</strong> in this period are on no VAT return. {{ $warning['message'] }}
        </div>
    @endforeach

    {{-- Status and next step --}}
    <div class="card p-5">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div class="flex items-center gap-3">
                <h2 class="card-title">Filing</h2>
                <span class="badge {{ $badge }}">{{ $record->statusLabel() }}</span>
            </div>
            <ol class="flex flex-wrap gap-x-6 gap-y-1 text-xs text-slate-500">
                @foreach ([['Reviewed', $record->reviewed_at, $record->reviewedBy], ['Ready to file', $record->ready_at, $record->readyBy], ['Filed', $record->filed_at, $record->filedBy], ['Paid', $record->paid_at, $record->paidBy]] as [$step, $at, $by])
                    <li>{{ $step }}: @if ($at)<span class="text-slate-800">@dubai($at) · {{ $by?->name }}</span>@else — @endif</li>
                @endforeach
            </ol>
        </div>

        @if ($record->reviewed_at)
            <p class="mt-3 text-sm text-slate-700">Signed off by <strong>{{ $record->reviewedBy?->name }}</strong> on @dubai($record->reviewed_at).@if ($record->review_note) <span class="text-slate-600">“{{ $record->review_note }}”</span>@endif</p>
        @endif

        @if ($record->isFiled())
            <dl class="mt-4 grid gap-x-8 gap-y-2 text-sm sm:grid-cols-2 lg:grid-cols-4">
                <div><dt class="text-slate-500">FTA reference</dt><dd class="font-mono">{{ $record->fta_reference }}</dd></div>
                <div><dt class="text-slate-500">Filed on</dt><dd>{{ $record->filed_on->format('d M Y') }}</dd></div>
                <div><dt class="text-slate-500">Box 14 as filed</dt><dd class="tabular-nums">{{ Money::format($record->payable) }}@if ($record->refund_requested) · refund requested @endif</dd></div>
                <div><dt class="text-slate-500">Paid</dt><dd>@if ($record->paid_on){{ Money::format($record->paid_amount) }} on {{ $record->paid_on->format('d M Y') }} · <span class="font-mono">{{ $record->payment_reference }}</span>@elseif (Money::fils($record->payable) <= 0) Nothing to pay @else Not yet @endif</dd></div>
            </dl>
            <div class="mt-4 flex flex-wrap gap-2 text-sm">
                <a class="btn btn-secondary" href="{{ route('vat.returns.download', [$record, 'pdf']) }}">VAT201 as filed (PDF)</a>
                <a class="btn btn-secondary" href="{{ route('vat.returns.download', [$record, 'json']) }}">vat201.json</a>
                <a class="btn btn-secondary" href="{{ route('vat.returns.download', [$record, 'acknowledgment']) }}">FTA acknowledgment</a>
                @if ($record->closingEntry)<a class="btn btn-secondary" href="{{ route('ledger.entry', $record->closingEntry) }}">Closing journal {{ $record->closingEntry->ref }}</a>@endif
                @if ($record->paymentEntry)<a class="btn btn-secondary" href="{{ route('ledger.entry', $record->paymentEntry) }}">Payment journal {{ $record->paymentEntry->ref }}</a>@endif
            </div>
            <p class="help mt-3">The months of this period are locked. A filed return is not edited: a later error is corrected through the next return's adjustment column, or through a voluntary disclosure when the FTA's rules require one.</p>
        @endif

        @can('manage-vat')
            @if ($landlord && $landlord->vat_registered)
                <div class="mt-4 flex flex-wrap items-end gap-3">
                    <a class="btn btn-secondary" href="{{ route('vat.landlord.pack', [$landlord, $r['period']]) }}">Download VAT pack (ZIP)</a>
                    <form method="POST" action="{{ route('vat.landlord.pack.send', [$landlord, $r['period']]) }}" class="flex flex-wrap items-end gap-2"
                          onsubmit="return confirm('Email the VAT pack for {{ $r['period'] }}?')">@csrf
                        <div class="w-72"><x-field name="to" type="email" label="Send to" :placeholder="$landlord->email ?: 'No email on file'" help="Leave empty to use the landlord's email on file." /></div>
                        <button class="btn btn-secondary">Email VAT pack</button>
                    </form>
                </div>
            @endif

            @if (! $canFile)
                <p class="mt-4 text-sm text-slate-600">Gala Guests does not file this landlord's return. The landlord or their accountant files it from the VAT pack.</p>
            @elseif ($record->status === VatReturn::DRAFT)
                @php $open = collect($review)->filter(fn ($row) => $row['required'] && $row['state'] !== 'confirmed')->keys(); @endphp
                <form method="POST" action="{{ $advance('review') }}" class="mt-4 space-y-3">@csrf
                    <p class="text-sm text-slate-700"><strong>Accountant sign-off.</strong>
                        @if ($open->isEmpty()) Every box with a figure is confirmed against the current figures. @else Confirm {{ $open->count() === 1 ? 'Box' : 'Boxes' }} {{ $open->implode(', ') }} in <a class="text-brand-600 hover:underline" href="#accountant-review">Accountant review</a> first. @endif</p>
                    <textarea class="input" name="review_note" rows="2" placeholder="Sign-off note (optional): anything the owner should know before filing">{{ old('review_note') }}</textarea>
                    <label class="flex items-start gap-2 text-sm"><input type="checkbox" name="declaration" value="1" class="mt-1" required>
                        <span>I have checked each box against the tax invoices, credit notes, expenses and adjustments behind it, and the figures are correct and complete for {{ $r['label'] }} to the best of my knowledge.</span></label>
                    <button class="btn btn-primary" @disabled($open->isNotEmpty())>Sign off as accountant</button>
                </form>
            @elseif ($record->status === VatReturn::REVIEWED)
                <div class="mt-4 flex flex-wrap items-center gap-3">
                    <form method="POST" action="{{ $advance('ready') }}">@csrf<button class="btn btn-primary" @disabled(! $r['ok'] || ! $ended)>Mark ready to file</button></form>
                    <form method="POST" action="{{ $advance('reopen') }}">@csrf<button class="btn btn-secondary">Back to draft</button></form>
                    <span class="text-sm text-slate-600">@if (! $ended) The period ends on {{ \Carbon\CarbonImmutable::parse($r['to'])->format('d M Y') }}. @elseif (! $r['ok']) The tie-out has to pass first. @else The tie-out passes. @endif</span>
                </div>
            @elseif ($record->status === VatReturn::READY)
                <div class="mt-4 grid gap-6 lg:grid-cols-2">
                    <div class="space-y-3 text-sm text-slate-700">
                        <p><strong>1.</strong> File it on EmaraTax yourself. Nothing is sent to the FTA from this system.</p>
                        <a class="btn btn-primary" href="{{ $landlord ? route('vat.landlord.file', [$landlord, $r['period']]) : route('vat.gala.file', $r['period']) }}">Open the EmaraTax filing sheet</a>
                        <p><strong>2.</strong> Then record the filing here with the FTA's reference and acknowledgment.</p>
                        <form method="POST" action="{{ $advance('reopen') }}">@csrf<button class="btn btn-secondary">Back to draft</button></form>
                    </div>
                    <form method="POST" enctype="multipart/form-data" action="{{ $advance('filed') }}" class="space-y-3"
                          onsubmit="return confirm('Record {{ $r['period'] }} as filed? This locks the months of the period and cannot be undone here.')">@csrf
                        <div class="grid gap-3 sm:grid-cols-2">
                            <x-field name="fta_reference" label="FTA submission reference" required />
                            <x-field name="filed_on" type="date" label="Filed on" :value="\App\Support\Dubai::today()->toDateString()" required />
                        </div>
                        <div>
                            <label class="label" for="acknowledgment">FTA acknowledgment (PDF)</label>
                            <input class="input" type="file" id="acknowledgment" name="acknowledgment" accept=".pdf" required>
                        </div>
                        @if ($payable < 0)
                            <label class="flex items-center gap-2 text-sm"><input type="hidden" name="refund_requested" value="0"><input type="checkbox" name="refund_requested" value="1"> A refund was requested (Box 15). Otherwise the excess is carried forward.</label>
                        @endif
                        <button class="btn btn-primary">Record as filed and lock the period</button>
                    </form>
                </div>
            @elseif ($record->status === VatReturn::FILED && Money::fils($record->payable) > 0)
                <form method="POST" enctype="multipart/form-data" action="{{ $advance('paid') }}" class="mt-4 grid items-end gap-3 sm:grid-cols-2 lg:grid-cols-5">@csrf
                    <x-field name="amount" label="Amount paid (AED)" :value="$record->payable" inputmode="decimal" required />
                    <x-field name="paid_on" type="date" label="Paid on" :value="\App\Support\Dubai::today()->toDateString()" required />
                    <x-field name="payment_reference" label="Payment reference" required />
                    <div><label class="label" for="proof">Proof of payment</label><input class="input" type="file" id="proof" name="proof"></div>
                    <button class="btn btn-primary">Record payment</button>
                </form>
                <p class="help mt-2">Payment is made by a person through the bank or the FTA portal. This only records that it was done.</p>
            @endif
        @endcan
    </div>

    <div class="card overflow-x-auto">
        <div class="card-header"><h2 class="card-title">VAT on sales and all other outputs</h2></div>
        <table class="table">
            <thead><tr><th class="w-12">Box</th><th>Description</th><th class="text-right">Amount (AED)</th><th class="text-right">VAT amount (AED)</th><th class="text-right">Adjustment (AED)</th><th class="text-right">Lines</th></tr></thead>
            <tbody>
            @foreach (V::OUTPUT_BOXES as $box)
                @php $b = $r['boxes'][$box]; @endphp
                <tr @class(['text-slate-400' => $b['count'] === 0 && Money::fils($b['adjustment']) === 0])>
                    <td class="font-mono text-xs">{{ $box }}</td><td>{{ $b['label'] }}</td>
                    <td class="text-right tabular-nums">{{ Money::format($b['amount']) }}</td><td class="text-right tabular-nums">{{ Money::format($b['vat']) }}</td>
                    <td class="text-right tabular-nums">{{ Money::format($b['adjustment']) }}</td>
                    <td class="text-right">@if ($b['count'])<a class="text-brand-600 hover:underline" href="{{ $boxUrl($box) }}">{{ $b['count'] }}</a>@else 0 @endif</td>
                </tr>
            @endforeach
            <tr class="font-semibold"><td class="font-mono text-xs">8</td><td>Totals</td><td class="text-right tabular-nums">{{ Money::format($r['totals']['8']['amount']) }}</td><td class="text-right tabular-nums">{{ Money::format($r['totals']['8']['vat']) }}</td><td class="text-right tabular-nums">{{ Money::format($r['totals']['8']['adjustment']) }}</td><td></td></tr>
            </tbody>
        </table>
    </div>

    <div class="card overflow-x-auto">
        <div class="card-header"><h2 class="card-title">VAT on expenses and all other inputs</h2></div>
        <table class="table">
            <thead><tr><th class="w-12">Box</th><th>Description</th><th class="text-right">Amount (AED)</th><th class="text-right">Recoverable VAT (AED)</th><th class="text-right">Adjustment (AED)</th><th class="text-right">Lines</th></tr></thead>
            <tbody>
            @foreach (V::INPUT_BOXES as $box)
                @php $b = $r['boxes'][$box]; @endphp
                <tr @class(['text-slate-400' => $b['count'] === 0 && Money::fils($b['adjustment']) === 0])>
                    <td class="font-mono text-xs">{{ $box }}</td><td>{{ $b['label'] }}</td>
                    <td class="text-right tabular-nums">{{ Money::format($b['amount']) }}</td><td class="text-right tabular-nums">{{ Money::format($b['vat']) }}</td>
                    <td class="text-right tabular-nums">{{ Money::format($b['adjustment']) }}</td>
                    <td class="text-right">@if ($b['count'])<a class="text-brand-600 hover:underline" href="{{ $boxUrl($box) }}">{{ $b['count'] }}</a>@else 0 @endif</td>
                </tr>
            @endforeach
            <tr class="font-semibold"><td class="font-mono text-xs">11</td><td>Totals</td><td class="text-right tabular-nums">{{ Money::format($r['totals']['11']['amount']) }}</td><td class="text-right tabular-nums">{{ Money::format($r['totals']['11']['vat']) }}</td><td class="text-right tabular-nums">{{ Money::format($r['totals']['11']['adjustment']) }}</td><td></td></tr>
            </tbody>
        </table>
        @if ($r['not_reported'])
            <p class="border-t border-slate-100 px-4 py-3 text-sm text-slate-600"><a class="text-brand-600 hover:underline" href="{{ $boxUrl('not-reported') }}">{{ count($r['not_reported']) }} line(s)</a> are zero-rated, exempt or out-of-scope and are not reported in a box.</p>
        @endif
    </div>

    <div class="grid gap-4 lg:grid-cols-2">
        <div class="card overflow-x-auto">
            <div class="card-header"><h2 class="card-title">Net VAT due</h2></div>
            <table class="table">
                <tbody>
                @foreach (['12', '13', '14'] as $box)
                    <tr @class(['font-semibold' => $box === '14'])><td class="w-12 font-mono text-xs">{{ $box }}</td><td>{{ $r['totals'][$box]['label'] }}</td><td class="text-right tabular-nums">{{ Money::format($r['totals'][$box]['vat']) }}</td></tr>
                @endforeach
                <tr><td class="font-mono text-xs">15</td><td>Refund requested</td><td class="text-right">{{ $r['refund_requested'] ? 'Yes' : 'No' }}</td></tr>
                <tr><td></td><td>Profit margin scheme used</td><td class="text-right">No</td></tr>
                </tbody>
            </table>
        </div>

        <div class="card overflow-x-auto">
            <div class="card-header"><h2 class="card-title">Tie-out to the ledger</h2></div>
            <table class="table">
                <thead><tr><th>Check</th><th class="text-right">Return</th><th class="text-right">Ledger</th><th></th></tr></thead>
                <tbody>
                @foreach ($r['tie_out'] as $tie)
                    <tr>
                        <td>{{ $tie['label'] }}
                            @foreach (array_slice($tie['problems'], 0, 5) as $problem)<div class="text-xs text-red-700">{{ $problem }}</div>@endforeach
                            @if (count($tie['problems']) > 5)<div class="text-xs text-red-700">and {{ count($tie['problems']) - 5 }} more</div>@endif
                        </td>
                        <td class="text-right tabular-nums">{{ $tie['return'] !== null ? Money::format($tie['return']) : '' }}</td>
                        <td class="text-right tabular-nums">{{ $tie['ledger'] !== null ? Money::format($tie['ledger']) : '' }}</td>
                        <td>@if ($tie['ok'])<span class="badge bg-emerald-100 text-emerald-800">Ties</span>@else<span class="badge bg-red-100 text-red-800">Fails</span>@endif</td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
    </div>

    @include('vat.partials.accountant-review')

    @unless ($landlord)
        <div class="card overflow-x-auto">
            <div class="card-header"><h2 class="card-title">Adjustments</h2><span class="text-xs text-slate-500">Bad-debt relief, apportionment wash-ups and corrections of earlier periods. Each has a note and a supporting file, and posts to the ledger.</span></div>
            <table class="table">
                <thead><tr><th>Box</th><th>Reason</th><th>Note</th><th>Route</th><th>Journal</th><th>File</th><th class="text-right">VAT (AED)</th><th></th></tr></thead>
                <tbody>
                @forelse ($record->adjustments as $adjustment)
                    <tr>
                        <td class="font-mono text-xs">{{ $adjustment->box }}</td>
                        <td>{{ VatAdjustment::REASONS[$adjustment->reason_type] ?? $adjustment->reason_type }}@if ($adjustment->relates_to_period)<div class="text-xs text-slate-500">relates to {{ $adjustment->relates_to_period }}</div>@endif</td>
                        <td class="max-w-md">{{ $adjustment->note }}<div class="text-xs text-slate-500">{{ $adjustment->createdBy?->name }} · @dubai($adjustment->created_at)</div></td>
                        <td>{{ VatAdjustment::ROUTES[$adjustment->correction_route] ?? $adjustment->correction_route }}</td>
                        <td>@if ($adjustment->journalEntry)<a class="text-brand-600 hover:underline" href="{{ route('ledger.entry', $adjustment->journalEntry) }}">{{ $adjustment->journalEntry->ref }}</a>@endif</td>
                        <td class="text-xs">{{ $adjustment->attachments->first()?->original_name }}</td>
                        <td class="text-right tabular-nums">{{ Money::format($adjustment->vat) }}</td>
                        <td class="text-right">
                            @can('manage-vat')
                                @unless ($record->isFiled())
                                    <form method="POST" action="{{ route('vat.adjustments.destroy', $adjustment) }}" class="flex items-center justify-end gap-2">@csrf @method('DELETE')
                                        <input class="input w-44" name="removal_reason" placeholder="Why it is removed" aria-label="Reason for removing" required>
                                        <button class="btn btn-danger">Remove</button>
                                    </form>
                                @endunless
                            @endcan
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="8" class="text-slate-500">No adjustments on this return.</td></tr>
                @endforelse
                </tbody>
            </table>

            @can('manage-vat')
                @unless ($record->isFiled())
                    <details class="border-t border-slate-100 p-5" @if ($errors->hasAny(['box', 'vat', 'note', 'file', 'contra_account', 'reason_type', 'correction_route', 'relates_to_period'])) open @endif>
                        <summary class="cursor-pointer text-sm font-medium text-brand-600">Add an adjustment</summary>
                        <form method="POST" enctype="multipart/form-data" action="{{ route('vat.adjustments.store', $record) }}" class="mt-4 grid gap-4 lg:grid-cols-4">@csrf
                            <x-select name="box" label="Box" :options="collect(V::ADJUSTMENT_BOXES)->mapWithKeys(fn ($b) => [$b => $b.' · '.V::BOXES[$b]])->all()" />
                            <x-field name="vat" label="VAT adjustment (AED)" inputmode="decimal" help="Positive adds to the box, negative reduces it." required />
                            <x-select name="reason_type" label="Reason" :options="VatAdjustment::REASONS" />
                            <x-select name="correction_route" label="Correction route" :options="VatAdjustment::ROUTES" />
                            <x-field name="relates_to_period" label="Relates to period" placeholder="2026-Q3" help="For a correction of an earlier period." />
                            <x-select name="contra_account" label="Other side of the entry" :options="$contraAccounts->mapWithKeys(fn ($a) => [$a->code => $a->code.' · '.$a->name])->all()" />
                            <div class="lg:col-span-2"><label class="label" for="adjustment_file">Supporting document</label><input class="input" type="file" id="adjustment_file" name="file" required></div>
                            <div class="lg:col-span-4"><label class="label" for="note">Note</label><textarea class="input" id="note" name="note" rows="2" required>{{ old('note') }}</textarea></div>
                            <div><button class="btn btn-primary">Add adjustment</button></div>
                        </form>
                    </details>
                @endunless
            @endcan
        </div>

        <div class="card overflow-x-auto">
            <div class="card-header"><h2 class="card-title">Stays in one quarter, tax point in another</h2><span class="text-xs text-slate-500">VAT follows the date of the tax invoice, not the date of the stay.</span></div>
            <table class="table">
                <thead><tr><th>Reservation</th><th>Check-in</th><th>Fee invoice</th><th>Invoice date</th><th>Effect</th><th class="text-right">Net</th><th class="text-right">VAT</th></tr></thead>
                <tbody>
                @forelse ($r['cross_quarter'] as $item)
                    <tr>
                        <td><a class="text-brand-600 hover:underline" href="{{ route('reservations.show', $item['reservation_id']) }}">{{ $item['hostaway_reservation_id'] }}</a></td>
                        <td class="whitespace-nowrap">{{ \Carbon\CarbonImmutable::parse($item['check_in'])->format('d M Y') }}</td>
                        <td><a class="text-brand-600 hover:underline" href="{{ route('documents.show', $item['document_id']) }}">{{ $item['serial'] }}</a></td>
                        <td class="whitespace-nowrap">{{ \Carbon\CarbonImmutable::parse($item['issue_date'])->format('d M Y') }}</td>
                        <td>{{ $item['direction'] === 'in' ? 'Stay in '.$item['stay_period'].', reported here' : 'Stay in this quarter, reported in '.$item['tax_period'] }}</td>
                        <td class="text-right tabular-nums">{{ Money::format($item['net']) }}</td><td class="text-right tabular-nums">{{ Money::format($item['vat']) }}</td>
                    </tr>
                @empty
                    <tr><td colspan="7" class="text-slate-500">None this quarter.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
    @else
        <p class="text-sm text-slate-500">These figures cover what Gala Guests handles for this landlord: guest invoices issued in the landlord's name, and Gala Guests' management fee. Any other supplies or purchases of the landlord are not known here.</p>
    @endunless
</x-layouts.app>
