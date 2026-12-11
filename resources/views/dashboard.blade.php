<x-layouts.app title="Dashboard">
    <x-slot:subtitle>{{ $properties }} {{ Str::plural('property', $properties) }} across {{ $landlords }} {{ Str::plural('landlord', $landlords) }} · {{ $blockedProperties }} blocked from invoicing</x-slot:subtitle>

    <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
        @foreach ([
            ['Unmapped listings', $unmappedListings, 'Block invoicing until mapped', 'listings.index'],
            ['Properties blocked', $blockedProperties, 'Missing data needed for invoices', 'completeness.index'],
            ['Open discrepancies', $openDiscrepancies, 'Block conversion until resolved', 'discrepancies.index'],
            ['Reservations', $reservations, $lastSync ? 'Last full sync '.\App\Support\Dubai::format($lastSync->finished_at) : 'No full sync yet', 'reservations.index'],
            ['Pro formas due to convert', $dueProFormas, 'Converted by the 03:00 job unless blocked', 'conversions.index'],
            ['Tax invoices and credit notes', $taxInvoices, 'Issued, gapless and hash-chained', 'documents.index'],
            ['Fee agreements to confirm', $unconfirmedAgreements, 'Imported terms awaiting review', 'completeness.index'],
            ['Locked periods', $activeLocks, $latestLock ? 'Gala ledger locked to '.$latestLock : 'No period locked yet', 'period-locks.index'],
        ] as [$label, $value, $hint, $route])
            <a href="{{ route($route) }}" class="card block p-5 transition hover:border-slate-300">
                <div class="text-xs font-medium tracking-wide text-slate-500 uppercase">{{ $label }}</div>
                <div class="mt-2 text-2xl font-semibold text-slate-900">{{ $value }}</div>
                <div class="mt-1 text-xs text-slate-500">{{ $hint }}</div>
            </a>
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
