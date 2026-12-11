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
                <div class="flex justify-between gap-4"><dt class="text-slate-500">Channel</dt><dd>{{ $reservation->channel->name }} <span class="text-xs text-slate-500">({{ $reservation->hostaway_channel_name }} {{ $reservation->hostaway_channel_id }})</span></dd></div>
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
