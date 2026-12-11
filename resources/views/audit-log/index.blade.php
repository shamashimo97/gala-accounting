<x-layouts.app title="Audit log">
    <x-slot:subtitle>Append-only record of who changed what, when and from where. Times are Dubai time.</x-slot:subtitle>

    <form method="GET" class="card flex flex-wrap items-end gap-4 p-5">
        <div>
            <label class="label" for="source">Source</label>
            <select class="input w-36" id="source" name="source">
                <option value="">All</option>
                @foreach ($sources as $source)
                    <option value="{{ $source->value }}" @selected(($filters['source'] ?? '') === $source->value)>{{ $source->value }}</option>
                @endforeach
            </select>
        </div>
        <div>
            <label class="label" for="user_id">User</label>
            <select class="input w-48" id="user_id" name="user_id">
                <option value="">All</option>
                @foreach ($users as $user)
                    <option value="{{ $user->id }}" @selected((int) ($filters['user_id'] ?? 0) === $user->id)>{{ $user->name }}</option>
                @endforeach
            </select>
        </div>
        <div>
            <label class="label" for="event">Event starts with</label>
            <input class="input w-44" id="event" name="event" value="{{ $filters['event'] ?? '' }}" placeholder="updated, auth.">
        </div>
        <div>
            <label class="label" for="from">From</label>
            <input class="input" id="from" type="date" name="from" value="{{ $filters['from'] ?? '' }}">
        </div>
        <div>
            <label class="label" for="to">To</label>
            <input class="input" id="to" type="date" name="to" value="{{ $filters['to'] ?? '' }}">
        </div>
        <button class="btn btn-secondary">Filter</button>
    </form>

    <div class="card overflow-x-auto">
        <table class="table">
            <thead><tr><th>When</th><th>Who</th><th>Source</th><th>Event</th><th>Record</th><th>Before</th><th>After</th></tr></thead>
            <tbody>
            @forelse ($logs as $log)
                <tr>
                    <td class="whitespace-nowrap text-slate-500">@dubai($log->created_at, 'd M Y H:i:s')</td>
                    <td class="whitespace-nowrap">{{ $log->user?->name ?? 'System' }}</td>
                    <td><span class="badge bg-slate-100 text-slate-600">{{ $log->source->value }}</span></td>
                    <td class="font-medium whitespace-nowrap text-slate-900">{{ $log->event }}</td>
                    <td class="whitespace-nowrap">{{ $log->auditable_type ? class_basename($log->auditable_type).' #'.$log->auditable_id : '' }}</td>
                    @foreach ([$log->before, $log->after ?? $log->meta] as $payload)
                        <td class="max-w-xs font-mono text-xs break-words text-slate-600">
                            @foreach ($payload ?? [] as $field => $val)
                                <div><span class="text-slate-400">{{ $field }}:</span> {{ is_scalar($val) || $val === null ? var_export($val, true) : json_encode($val) }}</div>
                            @endforeach
                        </td>
                    @endforeach
                </tr>
            @empty
                <tr><td colspan="7" class="text-slate-500">No entries match these filters.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    {{ $logs->links() }}
</x-layouts.app>
