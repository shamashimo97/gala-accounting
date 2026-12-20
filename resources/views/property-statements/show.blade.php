@php use App\Support\Money; $rec = $statement->reconciliation; @endphp
<x-layouts.app :title="'Property statement '.$statement->number">
    <x-slot:subtitle>{{ $s['property']['name'] }} · {{ $s['period_label'] }} (1st to {{ \Carbon\CarbonImmutable::parse($s['to'])->format('jS') }}) · owner <a class="hover:underline" href="{{ route('landlords.show', $s['landlord']['id']) }}">{{ $s['landlord']['code'] }} {{ $s['landlord']['legal_name'] }}</a>@if ($s['fee_agreement']) · {{ $s['fee_agreement'] }}@endif</x-slot:subtitle>
    <x-slot:actions>
        <a class="btn btn-secondary" href="{{ route('property-statements.index', ['period' => $statement->period]) }}">All properties</a>
        <a class="btn btn-secondary" href="{{ route('statements.show', [$s['landlord']['id'], $statement->period]) }}">Owner statement</a>
        @if ($statement->pdf_path && $statement->status === 'final')<a class="btn btn-secondary" href="{{ route('property-statements.pdf', $statement) }}">PDF</a>@endif
    </x-slot:actions>

    <div class="flex flex-wrap items-center gap-3 text-sm">
        <x-statement-status :status="$statement->status" />
        @if ($statement->status === 'draft')<span class="text-slate-600">Live: it changes as reservations change.</span>
        @else<span class="text-slate-600">Figures frozen on {{ \App\Support\Dubai::format($statement->finalised_at, 'd M Y H:i') }} {{ $statement->finalisedBy ? 'by '.$statement->finalisedBy->name : '('.$statement->finalised_source.')' }} · hash <code>{{ substr($statement->content_hash, 0, 16) }}</code></span>@endif
    </div>

    <div class="card overflow-x-auto">
        <div class="card-header"><h2 class="card-title">Reconciliation with Hostaway</h2></div>
        <div class="px-4 py-3 text-sm">
            @if (! $statement->reconciled_at)
                <p class="text-slate-600">Not reconciled yet. Re-pulling fetches every reservation on this property's listings for the month, then compares Hostaway with the books.</p>
            @else
                <p class="text-slate-600">Last re-pull {{ \App\Support\Dubai::format($statement->reconciled_at, 'd M Y H:i') }}:
                    @if ($rec['pulled'] ?? false) {{ $rec['counts']['fetched'] ?? 0 }} fetched, {{ $rec['counts']['created'] ?? 0 }} new, {{ $rec['counts']['updated'] ?? 0 }} changed, {{ $rec['counts']['unchanged'] ?? 0 }} unchanged.
                    @else <span class="text-amber-700">not pulled ({{ $rec['pull_error'] ?? 'skipped' }}).</span>@endif
                    @if ($rec['expenses'] ?? null) Expenses &amp; Extras: {{ $rec['expenses']['created'] }} new, {{ $rec['expenses']['updated'] }} changed.@endif
                    @if ($rec['expenses_error'] ?? null)<span class="text-amber-700">Expenses not pulled ({{ $rec['expenses_error'] }}).</span>@endif
                </p>
                @if ($rec['differences'] ?? [])
                    <ul class="mt-2 list-disc pl-5 text-red-800">@foreach ($rec['differences'] as $d)<li>{{ $d['summary'] }}</li>@endforeach</ul>
                    <p class="mt-1 text-slate-600">Each difference is also on <a class="text-brand-600 hover:underline" href="{{ route('discrepancies.index') }}">Discrepancies</a>.</p>
                @else
                    <p class="mt-1 text-emerald-700">Hostaway and the books agree for every reservation.</p>
                @endif
            @endif
        </div>
        @can('manage-statements')
            @if ($statement->status === 'draft')
                <div class="border-t border-slate-100 px-4 py-3"><form method="POST" action="{{ route('property-statements.generate', [$property, $statement->period]) }}">@csrf<button class="btn btn-secondary">Re-pull Hostaway and reconcile</button></form></div>
            @endif
        @endcan
    </div>

    <div class="card overflow-x-auto">
        <div class="card-header"><h2 class="card-title">Reservations</h2></div>
        @include('property-statements._body', ['s' => $s, 'links' => true])
    </div>

    <div class="card overflow-x-auto">
        <div class="card-header"><h2 class="card-title">Expenses and extras</h2>
            <a class="text-sm text-brand-600 hover:underline" href="{{ route('owner-expenses.index', ['month' => $statement->period, 'property_id' => $property->id]) }}">Manage on the Owner expenses tab</a></div>
        @include('property-statements._expenses', ['s' => $s])
    </div>

    @if ($s['owner_balance'] ?? null)
        <div class="card overflow-x-auto">
            <div class="card-header"><h2 class="card-title">Owner balance carried forward</h2>
                <span class="text-sm text-slate-600">Earlier statements, adjustments to them, this month and payouts</span></div>
            @include('property-statements._balance', ['s' => $s])
        </div>
    @endif

    <div class="grid gap-4 lg:grid-cols-2">
        <div class="card overflow-x-auto">
            <div class="card-header"><h2 class="card-title">Summary</h2></div>
            @include('property-statements._summary', ['s' => $s])
        </div>
        <div class="card overflow-x-auto">
            <div class="card-header"><h2 class="card-title">Still to come from existing bookings</h2></div>
            @include('property-statements._future', ['s' => $s, 'links' => true])
        </div>
    </div>

    @can('manage-statements')
        <div class="card flex flex-wrap items-end justify-between gap-4 p-5">
            @if ($statement->status === 'draft')
                <p class="text-sm text-slate-600">{{ $ended ? 'Finalising freezes these figures and produces the PDF for the owner.' : 'This month has not ended yet. It can be finalised from the 1st of next month.' }}</p>
                @if ($ended)<form method="POST" action="{{ route('property-statements.finalise', $statement) }}">@csrf<button class="btn btn-primary">Finalise statement</button></form>@endif
            @else
                <form method="POST" action="{{ route('property-statements.reopen', $statement) }}" class="flex flex-wrap items-end gap-2">@csrf
                    <x-field name="reason" label="Reason for reopening" required />
                    <button class="btn btn-secondary">Reopen as draft</button>
                </form>
            @endif
        </div>
    @endcan
</x-layouts.app>
