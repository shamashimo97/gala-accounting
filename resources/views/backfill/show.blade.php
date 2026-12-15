@php($r = $run->report ?? [])
<x-layouts.app title="Backfill run {{ $run->id }}">
    <x-slot:subtitle>{{ $run->mode === 'commit' ? 'Commit' : 'Dry run (nothing kept)' }} from {{ $r['from'] ?? $run->from->toDateString() }} to {{ $run->to->toDateString() }}. Status: {{ $run->passed() ? 'passed' : $run->status }}.</x-slot:subtitle>

    <p><a class="text-sm text-brand-600 hover:underline" href="{{ route('backfill.index') }}">← Backfill</a></p>

    @if ($run->error)
        <div class="rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">{{ $run->error }}</div>
    @endif
    @foreach ($r['readiness']['blockers'] ?? [] as $blocker)
        <div class="rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">{{ $blocker }}</div>
    @endforeach

    <div class="grid gap-4 md:grid-cols-3">
        <div class="card p-5"><div class="text-sm text-slate-500">Days replayed</div><div class="text-2xl font-semibold text-slate-900">{{ $r['days'] ?? 0 }}</div></div>
        <div class="card p-5"><div class="text-sm text-slate-500">Still blocked</div><div class="text-2xl font-semibold text-slate-900">{{ count($r['still_blocked'] ?? []) }}</div></div>
        <div class="card p-5"><div class="text-sm text-slate-500">Mirror check</div><div class="text-2xl font-semibold {{ ($r['mirror_failures'] ?? []) === [] ? 'text-emerald-700' : 'text-red-700' }}">{{ ($r['mirror_failures'] ?? []) === [] ? 'Passed every day' : count($r['mirror_failures']).' day(s) failed' }}</div></div>
    </div>

    <div class="grid gap-4 md:grid-cols-3">
        @foreach (['documents' => 'Documents', 'invoices_by_month' => 'Tax documents by month', 'journals_by_stage' => 'Journal entries by stage'] as $key => $title)
            <div class="card overflow-hidden">
                <div class="card-header"><h2 class="card-title">{{ $title }}</h2></div>
                <table class="table"><tbody>
                @forelse ($r[$key] ?? [] as $k => $n)
                    <tr><td>{{ $k }}</td><td class="text-right tabular-nums">{{ $n }}</td></tr>
                @empty
                    <tr><td class="text-slate-500">None.</td></tr>
                @endforelse
                </tbody></table>
            </div>
        @endforeach
    </div>

    @if ($r['mirror_failures'] ?? [])
        <div class="card p-5 text-sm">
            <h2 class="card-title">Mirror failures</h2>
            @foreach ($r['mirror_failures'] as $day => $codes)
                <div>{{ $day }}: {{ implode(', ', $codes) }}</div>
            @endforeach
        </div>
    @endif

    <div class="card overflow-x-auto">
        <div class="card-header"><h2 class="card-title">Bookings still blocked at the end</h2></div>
        <table class="table">
            <thead><tr><th>Hostaway id</th><th>Due</th><th>Why</th></tr></thead>
            <tbody>
            @forelse ($r['still_blocked'] ?? [] as $row)
                <tr><td>{{ $row['hostaway_reservation_id'] ?? '' }}</td><td>{{ $row['due'] ?? '' }}</td><td>{{ implode('; ', $row['reasons'] ?? []) }}</td></tr>
            @empty
                <tr><td colspan="3" class="text-slate-500">None.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
</x-layouts.app>
