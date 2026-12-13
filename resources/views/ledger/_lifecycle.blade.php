@php
    use App\Models\JournalEntry;
    use App\Support\Money;

    // $journal: this reservation's entries, oldest first, with lines.account loaded.
    $main = ['S0', 'S1', 'S2', 'S3a', 'S3b', 'S3c', 'S3d', 'S4', 'S8'];
    $standing = $journal->filter(fn ($e) => $e->reverses_id === null && $e->reversal === null)->pluck('stage')->unique();
    $groups = $journal->groupBy(fn ($e) => $e->pair_id ?? 'e'.$e->id);
@endphp
<div class="card overflow-x-auto" id="lifecycle">
    <div class="card-header"><h2 class="card-title">Lifecycle and journals</h2></div>

    <ol class="flex flex-wrap gap-2 px-4 py-3 text-xs" aria-label="Stages reached">
        @foreach ($main as $stage)
            <li @class(['rounded-full px-2.5 py-1 font-medium', 'bg-emerald-100 text-emerald-800' => $standing->contains($stage), 'bg-slate-100 text-slate-500' => ! $standing->contains($stage)])>
                {{ $stage }} · {{ JournalEntry::STAGES[$stage] }}@if ($standing->contains($stage)) <span class="sr-only">(done)</span>@endif
            </li>
        @endforeach
    </ol>
    <p class="px-4 pb-3 text-xs text-slate-500">S4 (channel payout) and S8 (payout to the landlord) are recorded per bank movement, so they may not appear against a single reservation.</p>

    @can('record-payouts')
        @if ($standing->contains('S2') && ! $standing->contains('S4'))
            <form method="POST" action="{{ route('reservations.channel-payout', $reservation) }}" class="flex flex-wrap items-end gap-3 border-t border-slate-100 px-4 py-3">@csrf
                <div class="w-40"><label class="label" for="cp_amount">Channel payout received</label><input class="input" id="cp_amount" name="amount" inputmode="decimal" required></div>
                <div class="w-44"><label class="label" for="cp_date">Date in bank</label><input class="input" type="date" id="cp_date" name="date" value="{{ \App\Support\Dubai::today()->toDateString() }}" required></div>
                <div class="w-52"><label class="label" for="cp_ref">Bank reference</label><input class="input" id="cp_ref" name="bank_reference" required></div>
                <button class="btn btn-secondary">Record</button>
            </form>
        @endif
    @endcan

    <table class="table">
        <thead><tr><th>Date</th><th>Stage</th><th>Gala Guests' books</th><th>Landlord's books</th></tr></thead>
        <tbody>
        @forelse ($groups as $sides)
            @php $first = $sides->first(); @endphp
            <tr @class(['align-top', 'text-slate-400' => $first->reversal !== null || $first->reverses_id !== null])>
                <td class="whitespace-nowrap">{{ $first->entry_date->format('d M Y') }}</td>
                <td class="whitespace-nowrap">{{ $first->stage }} <span class="text-xs">{{ $first->stageLabel() }}</span>
                    @if ($first->reverses_id)<div><span class="badge bg-amber-100 text-amber-800">Reversal</span></div>@elseif ($first->reversal)<div><span class="badge bg-amber-100 text-amber-800">Reversed</span></div>@endif
                </td>
                @foreach (['gala', 'landlord'] as $book)
                    @php $side = $sides->firstWhere('book', $book); @endphp
                    <td>
                        @if ($side)
                            <a class="font-medium text-brand-600 hover:underline" href="{{ route('ledger.entry', $side) }}">{{ $side->ref }}</a>
                            @if ($side->kind === 'memo')
                                <span class="badge bg-slate-100 text-slate-700">Memo</span>
                                <div class="text-xs">{{ $side->description }}@if ($side->amount !== null) · {{ Money::format($side->amount) }}@endif</div>
                            @else
                                <ul class="mt-1 space-y-0.5 text-xs tabular-nums">
                                    @foreach ($side->lines as $line)
                                        <li>{{ (float) $line->debit ? 'Dr' : 'Cr' }} {{ $line->account->name }} {{ Money::format((float) $line->debit ? $line->debit : $line->credit) }}</li>
                                    @endforeach
                                </ul>
                            @endif
                        @else
                            <span class="text-xs text-slate-400">No entry on this side</span>
                        @endif
                    </td>
                @endforeach
            </tr>
        @empty
            <tr><td colspan="4" class="text-slate-500">No journal entries yet. They start when the booking gets its pro forma.</td></tr>
        @endforelse
        </tbody>
    </table>
</div>
