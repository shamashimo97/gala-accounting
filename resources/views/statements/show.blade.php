@php use App\Support\Money; @endphp
<x-layouts.app :title="'Statement '.$statement->number">
    <x-slot:subtitle>{{ $landlord->legal_name }} · {{ $s['period_label'] }}@if ($s['landlord']['vat_registered']) · TRN {{ $s['landlord']['trn'] }}@endif</x-slot:subtitle>
    <x-slot:actions>
        <a class="btn btn-secondary" href="{{ route('statements.index', ['period' => $statement->period]) }}">All statements</a>
        <a class="btn btn-secondary" href="{{ route('ledger.landlord', $landlord) }}">Ledger</a>
        @if ($statement->pdf_path && $statement->status !== 'draft')<a class="btn btn-secondary" href="{{ route('statements.pdf', $statement) }}">PDF</a>@endif
    </x-slot:actions>

    <div class="flex flex-wrap items-center gap-3 text-sm">
        <x-statement-status :status="$statement->status" />
        @if ($statement->status === 'draft')<span class="text-slate-600">Live from the ledger. It will change if anything else is posted for this month.</span>
        @else<span class="text-slate-600">Figures frozen on {{ \App\Support\Dubai::format($statement->finalised_at, 'd M Y H:i') }} by {{ $statement->finalisedBy?->name }} · hash <code>{{ substr($statement->content_hash, 0, 16) }}</code></span>@endif
    </div>

    @unless ($matches)
        <div class="rounded-2xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800" role="alert">The ledger for this month has changed since the statement was finalised. Reopen it and finalise it again; it cannot be locked as it is.</div>
    @endunless

    <div class="card overflow-x-auto">@include('statements._body', ['s' => $s, 'links' => true])</div>

    @if ($landlord->properties->isNotEmpty())
        <div class="flex flex-wrap items-center gap-2 text-sm"><span class="text-slate-600">Property statements for {{ $s['period_label'] }}:</span>
            @foreach ($landlord->properties as $p)<a class="btn btn-secondary" href="{{ route('property-statements.show', [$p, $statement->period]) }}">{{ $p->official_name }}</a>@endforeach
        </div>
    @endif

    <div class="grid gap-4 lg:grid-cols-2">
        <div class="card overflow-x-auto">
            <div class="card-header"><h2 class="card-title">Balance</h2></div>
            @include('statements._summary', ['s' => $s])
        </div>
        <div class="card overflow-x-auto">
            <div class="card-header"><h2 class="card-title">{{ $statement->status === 'draft' ? 'Payable now' : 'Payable when finalised' }}</h2></div>
            <table class="table">
                <tbody>
                <tr><td>Held by Gala Guests</td><td class="text-right tabular-nums">{{ Money::format($position['held']) }}</td></tr>
                @foreach ($position['items'] as $item)
                    <tr class="text-slate-600"><td>Kept back for {{ $item['hostaway_reservation_id'] }} ({{ $item['pro_forma'] }}, not yet invoiced): fee {{ Money::format($item['management_fee']) }}, cleaning {{ Money::format($item['cleaning']) }}, govt fees {{ Money::format($item['govt_fees']) }}</td><td class="text-right tabular-nums">{{ Money::format(-(float) $item['total']) }}</td></tr>
                @endforeach
                <tr class="font-semibold"><td>Payable to the landlord</td><td class="text-right tabular-nums">{{ Money::format($position['payable']) }}</td></tr>
                </tbody>
            </table>
            @if ($statement->status === 'draft')
                @can('record-payouts')<div class="border-t border-slate-100 px-4 py-3"><a class="btn btn-secondary" href="{{ route('payouts.create', $landlord) }}">Record a payout</a></div>@endcan
            @endif
        </div>
    </div>

    @can('manage-statements')
        <div class="card flex flex-wrap items-end justify-between gap-4 p-5">
            @if ($statement->status === 'draft')
                <p class="text-sm text-slate-600">{{ $ended ? 'Finalising freezes these figures, records them in both ledgers and produces the PDF.' : 'This month has not ended yet. It can be finalised from the 1st of next month.' }}</p>
                @if ($ended)<form method="POST" action="{{ route('statements.finalise', $statement) }}">@csrf<button class="btn btn-primary">Finalise statement</button></form>@endif
            @elseif ($statement->status === 'final')
                <form method="POST" action="{{ route('statements.reopen', $statement) }}" class="flex flex-wrap items-end gap-2">@csrf
                    <x-field name="reason" label="Reason for reopening" required />
                    <button class="btn btn-secondary">Reopen as draft</button>
                </form>
                <form method="POST" action="{{ route('statements.lock', $statement) }}" class="text-right">@csrf
                    <p class="mb-2 text-sm text-slate-600">Locking closes {{ $s['period_label'] }} for {{ $landlord->code }}: nothing more can be posted to it.</p>
                    <button class="btn btn-primary">Lock statement and month</button>
                </form>
            @else
                <p class="text-sm text-slate-600">Locked on {{ \App\Support\Dubai::format($statement->locked_at, 'd M Y H:i') }}. Corrections go into the next open month.</p>
            @endif
        </div>
    @endcan
</x-layouts.app>
