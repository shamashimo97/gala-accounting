@php
    use App\Support\Money;
    $tax = $document->isTaxDocument();
    $showVat = (bool) $data['vat_registered_supplier'];
@endphp
<x-layouts.app :title="$document->serial">
    <x-slot:subtitle>{{ $data['title'] }} · {{ $document->type->label() }}{{ $document->type->isProForma() ? ' · version '.$document->version : '' }} · issued {{ $document->issue_date->format('d M Y') }}</x-slot:subtitle>
    <x-slot:actions>
        <a class="btn btn-secondary" href="{{ route('documents.json', $document) }}" target="_blank" rel="noopener">Structured JSON</a>
        <a class="btn btn-primary" href="{{ route('documents.pdf', $document) }}" target="_blank" rel="noopener">Open PDF</a>
    </x-slot:actions>

    @if ($tax)
        <div class="rounded-2xl border border-slate-200 bg-slate-50 px-4 py-3 text-sm text-slate-700">
            This document is final. It cannot be edited or deleted. To correct it, credit it from the <a class="text-brand-600 hover:underline" href="{{ route('reservations.show', $document->reservation) }}">reservation page</a>.
        </div>
    @endif

    @if ($blockers !== [])
        <div class="rounded-2xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900">
            <div class="font-medium">This pro forma cannot convert yet:</div>
            <ul class="mt-1 list-disc pl-5">@foreach ($blockers as $blocker)<li>{{ $blocker['label'] }}</li>@endforeach</ul>
        </div>
    @endif

    <div class="grid gap-6 lg:grid-cols-3">
        <div class="card p-5">
            <h2 class="card-title mb-3">Supplier</h2>
            <div class="text-sm font-medium text-slate-900">{{ $data['supplier']['name'] }}</div>
            <div class="text-sm text-slate-600">{{ $data['supplier']['address'] }}</div>
            <div class="text-sm text-slate-600">{{ $data['supplier']['trn'] ? 'TRN '.$data['supplier']['trn'] : 'Not VAT-registered: no TRN' }}</div>
            @if ($data['agent_statement'])<p class="mt-3 text-xs text-slate-500">{{ $data['agent_statement'] }}</p>@endif
        </div>
        <div class="card p-5">
            <h2 class="card-title mb-3">{{ $data['side'] === 'guest' ? 'Guest' : 'Customer' }}</h2>
            <div class="text-sm font-medium text-slate-900">{{ $data['recipient']['name'] }}</div>
            @if ($data['recipient']['address'])<div class="text-sm text-slate-600">{{ $data['recipient']['address'] }}</div>@endif
            @if ($data['recipient']['trn'])<div class="text-sm text-slate-600">TRN {{ $data['recipient']['trn'] }}</div>@endif
        </div>
        <div class="card p-5">
            <h2 class="card-title mb-3">Register</h2>
            <dl class="space-y-1.5 text-sm">
                <div class="flex justify-between gap-4"><dt class="text-slate-500">Status</dt><dd><x-document-status :document="$document" /></dd></div>
                @if ($document->master_serial)<div class="flex justify-between gap-4"><dt class="text-slate-500">Gala register no.</dt><dd>{{ $document->master_serial }}</dd></div>@endif
                <div class="flex justify-between gap-4"><dt class="text-slate-500">Date of supply</dt><dd>{{ $document->date_of_supply->format('d M Y') }}</dd></div>
                @if ($document->conversion_due_date)<div class="flex justify-between gap-4"><dt class="text-slate-500">Converts on</dt><dd>{{ $document->conversion_due_date->format('d M Y') }}</dd></div>@endif
                <div class="flex justify-between gap-4"><dt class="text-slate-500">Reservation</dt><dd><a class="text-brand-600 hover:underline" href="{{ route('reservations.show', $document->reservation) }}">{{ $document->reservation->hostaway_reservation_id }}</a></dd></div>
                <div class="flex justify-between gap-4"><dt class="text-slate-500">Landlord</dt><dd>{{ $document->landlord->code }}</dd></div>
                @if ($document->proForma)<div class="flex justify-between gap-4"><dt class="text-slate-500">Converted from</dt><dd><a class="text-brand-600 hover:underline" href="{{ route('documents.show', $document->proForma) }}">{{ $document->proForma->serial }} v{{ $document->proForma->version }}</a></dd></div>@endif
                @if ($issuedFrom)<div class="flex justify-between gap-4"><dt class="text-slate-500">Became</dt><dd><a class="text-brand-600 hover:underline" href="{{ route('documents.show', $issuedFrom) }}">{{ $issuedFrom->serial }}</a></dd></div>@endif
                @if ($document->creditedDocument)<div class="flex justify-between gap-4"><dt class="text-slate-500">Credits</dt><dd><a class="text-brand-600 hover:underline" href="{{ route('documents.show', $document->creditedDocument) }}">{{ $document->creditedDocument->serial }}</a></dd></div>@endif
                @foreach ($document->creditNotes as $note)<div class="flex justify-between gap-4"><dt class="text-slate-500">Credited by</dt><dd><a class="text-brand-600 hover:underline" href="{{ route('documents.show', $note) }}">{{ $note->serial }}</a></dd></div>@endforeach
                @if ($document->reason)<div class="flex justify-between gap-4"><dt class="text-slate-500">Reason</dt><dd class="text-right">{{ $document->reason }}</dd></div>@endif
                <div class="flex justify-between gap-4"><dt class="text-slate-500">Issued by</dt><dd>{{ $document->issuedBy?->name ?? ucfirst($document->source) }}</dd></div>
            </dl>
        </div>
    </div>

    <div class="card overflow-x-auto">
        <div class="card-header"><h2 class="card-title">Lines</h2><span class="text-xs text-slate-500">{{ $data['stay']['property'] }} · {{ $data['stay']['check_in'] }} to {{ $data['stay']['check_out'] }} · {{ $data['stay']['channel'] }} {{ $data['stay']['confirmation_code'] }}</span></div>
        <table class="table">
            <thead><tr><th>Description</th><th class="text-right">Qty</th><th class="text-right">Unit price</th><th class="text-right">Discount</th><th class="text-right">Net</th>@if ($showVat)<th class="text-right">VAT rate</th><th class="text-right">VAT</th>@endif<th class="text-right">Gross</th><th>Tax code</th></tr></thead>
            <tbody>
            @foreach ($document->lines as $line)
                <tr>
                    <td>{{ $line->description }}</td>
                    <td class="text-right tabular-nums">{{ (float) $line->quantity }}</td>
                    <td class="text-right tabular-nums">{{ Money::format($line->unit_price) }}</td>
                    <td class="text-right tabular-nums">{{ (float) $line->discount != 0 ? Money::format($line->discount) : '—' }}</td>
                    <td class="text-right tabular-nums">{{ Money::format($line->net) }}</td>
                    @if ($showVat)
                        <td class="text-right tabular-nums">{{ $line->vat_rate !== null ? (float) $line->vat_rate.'%' : 'No VAT' }}</td>
                        <td class="text-right tabular-nums">{{ Money::format($line->vat) }}</td>
                    @endif
                    <td class="text-right tabular-nums">{{ Money::format($line->gross) }}</td>
                    <td class="text-xs text-slate-500">{{ $line->tax_code ?? '—' }}</td>
                </tr>
            @endforeach
            </tbody>
            <tfoot>
                <tr class="font-semibold"><td colspan="4" class="px-5 py-3 text-right">Total AED</td><td class="px-5 py-3 text-right tabular-nums">{{ Money::format($document->net) }}</td>@if ($showVat)<td></td><td class="px-5 py-3 text-right tabular-nums">{{ Money::format($document->vat) }}</td>@endif<td class="px-5 py-3 text-right tabular-nums">{{ Money::format($document->gross) }}</td><td></td></tr>
            </tfoot>
        </table>
        <p class="border-t border-slate-200 px-5 py-3 text-xs text-slate-500">{{ $data['vat_note'] }}</p>
    </div>

    @if ($data['fee'])
        <div class="card p-5">
            <h2 class="card-title mb-3">How the management fee was calculated</h2>
            <p class="font-mono text-xs text-slate-600">{{ $data['fee']['formula'] }}</p>
            <dl class="mt-4 grid gap-x-8 gap-y-1.5 text-sm sm:grid-cols-2 lg:grid-cols-3">
                @foreach ($data['fee']['inputs'] as $name => $value)
                    <div class="flex justify-between gap-4"><dt class="text-slate-500">{{ ucfirst(str_replace(['_', 'ota'], [' ', 'OTA'], $name)) }}</dt><dd class="tabular-nums">{{ Money::format($value) }}</dd></div>
                @endforeach
            </dl>
            <dl class="mt-4 grid gap-x-8 gap-y-1.5 border-t border-slate-200 pt-4 text-sm sm:grid-cols-2 lg:grid-cols-3">
                <div class="flex justify-between gap-4"><dt class="text-slate-500">Fee base</dt><dd class="font-medium tabular-nums">{{ Money::format($data['fee']['fee_base']) }}</dd></div>
                <div class="flex justify-between gap-4"><dt class="text-slate-500">Management fee</dt><dd class="tabular-nums">{{ $data['fee']['fee_percent'] }}% · VAT {{ $data['fee']['vat_mode'] }}</dd></div>
                <div class="flex justify-between gap-4"><dt class="text-slate-500">Guest VAT in base</dt><dd>{{ ucfirst($data['fee']['guest_vat_in_base']) }}</dd></div>
                <div class="flex justify-between gap-4"><dt class="text-slate-500">Net</dt><dd class="tabular-nums">{{ Money::format($data['fee']['net']) }}</dd></div>
                <div class="flex justify-between gap-4"><dt class="text-slate-500">VAT {{ (float) $data['fee']['vat_rate'] }}%</dt><dd class="tabular-nums">{{ Money::format($data['fee']['vat']) }}</dd></div>
                <div class="flex justify-between gap-4"><dt class="text-slate-500">Gross</dt><dd class="font-medium tabular-nums">{{ Money::format($data['fee']['gross']) }}</dd></div>
            </dl>
        </div>
    @endif

    @if ($tax)
        <div class="card p-5">
            <h2 class="card-title mb-3">Verification</h2>
            <dl class="space-y-1.5 text-sm">
                <div class="flex flex-wrap justify-between gap-x-4"><dt class="text-slate-500">Position in series {{ $document->series }}</dt><dd>{{ $document->chain_position }}</dd></div>
                <div class="flex flex-wrap justify-between gap-x-4"><dt class="text-slate-500">Chain hash (printed on the PDF)</dt><dd class="font-mono text-xs break-all">{{ $document->chain_hash }}</dd></div>
                <div class="flex flex-wrap justify-between gap-x-4"><dt class="text-slate-500">Previous document's hash</dt><dd class="font-mono text-xs break-all">{{ $document->prev_hash }}</dd></div>
                <div class="flex flex-wrap justify-between gap-x-4"><dt class="text-slate-500">Content hash</dt><dd class="font-mono text-xs break-all">{{ $document->content_hash }}</dd></div>
                <div class="flex flex-wrap justify-between gap-x-4"><dt class="text-slate-500">SHA-256 of the PDF file</dt><dd class="font-mono text-xs break-all">{{ $document->pdf_hash }}</dd></div>
            </dl>
        </div>
    @endif

    @if ($versions->count() > 1)
        <div class="card overflow-hidden">
            <div class="card-header"><h2 class="card-title">Versions of {{ $document->serial }}</h2><span class="text-xs text-slate-500">Only the latest can convert</span></div>
            <table class="table">
                <thead><tr><th>Version</th><th>Created</th><th class="text-right">Gross</th><th>Status</th><th>Note</th></tr></thead>
                <tbody>
                @foreach ($versions as $version)
                    <tr>
                        <td><a class="text-brand-600 hover:underline" href="{{ route('documents.show', $version) }}">v{{ $version->version }}</a>{{ $version->is($document) ? ' (this one)' : '' }}</td>
                        <td>@dubai($version->created_at)</td>
                        <td class="text-right tabular-nums">{{ Money::format($version->gross) }}</td>
                        <td><x-document-status :document="$version" /></td>
                        <td class="text-slate-500">{{ $version->reason }}</td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
    @endif
</x-layouts.app>
