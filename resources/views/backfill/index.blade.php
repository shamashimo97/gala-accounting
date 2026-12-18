<x-layouts.app title="Backfill">
    <x-slot:subtitle>Replays the books day by day from {{ \App\Services\Backfill\Backfill::START }}, as if the system had been live: pro formas, tax invoices dated on their conversion day, and every journal on its own date. Run a dry run first; a commit needs a passing dry run of the same range from the last two hours.</x-slot:subtitle>

    <div class="card p-5">
        <h2 class="card-title">Readiness</h2>
        <p class="mt-1 text-sm text-slate-600">{{ $readiness['counts']['reservations'] }} reservations, {{ $readiness['counts']['landlords'] }} landlords, {{ $readiness['counts']['tax_documents'] }} tax documents so far. Next day to replay: <span class="font-medium text-slate-900">{{ $readiness['resume_from'] }}</span>.</p>
        @foreach ($readiness['blockers'] as $blocker)
            <div class="mt-3 rounded-2xl border border-red-200 bg-red-50 px-4 py-2 text-sm text-red-800">{{ $blocker }}</div>
        @endforeach
        @foreach ($readiness['warnings'] as $warning)
            <div class="mt-3 rounded-2xl border border-amber-200 bg-amber-50 px-4 py-2 text-sm text-amber-800">{{ $warning }}</div>
        @endforeach
        @if ($readiness['ok'] && $readiness['warnings'] === [])
            <div class="mt-3 rounded-2xl border border-emerald-200 bg-emerald-50 px-4 py-2 text-sm text-emerald-800">Ready.</div>
        @endif
    </div>

    <div class="card">
        <div class="card-header"><h2 class="card-title">Run</h2></div>
        <div class="flex flex-wrap items-end gap-4 p-5">
            @foreach (['dry-run' => ['Dry run', 'btn-secondary', ''], 'commit' => ['Commit', 'btn-primary', 'Commit the backfill? Tax invoices will be issued with gapless serials and cannot be deleted.']] as $action => [$label, $class, $confirm])
                <form method="POST" action="{{ route('backfill.'.$action) }}" class="flex items-end gap-3" @if ($confirm) onsubmit="return confirm('{{ $confirm }}')" @endif>
                    @csrf
                    <div><label class="label">From</label><input class="input" type="date" name="from" value="{{ $from }}"></div>
                    <div><label class="label">To</label><input class="input" type="date" name="to" value="{{ $to }}"></div>
                    <button class="btn {{ $class }}" @disabled(! $readiness['ok'])>{{ $label }}</button>
                </form>
            @endforeach
        </div>
        @error('backfill')<p class="px-5 pb-4 text-sm text-red-600">{{ $message }}</p>@enderror
    </div>

    <div class="card overflow-x-auto">
        <div class="card-header"><h2 class="card-title">Runs</h2></div>
        <table class="table">
            <thead><tr><th>#</th><th>Mode</th><th>Range</th><th>Status</th><th>Started</th><th>By</th><th></th></tr></thead>
            <tbody>
            @forelse ($runs as $run)
                <tr>
                    <td>{{ $run->id }}</td>
                    <td>{{ $run->mode === 'commit' ? 'Commit' : 'Dry run' }}</td>
                    <td class="whitespace-nowrap">{{ $run->from->format('d M Y') }} – {{ $run->to->format('d M Y') }}</td>
                    <td><span class="badge {{ $run->passed() ? 'bg-emerald-50 text-emerald-700' : ($run->status === 'running' ? 'bg-sky-50 text-sky-700' : 'bg-red-50 text-red-700') }}">{{ $run->passed() ? 'passed' : $run->status }}</span></td>
                    <td class="whitespace-nowrap">@dubai($run->started_at)</td>
                    <td>{{ $run->startedBy?->name ?? $run->source }}</td>
                    <td class="text-right"><a class="text-brand-600 hover:underline" href="{{ route('backfill.show', $run) }}">Report</a></td>
                </tr>
            @empty
                <tr><td colspan="7" class="text-slate-500">No runs yet.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
</x-layouts.app>
