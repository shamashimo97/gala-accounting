<x-layouts.app title="Reservations">
    <x-slot:subtitle>{{ number_format($totals['all']) }} synced from Hostaway · {{ number_format($totals['flagged']) }} with a breakdown that does not tie</x-slot:subtitle>

    <form method="GET" class="flex flex-wrap items-end gap-3">
        <div class="w-56">
            <label class="label" for="q">Search</label>
            <input class="input" id="q" name="q" value="{{ $filters['q'] ?? '' }}" placeholder="Guest, code or Hostaway ID">
        </div>
        <div class="w-40">
            <label class="label" for="status">Status</label>
            <select class="input" id="status" name="status">
                <option value="">All</option>
                @foreach ($statuses as $option)<option value="{{ $option->value }}" @selected(($filters['status'] ?? '') === $option->value)>{{ $option->label() }}</option>@endforeach
            </select>
        </div>
        <div class="w-40">
            <label class="label" for="channel">Channel</label>
            <select class="input" id="channel" name="channel">
                <option value="">All</option>
                @foreach ($channels as $channel)<option value="{{ $channel->id }}" @selected((string) ($filters['channel'] ?? '') === (string) $channel->id)>{{ $channel->name }}</option>@endforeach
            </select>
        </div>
        <div class="w-40">
            <label class="label" for="breakdown">Breakdown</label>
            <select class="input" id="breakdown" name="breakdown">
                <option value="">All</option>
                <option value="ties" @selected(($filters['breakdown'] ?? '') === 'ties')>Ties</option>
                <option value="flagged" @selected(($filters['breakdown'] ?? '') === 'flagged')>Flagged</option>
            </select>
        </div>
        <div class="w-36">
            <label class="label" for="mapping">Listing</label>
            <select class="input" id="mapping" name="mapping">
                <option value="">All</option>
                <option value="mapped" @selected(($filters['mapping'] ?? '') === 'mapped')>Mapped</option>
                <option value="unmapped" @selected(($filters['mapping'] ?? '') === 'unmapped')>Unmapped</option>
            </select>
        </div>
        <div class="w-40">
            <label class="label" for="from">Check-in from</label>
            <input class="input" id="from" type="date" name="from" value="{{ $filters['from'] ?? '' }}">
        </div>
        <div class="w-40">
            <label class="label" for="to">Check-in to</label>
            <input class="input" id="to" type="date" name="to" value="{{ $filters['to'] ?? '' }}">
        </div>
        <button class="btn btn-secondary">Filter</button>
    </form>

    <div class="card overflow-x-auto">
        <table class="table">
            <thead><tr><th>Check-in</th><th>Guest</th><th>Property</th><th>Channel</th><th>Nights</th><th class="text-right">Guest paid</th><th class="text-right">Expected payout</th><th>Status</th><th>Breakdown</th></tr></thead>
            <tbody>
            @forelse ($reservations as $reservation)
                <tr>
                    <td class="whitespace-nowrap">
                        <a class="font-medium text-brand-600 hover:underline" href="{{ route('reservations.show', $reservation) }}">{{ $reservation->check_in->format('d M Y') }}</a>
                        <div class="font-mono text-xs text-slate-500">{{ $reservation->hostaway_reservation_id }}</div>
                    </td>
                    <td>{{ $reservation->guest_name ?? '—' }}</td>
                    <td>
                        @if ($reservation->property())
                            {{ $reservation->property()->official_name }}
                            <div class="text-xs text-slate-500">{{ $reservation->property()->landlord->code }}</div>
                        @else
                            <span class="badge bg-red-100 text-red-800">Unmapped listing</span>
                            <div class="text-xs text-slate-500">{{ $reservation->listing?->name ?? $reservation->hostaway_listing_id }}</div>
                        @endif
                    </td>
                    <td>{{ $reservation->channel->name }}<div class="font-mono text-xs text-slate-500">{{ $reservation->channel_confirmation_code }}</div></td>
                    <td class="tabular-nums">{{ $reservation->nights }}</td>
                    <td class="text-right whitespace-nowrap tabular-nums">{{ $reservation->currency }} {{ \App\Support\Money::format($reservation->total_guest_paid) }}</td>
                    <td class="text-right whitespace-nowrap tabular-nums">{{ $reservation->expected_payout !== null ? \App\Support\Money::format($reservation->expected_payout) : '—' }}</td>
                    <td><span @class(['badge', 'bg-emerald-100 text-emerald-800' => $reservation->status->value === 'confirmed', 'bg-slate-100 text-slate-600' => $reservation->status->value !== 'confirmed'])>{{ $reservation->status->label() }}</span></td>
                    <td>
                        @if ($reservation->breakdown_status === 'ties')
                            <span class="badge bg-emerald-100 text-emerald-800">Ties</span>
                        @elseif ($reservation->breakdown_status === 'flagged')
                            <span class="badge bg-red-100 text-red-800">Flagged</span>
                        @else
                            <span class="text-slate-400">—</span>
                        @endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="9" class="text-slate-500">No reservations match. Run a sync from the Hostaway sync screen.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>

    {{ $reservations->links() }}
</x-layouts.app>
