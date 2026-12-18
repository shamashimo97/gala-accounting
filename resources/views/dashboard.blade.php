@php
    $hour = (int) \App\Support\Dubai::now()->format('G');
    $greeting = $hour < 12 ? 'Good morning' : ($hour < 18 ? 'Good afternoon' : 'Good evening');
    $firstName = Str::before(trim(auth()->user()->name), ' ');
    $tileIcons = [
        'bank' => '<path d="M3 10h18L12 4z"/><path d="M5 10v8M9.5 10v8M14.5 10v8M19 10v8M3 21h18"/>',
        'link' => '<path d="M10 13a5 5 0 0 0 7.5.5l3-3a5 5 0 0 0-7-7l-1.7 1.7"/><path d="M14 11a5 5 0 0 0-7.5-.5l-3 3a5 5 0 0 0 7 7l1.7-1.7"/>',
        'block' => '<circle cx="12" cy="12" r="9"/><path d="m5.6 5.6 12.8 12.8"/>',
        'alert' => '<path d="M10.3 3.9 1.8 18a2 2 0 0 0 1.7 3h17a2 2 0 0 0 1.7-3L13.7 3.9a2 2 0 0 0-3.4 0z"/><path d="M12 9v4M12 17h.01"/>',
        'calendar' => '<rect x="3" y="5" width="18" height="16" rx="2"/><path d="M16 3v4M8 3v4M3 10h18"/>',
        'convert' => '<path d="M17 1l4 4-4 4"/><path d="M3 11V9a4 4 0 0 1 4-4h14"/><path d="M7 23l-4-4 4-4"/><path d="M21 13v2a4 4 0 0 1-4 4H3"/>',
        'invoice' => '<path d="M14 3H7a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V8z"/><path d="M14 3v5h5M9 13h6M9 17h4"/>',
        'handshake' => '<path d="M20 6 9 17l-5-5"/>',
        'lock' => '<rect x="4" y="11" width="16" height="10" rx="2"/><path d="M8 11V7a4 4 0 0 1 8 0v4"/>',
    ];
@endphp
<x-layouts.app title="Dashboard" :heading="$greeting.', '.$firstName">
    <x-slot:subtitle>{{ $properties }} {{ Str::plural('property', $properties) }} across {{ $landlords }} {{ Str::plural('landlord', $landlords) }} · {{ $blockedProperties }} blocked from invoicing</x-slot:subtitle>

    <a href="{{ route('today') }}" class="kpi tone-navy flex items-center justify-between gap-4">
        <div><div class="kpi-label">Start here</div><div class="kpi-value kpi-value-sm">What to do now</div><div class="kpi-hint">Every step waiting for you, in order, with a count and one link each. New to a page? Press "How this page works" on it, or open the Guide.</div></div>
        <span class="btn btn-primary">Open</span>
    </a>

    @if ($vatReminders || $vatThresholdAlerts)
        <div class="card divide-y divide-slate-100">
            <div class="card-header"><h2 class="card-title">VAT today</h2><a class="text-sm text-brand-600 hover:underline" href="{{ route('vat.index') }}">VAT overview</a></div>
            @foreach ($vatReminders as $reminder)
                <a class="flex items-center justify-between gap-4 px-5 py-3 text-sm hover:bg-slate-50" href="{{ $reminder['landlord_id'] ? route('vat.landlord', [$reminder['landlord_id'], $reminder['period']]) : route('vat.gala', $reminder['period']) }}">
                    <span><strong>{{ $reminder['entity_name'] }}:</strong> {{ $reminder['message'] }}</span>
                    <span class="badge {{ $reminder['overdue'] ? 'bg-red-100 text-red-800' : 'bg-amber-100 text-amber-800' }}">{{ $reminder['overdue'] ? 'Overdue' : 'Due soon' }}</span>
                </a>
            @endforeach
            @foreach ($vatThresholdAlerts as $alert)
                <a class="flex items-center justify-between gap-4 px-5 py-3 text-sm hover:bg-slate-50" href="{{ route('vat.index') }}">
                    <span><strong>{{ $alert['code'] }} {{ $alert['name'] }}:</strong> {{ $alert['message'] }} Taxable supplies {{ \App\Support\Money::format($alert['rolling_12_months']) }} over 12 months.</span>
                    <span class="badge {{ str_starts_with($alert['level'], 'mandatory') ? 'bg-red-100 text-red-800' : 'bg-amber-100 text-amber-800' }}">VAT registration</span>
                </a>
            @endforeach
        </div>
    @endif

    <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
        @foreach ([
            ['Bank cycles due', $bankDue->count(), $bankDue->where('overdue', true)->count() ? $bankDue->where('overdue', true)->count().' overdue: upload the bank statement' : ($bankDue->count() ? 'Bank statements to upload' : 'Every bank statement is in'), 'bank.index', 'bank', 'amber', 'green'],
            ['Unmapped listings', $unmappedListings, 'Block invoicing until mapped', 'listings.index', 'link', 'red', 'green'],
            ['Properties blocked', $blockedProperties, 'Missing data needed for invoices', 'completeness.index', 'block', 'red', 'green'],
            ['Open discrepancies', $openDiscrepancies, 'Block conversion until resolved', 'discrepancies.index', 'alert', 'red', 'green'],
            ['Reservations', $reservations, $lastSync ? 'Last full sync '.\App\Support\Dubai::format($lastSync->finished_at) : 'No full sync yet', 'reservations.index', 'calendar', 'blue', 'blue'],
            ['Pro formas due to convert', $dueProFormas, 'Converted by the 03:00 job unless blocked', 'conversions.index', 'convert', 'amber', 'green'],
            ['Tax invoices and credit notes', $taxInvoices, 'Issued, gapless and hash-chained', 'documents.index', 'invoice', 'navy', 'navy'],
            ['Fee agreements to confirm', $unconfirmedAgreements, 'Imported terms awaiting review', 'completeness.index', 'handshake', 'amber', 'green'],
            ['Locked periods', $activeLocks, $latestLock ? 'Gala ledger locked to '.$latestLock : 'No period locked yet', 'period-locks.index', 'lock', 'navy', 'navy'],
        ] as [$label, $value, $hint, $route, $icon, $tone, $zeroTone])
            <a href="{{ route($route) }}" class="kpi tone-{{ (int) $value === 0 ? $zeroTone : $tone }}">
                <span class="kpi-icon"><svg class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">{!! $tileIcons[$icon] !!}</svg></span>
                <div class="kpi-label">{{ $label }}</div>
                <div class="kpi-value">{{ $value }}</div>
                <div class="kpi-hint">{{ $hint }}</div>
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

    <a href="{{ route('accountant-questions.index') }}" class="kpi tone-orange flex items-center justify-between gap-4">
        <div>
            <div class="text-sm font-semibold text-slate-900">Questions for the accountant</div>
            <div class="mt-1 text-sm text-slate-700">
                {{ $accountantQuestionsOpen > 0 ? $accountantQuestionsOpen.' open tax question(s). Bookings that depend on them stay on pro forma until they are answered.' : 'All answered.' }}
            </div>
        </div>
        <span class="btn btn-primary">Review</span>
    </a>
</x-layouts.app>
