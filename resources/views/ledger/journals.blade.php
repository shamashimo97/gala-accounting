@php
    use App\Models\JournalEntry;
    use App\Support\Money;
@endphp
<x-layouts.app title="Journals">
    <x-slot:subtitle>Every entry in both sets of books. Entries are never edited or deleted: a correction is a reversal and a new entry.</x-slot:subtitle>
    <x-slot:actions>
        @can('post-journals')<a class="btn btn-primary" href="{{ route('ledger.create') }}">Manual journal</a>@endcan
    </x-slot:actions>

    <form method="GET" class="flex flex-wrap items-end gap-3">
        <div class="w-40">
            <label class="label" for="book">Books</label>
            <select class="input" id="book" name="book">
                <option value="">Both</option>
                <option value="gala" @selected(($filters['book'] ?? '') === 'gala')>Gala Guests</option>
                <option value="landlord" @selected(($filters['book'] ?? '') === 'landlord')>Landlords</option>
            </select>
        </div>
        <div class="w-56">
            <label class="label" for="landlord_id">Landlord</label>
            <select class="input" id="landlord_id" name="landlord_id">
                <option value="">All landlords</option>
                @foreach ($landlords as $landlord)<option value="{{ $landlord->id }}" @selected((string) ($filters['landlord_id'] ?? '') === (string) $landlord->id)>{{ $landlord->code }} · {{ $landlord->legal_name }}</option>@endforeach
            </select>
        </div>
        <div class="w-52">
            <label class="label" for="stage">Stage</label>
            <select class="input" id="stage" name="stage">
                <option value="">All stages</option>
                @foreach (JournalEntry::STAGES as $code => $label)<option value="{{ $code }}" @selected(($filters['stage'] ?? '') === $code)>{{ $code }} · {{ $label }}</option>@endforeach
            </select>
        </div>
        <div class="w-36">
            <label class="label" for="kind">Kind</label>
            <select class="input" id="kind" name="kind">
                <option value="">Posted and memo</option>
                <option value="posted" @selected(($filters['kind'] ?? '') === 'posted')>Posted</option>
                <option value="memo" @selected(($filters['kind'] ?? '') === 'memo')>Memo</option>
            </select>
        </div>
        <div class="w-40">
            <label class="label" for="reversals">Reversals</label>
            <select class="input" id="reversals" name="reversals">
                <option value="">Show all</option>
                <option value="only" @selected(($filters['reversals'] ?? '') === 'only')>Only reversed and reversals</option>
                <option value="hide" @selected(($filters['reversals'] ?? '') === 'hide')>Hide them</option>
            </select>
        </div>
        <div class="w-40">
            <label class="label" for="month">Month</label>
            <input class="input" type="month" id="month" name="month" value="{{ $filters['month'] ?? '' }}">
        </div>
        <div class="w-48">
            <label class="label" for="q">Entry no. or reservation</label>
            <input class="input" id="q" name="q" value="{{ $filters['q'] ?? '' }}">
        </div>
        @if ($filters['pair_id'] ?? null)<input type="hidden" name="pair_id" value="{{ $filters['pair_id'] }}">@endif
        <button class="btn btn-secondary">Filter</button>
        @if (array_filter($filters))<a class="btn btn-secondary" href="{{ route('ledger.journals') }}">Clear</a>@endif
    </form>

    @if ($filters['pair_id'] ?? null)
        <p class="text-sm text-slate-600">Showing the two sides of pair <code>{{ $filters['pair_id'] }}</code>.</p>
    @endif

    <div class="card overflow-x-auto">
        <table class="table">
            <thead><tr><th>Entry</th><th>Date</th><th>Books</th><th>Stage</th><th>Description</th><th>Reservation</th><th class="text-right">Amount</th><th></th></tr></thead>
            <tbody>
            @forelse ($entries as $entry)
                <tr>
                    <td class="whitespace-nowrap"><a class="font-medium text-brand-600 hover:underline" href="{{ route('ledger.entry', $entry) }}">{{ $entry->ref }}</a></td>
                    <td class="whitespace-nowrap">{{ $entry->entry_date->format('d M Y') }}</td>
                    <td class="whitespace-nowrap">{{ $entry->bookLabel() }}</td>
                    <td class="whitespace-nowrap">@if ($entry->stage)<span title="{{ $entry->stageLabel() }}">{{ $entry->stage }}</span> <span class="text-xs text-slate-500">{{ $entry->stageLabel() }}</span>@endif</td>
                    <td>{{ $entry->description }}</td>
                    <td class="whitespace-nowrap">@if ($entry->reservation)<a class="text-brand-600 hover:underline" href="{{ route('reservations.show', $entry->reservation) }}#lifecycle">{{ $entry->reservation->hostaway_reservation_id }}</a>@endif</td>
                    <td class="text-right tabular-nums">{{ Money::format($entry->kind === 'memo' ? ($entry->amount ?? 0) : ($entry->total ?? 0)) }}</td>
                    <td class="whitespace-nowrap">
                        @if ($entry->kind === 'memo')<span class="badge bg-slate-100 text-slate-700">Memo</span>@endif
                        @if ($entry->reverses_id)<span class="badge bg-amber-100 text-amber-800">Reverses {{ $entry->reverses->ref }}</span>@endif
                        @if ($entry->reversal)<span class="badge bg-amber-100 text-amber-800">Reversed</span>@endif
                        @if ($entry->pair_id)<a class="text-xs text-brand-600 hover:underline" href="{{ route('ledger.journals', ['pair_id' => $entry->pair_id]) }}">Pair</a>@endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="8" class="text-slate-500">No journal entries match. Entries are written when a booking syncs, reaches its date of supply, and converts.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>

    {{ $entries->links() }}
</x-layouts.app>
