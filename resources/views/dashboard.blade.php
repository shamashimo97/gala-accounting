<x-layouts.app title="Dashboard">
    <x-slot:subtitle>Phase 1 foundation: access, audit trail, compliance settings and period locks.</x-slot:subtitle>

    <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
        @foreach ([
            ['Active users', $activeUsers, 'Invite-only accounts'],
            ['Pending invitations', $pendingInvitations, 'Awaiting acceptance'],
            ['Locked periods', $activeLocks, $latestLock ? 'Gala ledger locked to '.$latestLock : 'No period locked yet'],
            ['Your access', auth()->user()->role->label(), auth()->user()->hasConfirmedTwoFactor() ? 'Two-factor on' : 'Two-factor off'],
        ] as [$label, $value, $hint])
            <div class="card p-5">
                <div class="text-xs font-medium tracking-wide text-slate-500 uppercase">{{ $label }}</div>
                <div class="mt-2 text-2xl font-semibold text-slate-900">{{ $value }}</div>
                <div class="mt-1 text-xs text-slate-500">{{ $hint }}</div>
            </div>
        @endforeach
    </div>

    @can('view-audit-log')
        <div class="card overflow-hidden">
            <div class="card-header">
                <h2 class="card-title">Recent activity</h2>
                <a class="text-sm text-brand-600 hover:underline" href="{{ route('audit-log.index') }}">View audit log</a>
            </div>
            <table class="table">
                <tbody>
                @forelse ($recentActivity as $log)
                    <tr>
                        <td class="whitespace-nowrap text-slate-500">@dubai($log->created_at)</td>
                        <td>{{ $log->user?->name ?? 'System' }}</td>
                        <td class="font-medium text-slate-900">{{ $log->event }}</td>
                        <td class="text-slate-500">{{ $log->auditable_type ? class_basename($log->auditable_type).' #'.$log->auditable_id : '' }}</td>
                        <td><span class="badge bg-slate-100 text-slate-600">{{ $log->source->value }}</span></td>
                    </tr>
                @empty
                    <tr><td class="text-slate-500">No activity yet.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
    @endcan
</x-layouts.app>
