@php use App\Support\Money; @endphp
<x-layouts.app :title="$import->original_name">
    <x-slot:subtitle>
        {{ $import->kind === 'bank' ? 'Bank statement' : $import->channel?->name.' payout statement' }} ·
        {{ $import->from_date?->format('d M Y') }} to {{ $import->to_date?->format('d M Y') }} · {{ $import->rows }} lines ·
        imported @dubai($import->created_at) by {{ $import->importedBy?->name ?? $import->source }}
    </x-slot:subtitle>
    <x-slot:actions><a class="btn btn-secondary" href="{{ route('reconciliation.index') }}">Reconciliation</a></x-slot:actions>

    @if ($import->kind === 'channel_payout')
        @php
            $unrecorded = $payoutLines->whereNotNull('reservation_id')->whereNull('journal_entry_id')->pluck('reservation_id')->unique()->count();
            $unmatched = $payoutLines->whereNull('reservation_id')->count();
        @endphp
        <div class="card flex flex-wrap items-center justify-between gap-3 p-5 text-sm">
            <p class="text-slate-600">
                {{ $payoutLines->whereNotNull('reservation_id')->count() }} of {{ $payoutLines->count() }} lines matched a reservation.
                @if ($unmatched) <span class="text-amber-800">{{ $unmatched }} matched nothing and will show as discrepancies.</span> @endif
                @if ($unrecorded) {{ $unrecorded }} reservation(s) have no payout in the ledger yet. @endif
            </p>
            @can('record-payouts')
                @if ($unrecorded)
                    <form method="POST" action="{{ route('reconciliation.imports.record', $import) }}">@csrf
                        <button class="btn btn-primary">Record {{ $unrecorded }} payout(s) in the ledger</button>
                    </form>
                @endif
            @endcan
        </div>

        <div class="card overflow-x-auto">
            <table class="table">
                <thead><tr><th>Line</th><th>Paid</th><th>Booking reference</th><th>Payout batch</th><th class="text-right">Amount</th><th>Reservation</th><th>Ledger</th></tr></thead>
                <tbody>
                @foreach ($payoutLines as $line)
                    <tr>
                        <td class="text-slate-500">{{ $line->line_no }}</td>
                        <td class="whitespace-nowrap">{{ $line->payout_date->format('d M Y') }}</td>
                        <td class="font-mono text-xs">{{ $line->reference }}</td>
                        <td class="font-mono text-xs">{{ $line->payout_reference ?? '—' }}</td>
                        <td class="text-right tabular-nums">{{ Money::format($line->amount) }}</td>
                        <td>
                            @if ($line->reservation)
                                <a class="text-brand-600 hover:underline" href="{{ route('reservations.show', $line->reservation) }}#lifecycle">{{ $line->reservation->hostaway_reservation_id }}</a>
                                <span class="text-xs text-slate-500">expected {{ Money::format($line->reservation->expected_payout) }}</span>
                            @else
                                <span class="badge bg-amber-100 text-amber-800">No match</span>
                            @endif
                        </td>
                        <td>
                            @if ($line->journalEntry)<a class="text-brand-600 hover:underline" href="{{ route('ledger.entry', $line->journal_entry_id) }}">{{ $line->journalEntry->ref }}</a>
                            @elseif ($line->reservation)<span class="text-xs text-slate-500">Not recorded</span>@endif
                        </td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
    @else
        <div class="card p-5 text-sm text-slate-600">
            {{ $bankLines->whereNotNull('match_type')->count() }} of {{ $bankLines->count() }} movements are matched.
            Unmatched movements show as discrepancies after the next run of the checks; they are matched again automatically whenever something new is recorded.
        </div>

        <div class="card overflow-x-auto">
            <table class="table">
                <thead><tr><th>Line</th><th>Date</th><th>Description</th><th class="text-right">Money in</th><th class="text-right">Money out</th><th>Matched to</th></tr></thead>
                <tbody>
                @foreach ($bankLines as $line)
                    <tr>
                        <td class="text-slate-500">{{ $line->line_no }}</td>
                        <td class="whitespace-nowrap">{{ $line->booked_on->format('d M Y') }}</td>
                        <td>{{ $line->description }}@if ($line->reference)<div class="font-mono text-xs text-slate-500">{{ $line->reference }}</div>@endif</td>
                        <td class="text-right tabular-nums">{{ (float) $line->amount > 0 ? Money::format($line->amount) : '' }}</td>
                        <td class="text-right tabular-nums">{{ (float) $line->amount < 0 ? Money::format(ltrim($line->amount, '-')) : '' }}</td>
                        <td>@if ($line->match_type){{ $line->matchLabel() }}@else<span class="badge bg-amber-100 text-amber-800">Not matched</span>@endif</td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
    @endif
</x-layouts.app>
