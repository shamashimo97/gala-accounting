@php use App\Support\Money; @endphp
<x-layouts.app :title="'Journal '.$entry->ref">
    <x-slot:subtitle>
        {{ $entry->stage }} · {{ $entry->stageLabel() }}.
        @if ($sides->count() > 1) Both sides of the pair are shown: they were posted together and can only be reversed together. @endif
    </x-slot:subtitle>
    <x-slot:actions>
        <a class="btn btn-secondary" href="{{ route('ledger.journals', $entry->pair_id ? ['pair_id' => $entry->pair_id] : []) }}">Back to journals</a>
    </x-slot:actions>

    <div @class(['grid gap-4', 'lg:grid-cols-2' => $sides->count() > 1])>
        @foreach ($sides as $side)
            <div class="card overflow-x-auto">
                <div class="card-header">
                    <h2 class="card-title">{{ $side->bookLabel() }} · {{ $side->ref }}</h2>
                    <div class="flex gap-1">
                        @if ($side->kind === 'memo')<span class="badge bg-slate-100 text-slate-700">Memo: not in the trial balance</span>@endif
                        @if ($side->reversal)<span class="badge bg-amber-100 text-amber-800">Reversed</span>@endif
                    </div>
                </div>
                <dl class="grid grid-cols-[9rem_1fr] gap-x-4 gap-y-1 px-4 py-3 text-sm">
                    <dt class="text-slate-500">Date</dt><dd>{{ $side->entry_date->format('d M Y') }}</dd>
                    <dt class="text-slate-500">Description</dt><dd>{{ $side->description }}</dd>
                    @if ($side->kind === 'memo' && $side->amount !== null)<dt class="text-slate-500">Amount noted</dt><dd class="tabular-nums">{{ Money::format($side->amount) }}</dd>@endif
                    @if ($side->reservation)<dt class="text-slate-500">Reservation</dt><dd><a class="text-brand-600 hover:underline" href="{{ route('reservations.show', $side->reservation) }}#lifecycle">{{ $side->reservation->hostaway_reservation_id }}</a></dd>@endif
                    @if ($side->document)<dt class="text-slate-500">Document</dt><dd><a class="text-brand-600 hover:underline" href="{{ route('documents.show', $side->document) }}">{{ $side->document->serial }}</a></dd>@endif
                    @if ($side->reverses)<dt class="text-slate-500">Reverses</dt><dd><a class="text-brand-600 hover:underline" href="{{ route('ledger.entry', $side->reverses) }}">{{ $side->reverses->ref }}</a></dd>@endif
                    @if ($side->reversal)<dt class="text-slate-500">Reversed by</dt><dd><a class="text-brand-600 hover:underline" href="{{ route('ledger.entry', $side->reversal) }}">{{ $side->reversal->ref }}</a></dd>@endif
                    @foreach (['memo' => 'Reason', 'bank_reference' => 'Bank reference', 'override_reason' => 'Override reason', 'date_of_supply' => 'Date of supply', 'reposts' => 'Re-post of'] as $key => $label)
                        @if (filled($side->details[$key] ?? null))<dt class="text-slate-500">{{ $label }}</dt><dd>{{ $side->details[$key] }}</dd>@endif
                    @endforeach
                    <dt class="text-slate-500">Recorded</dt><dd>{{ \App\Support\Dubai::format($side->created_at, 'd M Y H:i') }} · {{ $side->createdBy?->name ?? $side->source }}</dd>
                </dl>
                @if ($side->kind === 'posted')
                    <table class="table">
                        <thead><tr><th>Account</th><th class="text-right">Debit</th><th class="text-right">Credit</th><th>Tax code</th></tr></thead>
                        <tbody>
                        @foreach ($side->lines as $line)
                            <tr>
                                <td>
                                    <a class="text-brand-600 hover:underline" href="{{ route('ledger.account', [$line->account] + array_filter(['landlord_id' => $side->landlord_id ?? $line->landlord_id])) }}">{{ $line->account->code }} {{ $line->account->name }}</a>
                                    @if ($line->landlord) – {{ $line->landlord->code }}@endif
                                    @if ($line->channel) – {{ $line->channel->name }}@endif
                                    @if ($line->description)<div class="text-xs text-slate-500">{{ $line->description }}</div>@endif
                                </td>
                                <td class="text-right tabular-nums">{{ (float) $line->debit ? Money::format($line->debit) : '' }}</td>
                                <td class="text-right tabular-nums">{{ (float) $line->credit ? Money::format($line->credit) : '' }}</td>
                                <td>{{ $line->tax_code }}</td>
                            </tr>
                        @endforeach
                        <tr class="font-medium">
                            <td>Total</td>
                            <td class="text-right tabular-nums">{{ Money::format(Money::decimal($side->lines->sum(fn ($l) => Money::fils($l->debit)))) }}</td>
                            <td class="text-right tabular-nums">{{ Money::format(Money::decimal($side->lines->sum(fn ($l) => Money::fils($l->credit)))) }}</td>
                            <td></td>
                        </tr>
                        </tbody>
                    </table>
                @endif
            </div>
        @endforeach
    </div>
</x-layouts.app>
