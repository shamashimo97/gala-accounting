<x-layouts.app title="Period locks">
    <x-slot:subtitle>Once a month is locked (for example after a VAT return is filed), nothing dated in it can change.</x-slot:subtitle>

    @can('lock-periods')
        <div class="card">
            <div class="card-header"><h2 class="card-title">Lock a month (Gala Guests ledger)</h2></div>
            <form method="POST" action="{{ route('period-locks.store') }}" class="flex flex-wrap items-end gap-4 p-5">
                @csrf
                <div>
                    <label class="label" for="period">Month</label>
                    <input class="input" id="period" type="month" name="period" value="{{ old('period') }}" max="{{ \App\Support\Dubai::now()->subMonthNoOverflow()->format('Y-m') }}" required>
                </div>
                <div class="min-w-64 flex-1">
                    <label class="label" for="reason">Reason</label>
                    <input class="input" id="reason" name="reason" value="{{ old('reason') }}" placeholder="e.g. VAT return filed for the quarter">
                </div>
                <button class="btn btn-primary">Lock period</button>
            </form>
        </div>
    @endcan

    <div class="card overflow-hidden">
        <div class="card-header"><h2 class="card-title">Lock history</h2></div>
        <table class="table">
            <thead><tr><th>Period</th><th>Entity</th><th>Status</th><th>Locked</th><th>Reason</th><th></th></tr></thead>
            <tbody>
            @forelse ($locks as $lock)
                <tr>
                    <td class="font-medium whitespace-nowrap text-slate-900">{{ $lock->period }}</td>
                    <td>{{ $lock->entity_type === 'gala' ? 'Gala Guests' : 'Landlord #'.$lock->entity_id }}</td>
                    <td>
                        @if ($lock->isActive())
                            <span class="badge bg-brand-100 text-brand-700">Locked</span>
                        @else
                            <span class="badge bg-slate-100 text-slate-600">Unlocked</span>
                        @endif
                    </td>
                    <td class="whitespace-nowrap">@dubai($lock->locked_at)<div class="text-xs text-slate-500">{{ $lock->lockedBy?->name }}</div></td>
                    <td>
                        {{ $lock->reason }}
                        @unless ($lock->isActive())
                            <div class="mt-1 text-xs text-slate-500">Unlocked @dubai($lock->unlocked_at) by {{ $lock->unlockedBy?->name }}: {{ $lock->unlock_reason }}</div>
                        @endunless
                    </td>
                    <td class="text-right">
                        @if ($lock->isActive())
                            @can('unlock-periods')
                                <form method="POST" action="{{ route('period-locks.unlock', $lock) }}" class="flex justify-end gap-2">
                                    @csrf
                                    <input class="input w-56" name="unlock_reason" placeholder="Reason for unlocking" required minlength="10">
                                    <button class="btn btn-danger">Unlock</button>
                                </form>
                            @endcan
                        @endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="6" class="text-slate-500">No period has been locked yet.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    {{ $locks->links() }}
</x-layouts.app>
