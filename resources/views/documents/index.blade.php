@php
    use App\Support\Money;
    $tabs = ['invoices' => 'Tax invoices', 'credit_notes' => 'Credit notes', 'pro_formas' => 'Pro formas'];
@endphp
<x-layouts.app title="Documents">
    <x-slot:subtitle>Tax invoices and credit notes are final: they are never edited or deleted. A correction is a credit note.</x-slot:subtitle>
    <x-slot:actions>
        <a class="btn btn-secondary" href="{{ route('documents.export', request()->query()) }}">Export CSV</a>
    </x-slot:actions>

    <div class="flex flex-wrap gap-2">
        @foreach ($tabs as $key => $label)
            <a href="{{ route('documents.index', ['kind' => $key] + request()->except(['kind', 'page'])) }}"
               @class(['btn', 'btn-secondary' => $filters['kind'] !== $key, 'bg-slate-900 text-white' => $filters['kind'] === $key])
               @if ($filters['kind'] === $key) aria-current="page" @endif>{{ $label }} <span class="opacity-70">{{ $counts[$key] }}</span></a>
        @endforeach
    </div>

    <form method="GET" class="flex flex-wrap items-end gap-3">
        <input type="hidden" name="kind" value="{{ $filters['kind'] }}">
        <div class="w-44">
            <label class="label" for="side">Issued by</label>
            <select class="input" id="side" name="side">
                <option value="">Both</option>
                <option value="guest" @selected(($filters['side'] ?? '') === 'guest')>Landlord (guest side)</option>
                <option value="fee" @selected(($filters['side'] ?? '') === 'fee')>Gala Guests (management fee)</option>
            </select>
        </div>
        <div class="w-64">
            <label class="label" for="landlord_id">Landlord</label>
            <select class="input" id="landlord_id" name="landlord_id">
                <option value="">All landlords</option>
                @foreach ($landlords as $landlord)<option value="{{ $landlord->id }}" @selected((string) ($filters['landlord_id'] ?? '') === (string) $landlord->id)>{{ $landlord->code }} · {{ $landlord->legal_name }}</option>@endforeach
            </select>
        </div>
        <div class="w-40">
            <label class="label" for="month">Issue month</label>
            <input class="input" type="month" id="month" name="month" value="{{ $filters['month'] ?? '' }}">
        </div>
        <div class="w-56">
            <label class="label" for="q">Serial or reservation</label>
            <input class="input" id="q" name="q" value="{{ $filters['q'] ?? '' }}" placeholder="LL0001-INV-000001">
        </div>
        <button class="btn btn-secondary">Filter</button>
    </form>

    <div class="card overflow-x-auto">
        <table class="table">
            <thead><tr><th>Serial</th><th>Type</th><th>Issued</th><th>Landlord and property</th><th>Reservation</th><th class="text-right">Net</th><th class="text-right">VAT</th><th class="text-right">Gross</th><th>Status</th></tr></thead>
            <tbody>
            @forelse ($documents as $document)
                <tr>
                    <td class="whitespace-nowrap">
                        <a class="font-medium text-brand-600 hover:underline" href="{{ route('documents.show', $document) }}">{{ $document->serial }}</a>
                        @if ($document->type->isProForma() && $document->version > 1)<span class="text-xs text-slate-500">v{{ $document->version }}</span>@endif
                        @if ($document->master_serial && $document->master_serial !== $document->serial)<div class="text-xs text-slate-500">{{ $document->master_serial }}</div>@endif
                    </td>
                    <td>{{ $document->type->label() }}</td>
                    <td class="whitespace-nowrap">{{ $document->issue_date->format('d M Y') }}</td>
                    <td>{{ $document->landlord->code }} · {{ $document->property->official_name }}</td>
                    <td class="whitespace-nowrap"><a class="text-brand-600 hover:underline" href="{{ route('reservations.show', $document->reservation) }}">{{ $document->reservation->hostaway_reservation_id }}</a></td>
                    <td class="text-right tabular-nums">{{ Money::format($document->net) }}</td>
                    <td class="text-right tabular-nums">{{ Money::format($document->vat) }}</td>
                    <td class="text-right font-medium tabular-nums">{{ Money::format($document->gross) }}</td>
                    <td><x-document-status :document="$document" /></td>
                </tr>
            @empty
                <tr><td colspan="9" class="text-slate-500">No documents match. Pro formas appear when a booking syncs; tax invoices when a pro forma converts.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>

    {{ $documents->links() }}
</x-layouts.app>
