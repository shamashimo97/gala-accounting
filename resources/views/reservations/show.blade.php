@php
    use App\Support\Money;
    $property = $reservation->property();
    $total = Money::fils($reservation->total_guest_paid);
@endphp
<x-layouts.app :title="'Reservation '.$reservation->hostaway_reservation_id">
    <x-slot:subtitle>{{ $reservation->guest_name ?? 'Guest' }} · {{ $reservation->check_in->format('d M Y') }} to {{ $reservation->check_out->format('d M Y') }} · {{ $reservation->nights }} {{ Str::plural('night', $reservation->nights) }} · {{ $reservation->status->label() }}</x-slot:subtitle>
    <x-slot:actions>
        @can('run-sync')
            <form method="POST" action="{{ route('reservations.sync', $reservation) }}">@csrf
                <button class="btn btn-secondary">Sync from Hostaway</button>
            </form>
        @endcan
    </x-slot:actions>

    <div class="grid gap-6 lg:grid-cols-3">
        <div class="card p-5 lg:col-span-2">
            <h2 class="card-title mb-3">Booking</h2>
            <dl class="grid gap-x-8 gap-y-2 text-sm sm:grid-cols-2">
                <div class="flex justify-between gap-4"><dt class="text-slate-500">Property</dt><dd class="text-right">
                    @if ($property)
                        <a class="text-brand-600 hover:underline" href="{{ route('properties.show', $property) }}">{{ $property->official_name }}</a>
                    @else
                        <span class="badge bg-red-100 text-red-800">Unmapped listing</span>
                    @endif
                </dd></div>
                <div class="flex justify-between gap-4"><dt class="text-slate-500">Landlord</dt><dd>{{ $property ? $property->landlord->code.' · '.$property->landlord->legal_name : '—' }}</dd></div>
                <div class="flex justify-between gap-4"><dt class="text-slate-500">Hostaway listing</dt><dd>{{ $reservation->hostaway_listing_id }} · {{ $reservation->listing?->name }}</dd></div>
                <div class="flex justify-between gap-4"><dt class="text-slate-500">Channel</dt><dd>{{ $reservation->channel->name }} <span class="text-xs text-slate-500">({{ $reservation->hostaway_channel_name }} {{ $reservation->hostaway_channel_id }})</span>
                    @if ($reservation->channel_assigned_at)<span class="block text-xs text-slate-500">Put under this agent by {{ $reservation->channelAssignedBy?->name }}, @dubai($reservation->channel_assigned_at)</span>@endif
                </dd></div>
                @php($agents = \App\Models\Channel::where('kind', \App\Models\Channel::AGENT)->where('active', true)->orderBy('name')->get())
                @can('manage-fee-agreements')
                    @if ($agents->isNotEmpty())
                        <form method="POST" action="{{ route('reservations.channel', $reservation) }}" class="flex items-center justify-end gap-2">
                            @csrf @method('PUT')
                            <label class="text-xs text-slate-500" for="agent-channel">Booked through an agent?</label>
                            <select class="input w-56" id="agent-channel" name="channel_id">
                                <option value="">No: as Hostaway says</option>
                                @foreach ($agents as $agent)<option value="{{ $agent->id }}" @selected($reservation->channel_id === $agent->id)>{{ $agent->name }} ({{ $agent->agent_percent }}%)</option>@endforeach
                            </select>
                            <button class="btn btn-secondary">Save</button>
                        </form>
                    @endif
                @endcan
                <div class="flex justify-between gap-4"><dt class="text-slate-500">Confirmation code</dt><dd class="font-mono">{{ $reservation->channel_confirmation_code ?? '—' }}</dd></div>
                <div class="flex justify-between gap-4"><dt class="text-slate-500">Hostaway status</dt><dd>{{ $reservation->hostaway_status }}</dd></div>
                <div class="flex justify-between gap-4"><dt class="text-slate-500">Booked</dt><dd>@dubai($reservation->booked_at)</dd></div>
                <div class="flex justify-between gap-4"><dt class="text-slate-500">Cancelled</dt><dd>{{ $reservation->cancelled_on?->format('d M Y') ?? '—' }}</dd></div>
                <div class="flex justify-between gap-4"><dt class="text-slate-500">Guests</dt><dd>{{ $reservation->guests ?? '—' }}</dd></div>
                <div class="flex justify-between gap-4"><dt class="text-slate-500">Last synced</dt><dd>@dubai($reservation->last_synced_at)</dd></div>
            </dl>
        </div>
        <div class="card p-5">
            <h2 class="card-title mb-3">Integrity checks</h2>
            @if ($reservation->breakdown_status === 'not_applicable')
                <p class="text-sm text-slate-500">Not a guest booking, so the breakdown is not checked.</p>
            @else
                <dl class="space-y-2 text-sm">
                    <div class="flex justify-between gap-4"><dt class="text-slate-500">Components add up to</dt><dd class="tabular-nums">{{ Money::format($subtotals['components'] / 100) }}</dd></div>
                    <div class="flex justify-between gap-4"><dt class="text-slate-500">Total guest paid</dt><dd class="font-medium tabular-nums">{{ Money::format($reservation->total_guest_paid) }}</dd></div>
                    <div class="flex justify-between gap-4"><dt class="text-slate-500">OTA deductions</dt><dd class="tabular-nums">{{ Money::format($subtotals['deductions'] / 100) }}</dd></div>
                    <div class="flex justify-between gap-4"><dt class="text-slate-500">Total less deductions</dt><dd class="tabular-nums">{{ Money::format(($total + $subtotals['deductions']) / 100) }}</dd></div>
                    <div class="flex justify-between gap-4"><dt class="text-slate-500">Expected payout <span class="text-xs">({{ $reservation->expected_payout_source === 'channel' ? 'channel figure' : 'calculated, no channel figure' }})</span></dt><dd class="font-medium tabular-nums">{{ Money::format($reservation->expected_payout) }}</dd></div>
                </dl>
                <div class="mt-4">
                    @if ($reservation->breakdown_status === 'ties')
                        <span class="badge bg-emerald-100 text-emerald-800">Breakdown ties</span>
                    @else
                        <span class="badge bg-red-100 text-red-800">Flagged: see discrepancies</span>
                    @endif
                </div>
            @endif
        </div>
    </div>

    <div class="card overflow-hidden">
        <div class="card-header"><h2 class="card-title">Financial breakdown ({{ $reservation->currency }})</h2></div>
        <table class="table">
            <thead><tr><th>Component</th><th>Channel label</th><th>Hostaway field</th><th class="text-right">Amount</th></tr></thead>
            <tbody>
            @forelse ($reservation->lines as $line)
                <tr>
                    <td>
                        @if ($line->code->value === 'unclassified')
                            <span class="badge bg-red-100 text-red-800">Not classified</span>
                        @else
                            {{ $line->code->label() }}
                        @endif
                    </td>
                    <td>{{ $line->channel_label }}</td>
                    <td class="font-mono text-xs text-slate-500">{{ $line->source_name }}{{ $line->source_type ? ' ('.$line->source_type.')' : '' }}</td>
                    <td class="text-right tabular-nums">{{ Money::format($line->amount) }}</td>
                </tr>
            @empty
                <tr><td colspan="4" class="text-slate-500">Hostaway returned no finance fields for this reservation.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>

    @if (! empty($assessment['fee']))
        <x-settlement-waterfall :w="\App\Services\Documents\SettlementWaterfall::fromFee($assessment['fee'], $reservation->channel->name)" />
    @endif

    @if ($reservation->discrepancies->isNotEmpty())
        <div class="card overflow-hidden">
            <div class="card-header"><h2 class="card-title">Discrepancies</h2><a class="text-sm text-brand-600 hover:underline" href="{{ route('discrepancies.index', ['status' => 'all']) }}">All discrepancies</a></div>
            <table class="table">
                <tbody>
                @foreach ($reservation->discrepancies as $discrepancy)
                    <tr>
                        <td class="whitespace-nowrap">@dubai($discrepancy->detected_at)</td>
                        <td><div class="font-medium text-slate-900">{{ $discrepancy->typeLabel() }}</div><div class="text-slate-600">{{ $discrepancy->summary }}</div>
                            @if ($discrepancy->resolution_note)<div class="mt-1 text-xs text-slate-500">Note: {{ $discrepancy->resolution_note }}</div>@endif
                        </td>
                        <td><span @class(['badge', 'bg-red-100 text-red-800' => $discrepancy->status->isActive(), 'bg-slate-100 text-slate-600' => ! $discrepancy->status->isActive()])>{{ $discrepancy->status->label() }}</span></td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
    @endif

    <div class="card overflow-x-auto" id="documents">
        <div class="card-header">
            <h2 class="card-title">Documents</h2>
            @can('write')
                @if ($assessment['invoiceable'])
                    <form method="POST" action="{{ route('reservations.pro-forma', $reservation) }}">@csrf
                        <button class="btn btn-secondary">Re-check pro forma</button>
                    </form>
                @endif
            @endcan
        </div>
        @if (! $assessment['invoiceable'])
            <p class="px-5 py-3 text-sm text-slate-500">Not invoiced: {{ $reservation->status->label() }}{{ (float) $reservation->total_guest_paid == 0 ? ', no revenue' : '' }}.</p>
        @elseif ($assessment['blockers'] !== [] && $documents->where('status', 'issued')->where('credit_notes_count', 0)->whereIn('type', [\App\Enums\DocumentType::TaxInvoiceGuest, \App\Enums\DocumentType::TaxInvoiceFee])->isEmpty())
            <div class="border-b border-amber-200 bg-amber-50 px-5 py-3 text-sm text-amber-900">
                <div class="font-medium">Cannot be invoiced yet:</div>
                <ul class="mt-1 list-disc pl-5">@foreach ($assessment['blockers'] as $blocker)<li>{{ $blocker['label'] }}</li>@endforeach</ul>
            </div>
        @endif
        @if ($documents->isNotEmpty())
            <table class="table">
                <thead><tr><th>Serial</th><th>Type</th><th>Issued</th><th class="text-right">Net</th><th class="text-right">VAT</th><th class="text-right">Gross</th><th>Status</th><th></th></tr></thead>
                <tbody>
                @foreach ($documents as $document)
                    <tr>
                        <td class="whitespace-nowrap"><a class="font-medium text-brand-600 hover:underline" href="{{ route('documents.show', $document) }}">{{ $document->serial }}</a>@if ($document->type->isProForma()) <span class="text-xs text-slate-500">v{{ $document->version }}</span>@endif</td>
                        <td>{{ $document->type->label() }}</td>
                        <td class="whitespace-nowrap">{{ $document->issue_date->format('d M Y') }}@if ($document->status === 'current')<div class="text-xs text-slate-500">Converts {{ $document->conversion_due_date->format('d M Y') }}</div>@endif</td>
                        <td class="text-right tabular-nums">{{ Money::format($document->net) }}</td>
                        <td class="text-right tabular-nums">{{ Money::format($document->vat) }}</td>
                        <td class="text-right tabular-nums">{{ Money::format($document->gross) }}</td>
                        <td><x-document-status :document="$document" /></td>
                        <td class="text-right"><a class="text-sm text-brand-600 hover:underline" href="{{ route('documents.pdf', $document) }}" target="_blank" rel="noopener">PDF</a></td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        @elseif ($assessment['invoiceable'])
            <p class="px-5 py-3 text-sm text-slate-500">No pro forma yet.</p>
        @endif
        @can('issue-documents')
            @if ($documents->whereIn('type', [\App\Enums\DocumentType::TaxInvoiceGuest, \App\Enums\DocumentType::TaxInvoiceFee])->where('credit_notes_count', 0)->isNotEmpty())
                <form method="POST" action="{{ route('reservations.credit', $reservation) }}" class="flex flex-wrap items-end gap-3 border-t border-slate-200 px-5 py-4"
                      onsubmit="return confirm('Issue credit notes for this reservation\'s tax invoices? Credit notes are final and cannot be undone.')">
                    @csrf
                    <div class="min-w-72 flex-1">
                        <label class="label" for="reason">Credit and re-issue: reason (printed on the credit note)</label>
                        <input class="input" id="reason" name="reason" value="{{ old('reason') }}" maxlength="255" required placeholder="e.g. Late cancellation refunded by the channel">
                        @error('reason')<p class="mt-1 text-sm text-red-700">{{ $message }}</p>@enderror
                    </div>
                    <button class="btn btn-danger">Issue credit notes</button>
                    <p class="w-full text-xs text-slate-500">Credits the tax invoices in full, dated today. If the booking still has revenue, a new pro forma is drafted from the current Hostaway data and converts in the next run.</p>
                </form>
            @endif
        @endcan
    </div>

    @include('ledger._lifecycle', ['journal' => $journal])
    @if ($bankMovement)
        <div class="card overflow-x-auto">
            <div class="card-header"><h2 class="card-title">S4 · Channel payout on the bank</h2>
                <span class="text-xs text-slate-500">Expected {{ \App\Support\Money::format($bankMovement->expected_net) }} around {{ $bankMovement->expected_date->format('d M Y') }} · {{ $bankMovement->statusLabel() }}@if ($bankMovement->estimate) · estimate until the date of supply @endif</span></div>
            <table class="table">
                <thead><tr><th>Bank date</th><th>Bank line</th><th class="text-right">Amount</th><th>Account and cycle</th><th>Statement file</th><th>Journal</th></tr></thead>
                <tbody>
                @forelse ($bankMovement->matches->where('kind', 'expected') as $match)
                    <tr>
                        <td class="whitespace-nowrap">{{ \Carbon\CarbonImmutable::parse($match->line->bankDate())->format('d M Y') }}</td>
                        <td><a class="font-medium text-brand-600 hover:underline" href="{{ route('bank.review', ['queue' => 'all', 'line' => $match->bank_line_id]) }}">{{ $match->line->narrative() ?: 'Bank line' }}</a></td>
                        <td class="text-right tabular-nums">{{ \App\Support\Money::format($match->amount) }}</td>
                        <td>{{ $match->line->account?->name }} · @if ($match->line->cycle)<a class="text-brand-600 hover:underline" href="{{ route('bank.cycles.show', $match->line->cycle) }}">{{ $match->line->cycle->label() }}</a> ({{ $match->line->cycle->statusLabel() }})@endif</td>
                        <td>@if ($match->line->import)<a class="text-brand-600 hover:underline" href="{{ route('bank.imports.show', $match->line->import) }}">{{ $match->line->import->original_name }}</a>@endif</td>
                        <td class="whitespace-nowrap">@if ($match->journal_entry_id)<a class="text-brand-600 hover:underline" href="{{ route('ledger.entry', $match->journal_entry_id) }}">Open entry</a>@endif</td>
                    </tr>
                @empty
                    <tr><td colspan="6" class="text-slate-500">Not on a bank statement yet.</td></tr>
                @endforelse
                @foreach ($bankVariances as $variance)
                    <tr><td></td><td><span class="badge bg-amber-100 text-amber-800">{{ $variance->categoryLabel() }}</span> {{ $variance->note }}</td><td class="text-right tabular-nums">{{ \App\Support\Money::format($variance->amount) }}</td><td colspan="2"></td>
                        <td class="whitespace-nowrap">@if ($variance->journalEntry)<a class="text-brand-600 hover:underline" href="{{ route('ledger.entry', $variance->journalEntry) }}">{{ $variance->journalEntry->ref }}</a>@endif</td></tr>
                @endforeach
                </tbody>
            </table>
        </div>
    @endif
    <div class="card overflow-hidden">
        <div class="card-header"><h2 class="card-title">Snapshot history</h2><span class="text-xs text-slate-500">Raw Hostaway data, append-only</span></div>
        <table class="table">
            <thead><tr><th>Fetched</th><th>Source</th><th>What changed</th><th>SHA-256</th><th></th></tr></thead>
            <tbody>
            @foreach ($reservation->snapshots as $snapshot)
                <tr>
                    <td class="whitespace-nowrap">@dubai($snapshot->fetched_at)</td>
                    <td>{{ $snapshot->source }}{{ $snapshot->sync_run_id ? ' · run '.$snapshot->sync_run_id : '' }}</td>
                    <td>
                        @if ($snapshot->changes === null)
                            <span class="text-slate-500">First snapshot</span>
                        @else
                            @if ($snapshot->material)<span class="badge mb-1 bg-amber-100 text-amber-800">Material change</span>@endif
                            @foreach ($snapshot->changes as $change)
                                <div class="text-xs"><span class="font-mono">{{ $change['field'] }}</span>: {{ Str::limit(is_scalar($change['old']) ? (string) $change['old'] : json_encode($change['old']), 40) ?: '∅' }} → {{ Str::limit(is_scalar($change['new']) ? (string) $change['new'] : json_encode($change['new']), 40) ?: '∅' }}</div>
                            @endforeach
                        @endif
                    </td>
                    <td class="font-mono text-xs text-slate-500">{{ substr($snapshot->sha256, 0, 12) }}…</td>
                    <td class="text-right">
                        @can('view-raw-snapshots')<a class="text-sm text-brand-600 hover:underline" href="{{ route('reservations.snapshot', [$reservation, $snapshot]) }}" target="_blank" rel="noopener">Raw JSON</a>@endcan
                    </td>
                </tr>
            @endforeach
            </tbody>
        </table>
    </div>
</x-layouts.app>
