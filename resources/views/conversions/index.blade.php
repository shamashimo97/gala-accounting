@php
    use App\Support\Money;
    $kinds = [
        'due' => ['Due to convert', 'bg-sky-100 text-sky-800'],
        'converted' => ['Converted', 'bg-emerald-100 text-emerald-800'],
        'blocked' => ['Blocked', 'bg-red-100 text-red-800'],
        'voided' => ['Voided', 'bg-slate-100 text-slate-600'],
    ];
    $query = fn (array $extra) => array_filter($extra + ['view' => $view, 'date' => $anchor->toDateString()] + $filters, fn ($v) => $v !== null && $v !== '');
    $totals = $entries->countBy('kind');
@endphp
<x-layouts.app title="Conversion calendar">
    <x-slot:subtitle>{{ $view === 'week' ? 'Week of '.$from->format('d M Y') : $anchor->format('F Y') }} · pro formas convert to tax invoices {{ app(\App\Services\Settings::class)->get('conversion_offset_days') }} days after the date of supply, at 03:00 Dubai time.</x-slot:subtitle>
    <x-slot:actions>
        <a class="btn btn-secondary" href="{{ route('conversions.export', $query([])) }}">Export CSV</a>
        @can('issue-documents')
            <form method="POST" action="{{ route('conversions.run') }}" onsubmit="return confirm('Convert every pro forma that is due today or earlier? Tax invoice numbers are final once issued.')">@csrf
                <button class="btn btn-primary">Convert due now</button>
            </form>
        @endcan
    </x-slot:actions>

    <form method="GET" class="flex flex-wrap items-end gap-3">
        <input type="hidden" name="view" value="{{ $view }}">
        <input type="hidden" name="date" value="{{ $anchor->toDateString() }}">
        <div class="w-60">
            <label class="label" for="landlord_id">Landlord</label>
            <select class="input" id="landlord_id" name="landlord_id">
                <option value="">All landlords</option>
                @foreach ($landlords as $landlord)<option value="{{ $landlord->id }}" @selected((string) ($filters['landlord_id'] ?? '') === (string) $landlord->id)>{{ $landlord->code }} · {{ $landlord->legal_name }}</option>@endforeach
            </select>
        </div>
        <div class="w-60">
            <label class="label" for="property_id">Property</label>
            <select class="input" id="property_id" name="property_id">
                <option value="">All properties</option>
                @foreach ($properties as $property)<option value="{{ $property->id }}" @selected((string) ($filters['property_id'] ?? '') === (string) $property->id)>{{ $property->official_name }}</option>@endforeach
            </select>
        </div>
        <div class="w-44">
            <label class="label" for="channel_id">Channel</label>
            <select class="input" id="channel_id" name="channel_id">
                <option value="">All channels</option>
                @foreach ($channels as $channel)<option value="{{ $channel->id }}" @selected((string) ($filters['channel_id'] ?? '') === (string) $channel->id)>{{ $channel->name }}</option>@endforeach
            </select>
        </div>
        <button class="btn btn-secondary">Filter</button>
        <div class="ml-auto flex items-center gap-2">
            <a class="btn btn-secondary" href="{{ route('conversions.index', $query(['date' => $previous])) }}" aria-label="Previous {{ $view }}">←</a>
            <a class="btn btn-secondary" href="{{ route('conversions.index', $query(['date' => $today])) }}">Today</a>
            <a class="btn btn-secondary" href="{{ route('conversions.index', $query(['date' => $next])) }}" aria-label="Next {{ $view }}">→</a>
            <a @class(['btn', 'btn-secondary' => $view !== 'month', 'bg-slate-900 text-white' => $view === 'month']) href="{{ route('conversions.index', $query(['view' => 'month'])) }}">Month</a>
            <a @class(['btn', 'btn-secondary' => $view !== 'week', 'bg-slate-900 text-white' => $view === 'week']) href="{{ route('conversions.index', $query(['view' => 'week'])) }}">Week</a>
        </div>
    </form>

    @if ($earlierBlocked->isNotEmpty())
        <div class="rounded-2xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-900">
            <span class="font-medium">{{ $earlierBlocked->count() }} blocked {{ Str::plural('conversion', $earlierBlocked->count()) }} from before {{ $from->format('d M Y') }}:</span>
            @foreach ($earlierBlocked->take(8) as $e)
                <a class="underline" href="{{ route('reservations.show', $e['reservation']) }}">{{ $e['reservation']->hostaway_reservation_id }}</a>{{ $loop->last ? '' : ',' }}
            @endforeach
            @if ($earlierBlocked->count() > 8) and more. @endif
            <a class="ml-1 underline" href="{{ route('conversions.index', $query(['date' => $earlierBlocked->first()['date']])) }}">Go to {{ \Carbon\CarbonImmutable::parse($earlierBlocked->first()['date'])->format('d M Y') }}</a>
        </div>
    @endif

    <div class="flex flex-wrap gap-2 text-sm">
        @foreach ($kinds as $kind => [$label, $class])
            <span class="badge {{ $class }}">{{ $label }}: {{ $totals[$kind] ?? 0 }}</span>
        @endforeach
    </div>

    <div class="card overflow-x-auto">
        <div class="grid min-w-[56rem] grid-cols-7 border-b border-slate-200 bg-slate-50 text-xs font-semibold tracking-wide text-slate-500 uppercase">
            @foreach (['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'] as $day)<div class="px-3 py-2">{{ $day }}</div>@endforeach
        </div>
        <div class="grid min-w-[56rem] grid-cols-7">
            @for ($day = $from; $day <= $to; $day = $day->addDay())
                @php
                    $key = $day->toDateString();
                    $items = $byDay[$key] ?? collect();
                    $outside = $view === 'month' && $day->month !== $anchor->month;
                @endphp
                <div @class(['border-r border-b border-slate-100 p-2', $view === 'week' ? 'min-h-48' : 'min-h-28', 'bg-slate-50/60' => $outside])>
                    <div @class(['mb-1 text-xs', 'font-semibold text-accent' => $key === $today, 'text-slate-400' => $outside && $key !== $today, 'text-slate-600' => ! $outside && $key !== $today])>{{ $day->format($view === 'week' ? 'D d M' : 'j') }}{{ $key === $today ? ' · today' : '' }}</div>
                    @if ($view === 'week')
                        @foreach ($items as $e)
                            <a href="{{ $e['document'] ? route('documents.show', $e['document']) : route('reservations.show', $e['reservation']) }}" class="mb-1 block rounded px-1.5 py-1 text-xs {{ $kinds[$e['kind']][1] }} hover:opacity-80">
                                <span class="font-medium">{{ $e['serials'][0] ?? $e['reservation']->hostaway_reservation_id }}</span>
                                <span class="block truncate">{{ $e['property'] }}</span>
                            </a>
                        @endforeach
                    @else
                        @foreach ($items->countBy('kind') as $kind => $count)
                            <a href="#day-{{ $key }}" class="mb-1 block rounded px-1.5 py-0.5 text-xs {{ $kinds[$kind][1] }} hover:opacity-80">{{ $count }} {{ strtolower($kinds[$kind][0]) }}</a>
                        @endforeach
                    @endif
                </div>
            @endfor
        </div>
    </div>

    <div class="card overflow-x-auto">
        <div class="card-header"><h2 class="card-title">Day by day</h2><span class="text-xs text-slate-500">{{ $entries->count() }} {{ Str::plural('entry', $entries->count()) }}</span></div>
        <table class="table">
            <thead><tr><th>Date</th><th>Status</th><th>Reservation</th><th>Property</th><th>Channel</th><th>Serials</th><th class="text-right">Guest paid</th><th>Notes</th></tr></thead>
            <tbody>
            @forelse ($entries as $e)
                <tr id="day-{{ $e['date'] }}">
                    <td class="whitespace-nowrap">{{ \Carbon\CarbonImmutable::parse($e['date'])->format('D d M') }}</td>
                    <td><span class="badge {{ $kinds[$e['kind']][1] }}">{{ $kinds[$e['kind']][0] }}</span></td>
                    <td class="whitespace-nowrap">
                        <a class="text-brand-600 hover:underline" href="{{ route('reservations.show', $e['reservation']) }}">{{ $e['reservation']->hostaway_reservation_id }}</a>
                        <div class="text-xs text-slate-500">Check-in {{ $e['reservation']->check_in->format('d M Y') }}</div>
                    </td>
                    <td>{{ $e['property'] }}<div class="text-xs text-slate-500">{{ $e['landlord'] }}</div></td>
                    <td>{{ $e['channel'] }}</td>
                    <td class="whitespace-nowrap">
                        @if ($e['document'])
                            <a class="text-brand-600 hover:underline" href="{{ route('documents.show', $e['document']) }}">{{ $e['serials'][0] }}</a>
                            @foreach (array_slice($e['serials'], 1) as $serial)<div class="text-xs text-slate-500">{{ $serial }}</div>@endforeach
                        @else
                            <span class="text-slate-500">No pro forma yet</span>
                        @endif
                    </td>
                    <td class="text-right tabular-nums">{{ Money::format($e['gross']) }}</td>
                    <td class="text-sm text-slate-600">
                        @foreach ($e['reasons'] as $reason)<div>{{ $reason }}</div>@endforeach
                    </td>
                </tr>
            @empty
                <tr><td colspan="8" class="text-slate-500">Nothing is due, converted, blocked or voided in this {{ $view }}.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
</x-layouts.app>
