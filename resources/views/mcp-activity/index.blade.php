<x-layouts.app title="MCP activity">
    <x-slot:subtitle>Every call made through the MCP server (AI assistants and scripts), newest first. Secrets and file contents are never stored. Times are Dubai time.</x-slot:subtitle>

    <form method="GET" class="card flex flex-wrap items-end gap-4 p-5">
        <div>
            <label class="label" for="token">Token</label>
            <select class="input w-48" id="token" name="token">
                <option value="">All</option>
                @foreach ($tokens as $token)
                    <option value="{{ $token->id }}" @selected((int) ($filters['token'] ?? 0) === $token->id)>{{ $token->name }}</option>
                @endforeach
            </select>
        </div>
        <div>
            <label class="label" for="tool">Tool starts with</label>
            <input class="input w-48" id="tool" name="tool" value="{{ $filters['tool'] ?? '' }}" placeholder="bank_, list_">
        </div>
        <div>
            <label class="label" for="outcome">Outcome</label>
            <select class="input w-36" id="outcome" name="outcome">
                <option value="">All</option>
                @foreach ($outcomes as $outcome)
                    <option value="{{ $outcome }}" @selected(($filters['outcome'] ?? '') === $outcome)>{{ $outcome }}</option>
                @endforeach
            </select>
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
            <thead><tr><th>When</th><th>Token</th><th>Call</th><th>Outcome</th><th>Summary</th><th>Arguments</th><th class="text-right">ms</th></tr></thead>
            <tbody>
            @forelse ($rows as $row)
                <tr>
                    <td class="whitespace-nowrap text-slate-500">@dubai($row->created_at, 'd M Y H:i:s')</td>
                    <td class="whitespace-nowrap">{{ $row->token?->name ?? '–' }}<div class="text-xs text-slate-500">{{ $row->user?->name }}</div></td>
                    <td class="font-medium whitespace-nowrap text-slate-900">{{ $row->tool ?? $row->method }}</td>
                    <td>
                        @php($colour = ['ok' => 'bg-emerald-50 text-emerald-700', 'preview' => 'bg-sky-50 text-sky-700', 'error' => 'bg-amber-50 text-amber-700', 'denied' => 'bg-red-50 text-red-700'][$row->outcome] ?? 'bg-slate-100 text-slate-600')
                        <span class="badge {{ $colour }}">{{ $row->outcome }}</span>
                    </td>
                    <td class="max-w-sm text-slate-600">{{ $row->summary }}</td>
                    <td class="max-w-sm font-mono text-xs break-words text-slate-600">
                        @foreach ($row->request ?? [] as $field => $val)
                            <div><span class="text-slate-400">{{ $field }}:</span> {{ \Illuminate\Support\Str::limit(is_scalar($val) || $val === null ? var_export($val, true) : json_encode($val), 200) }}</div>
                        @endforeach
                    </td>
                    <td class="text-right text-slate-500 tabular-nums">{{ $row->duration_ms }}</td>
                </tr>
            @empty
                <tr><td colspan="7" class="text-slate-500">No MCP calls match these filters.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    {{ $rows->links() }}
</x-layouts.app>
