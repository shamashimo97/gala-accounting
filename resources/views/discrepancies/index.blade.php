<x-layouts.app title="Discrepancies">
    <x-slot:subtitle>{{ $activeCount }} open or under investigation. An open high-severity discrepancy blocks conversion of its reservation and locking of its month.</x-slot:subtitle>

    @if ($plays->isNotEmpty())
        <div class="card p-5">
            <div class="flex flex-wrap items-baseline justify-between gap-3">
                <div>
                    <div class="text-xs font-medium tracking-wide text-slate-500 uppercase">Road to zero</div>
                    <div class="mt-1 text-2xl font-semibold text-slate-900 tabular-nums">{{ number_format($activeCount) }} open</div>
                </div>
                <p class="max-w-xl text-xs text-slate-500">Work top to bottom: allocating bank credits closes most "money expected" items by itself, and re-pulling Hostaway closes most statement differences.</p>
            </div>
            <div class="mt-4 grid gap-3 md:grid-cols-2 xl:grid-cols-3">
                @foreach ($plays as $play)
                    <a href="{{ $play['url'] }}" class="group rounded-2xl border border-slate-200 p-4 hover:border-brand-500 hover:bg-brand-50/40">
                        <div class="flex items-start justify-between gap-3">
                            <div class="text-sm font-medium text-slate-900">{{ $play['label'] }}</div>
                            <div class="text-lg font-semibold tabular-nums text-slate-900">{{ $play['count'] }}</div>
                        </div>
                        <div class="mt-2 flex items-center gap-2 text-xs">
                            <span @class(['badge', 'bg-orange-100 text-orange-800' => $play['actor'] === 'You', 'bg-sky-100 text-sky-800' => $play['actor'] === 'Accountant', 'bg-slate-100 text-slate-700' => $play['actor'] === 'System'])>{{ $play['actor'] }}</span>
                            <span class="font-medium text-brand-700 group-hover:underline">{{ $play['action'] }} →</span>
                        </div>
                        @if ($play['why'])<div class="mt-1 text-xs text-slate-500">{{ $play['why'] }}</div>@endif
                    </a>
                @endforeach
            </div>
        </div>
    @endif

    <form method="GET" class="flex flex-wrap items-end gap-3">
        <div class="w-48">
            <label class="label" for="status">Status</label>
            <select class="input" id="status" name="status">
                <option value="active" @selected($status === 'active')>Open and investigating</option>
                <option value="all" @selected($status === 'all')>All</option>
                @foreach ($statuses as $option)<option value="{{ $option->value }}" @selected($status === $option->value)>{{ $option->label() }}</option>@endforeach
            </select>
        </div>
        <div class="w-80">
            <label class="label" for="type">Type</label>
            <select class="input" id="type" name="type">
                <option value="">All types</option>
                @foreach (\App\Models\Discrepancy::TYPES as $key => $label)<option value="{{ $key }}" @selected($type === $key)>{{ $label }}</option>@endforeach
            </select>
        </div>
        <div class="w-64">
            <label class="label" for="check">Check</label>
            <select class="input" id="check" name="check">
                <option value="">All checks</option>
                @foreach (\App\Services\Reconciliation\ReconciliationRunner::CHECKS as $key => $label)<option value="{{ $key }}" @selected($check === $key)>{{ $label }}</option>@endforeach
            </select>
        </div>
        <button class="btn btn-secondary">Filter</button>
    </form>

    <div class="card overflow-x-auto">
        <table class="table">
            <thead><tr><th>Detected</th><th>Discrepancy</th><th>About</th><th>Severity</th><th>Status</th><th>Next step</th><th></th></tr></thead>
            <tbody>
            @forelse ($discrepancies as $discrepancy)
                <tr>
                    <td class="whitespace-nowrap">@dubai($discrepancy->detected_at)</td>
                    <td>
                        <div class="font-medium text-slate-900">{{ $discrepancy->typeLabel() }}</div>
                        <div class="text-slate-600">{{ $discrepancy->summary }}</div>
                        @if ($discrepancy->resolution_note)
                            <div class="mt-1 text-xs text-slate-500">Note: {{ $discrepancy->resolution_note }}{{ $discrepancy->resolvedBy ? ' · '.$discrepancy->resolvedBy->name : '' }}</div>
                        @endif
                    </td>
                    <td class="whitespace-nowrap">
                        @if (! $discrepancy->reservation)
                            @if ($discrepancy->link)<a class="text-brand-600 hover:underline" href="{{ url($discrepancy->link) }}">Open source</a>@endif
                            <div class="text-xs text-slate-500">{{ collect([$discrepancy->landlord?->code, $discrepancy->period])->filter()->implode(' · ') }}</div>
                        @endif
                        @if ($discrepancy->reservation)
                            <a class="text-brand-600 hover:underline" href="{{ route('reservations.show', $discrepancy->reservation) }}">{{ $discrepancy->reservation->hostaway_reservation_id }}</a>
                            <div class="text-xs text-slate-500">{{ $discrepancy->reservation->property()?->official_name ?? 'Unmapped listing' }} · {{ $discrepancy->reservation->check_in->format('d M Y') }}</div>
                        @endif
                    </td>
                    <td><span @class(['badge', 'bg-red-100 text-red-800' => $discrepancy->severity === 'high', 'bg-amber-100 text-amber-800' => $discrepancy->severity !== 'high'])>{{ ucfirst($discrepancy->severity) }}</span></td>
                    <td>
                        <span @class(['badge', 'bg-red-100 text-red-800' => $discrepancy->status->isActive(), 'bg-slate-100 text-slate-600' => ! $discrepancy->status->isActive()])>{{ $discrepancy->status->label() }}</span>
                        <div class="text-xs text-slate-500">{{ $discrepancy->owner?->name }}</div>
                    </td>
                    <td class="whitespace-nowrap">
                        @if ($step = $steps[$discrepancy->id] ?? null)
                            @if ($discrepancy->status->isActive())
                                <a class="btn {{ $step['label'] === 'Allocate to reservation' ? 'btn-primary' : 'btn-secondary' }} px-3 py-1.5 text-xs" href="{{ $step['url'] }}">{{ $step['label'] }}</a>
                                @if ($step['hint'])<div class="mt-1 max-w-56 truncate text-xs text-slate-500" title="{{ $step['hint'] }}">{{ $step['hint'] }}</div>@endif
                            @endif
                        @endif
                    </td>
                    <td>
                        @can('resolve-discrepancies')
                            <form method="POST" action="{{ route('discrepancies.update', $discrepancy) }}" class="flex justify-end gap-2">
                                @csrf @method('PUT')
                                <select class="input w-36" name="status" aria-label="New status for discrepancy {{ $discrepancy->id }}">
                                    @foreach ($statuses as $option)<option value="{{ $option->value }}" @selected($discrepancy->status === $option)>{{ $option->label() }}</option>@endforeach
                                </select>
                                <input class="input w-56" name="resolution_note" placeholder="Note (required to close)" aria-label="Note for discrepancy {{ $discrepancy->id }}">
                                <button class="btn btn-secondary">Save</button>
                            </form>
                        @endcan
                    </td>
                </tr>
            @empty
                <tr><td colspan="7" class="text-slate-500">Nothing here. Every synced breakdown ties.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>

    {{ $discrepancies->links() }}
</x-layouts.app>
