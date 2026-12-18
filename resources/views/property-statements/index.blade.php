@php
    use App\Support\Money;
    $month = \Carbon\CarbonImmutable::parse($period.'-01');
@endphp
<x-layouts.app title="Property statements">
    <x-slot:subtitle>{{ $month->format('F Y') }}, 1st to {{ $month->endOfMonth()->format('jS') }}. One statement per property: every reservation pro rata by night, reconciled against Hostaway. Generated automatically on the 1st of each month.</x-slot:subtitle>
    <x-slot:actions>
        @can('manage-statements')
            <form method="POST" action="{{ route('property-statements.generate-all') }}">@csrf<input type="hidden" name="period" value="{{ $period }}"><button class="btn btn-primary">Re-pull Hostaway and reconcile all</button></form>
        @endcan
    </x-slot:actions>

    <form method="GET" class="flex flex-wrap items-end gap-3">
        <div class="w-44"><label class="label" for="period">Month</label><input class="input" type="month" id="period" name="period" value="{{ $period }}"></div>
        <button class="btn btn-secondary">Show</button>
        <a class="btn btn-secondary" href="{{ route('property-statements.index', ['period' => $month->subMonth()->format('Y-m')]) }}">Previous month</a>
        <a class="btn btn-secondary" href="{{ route('property-statements.index', ['period' => $month->addMonth()->format('Y-m')]) }}">Next month</a>
    </form>

    @unless ($ended)
        <div class="rounded-2xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800">This month has not ended yet, so its statements are live drafts.</div>
    @endunless

    <div class="card overflow-x-auto">
        <table class="table">
            <thead><tr><th>Property</th><th>Owner</th><th class="text-right">Reservations</th><th class="text-right">Nights</th><th class="text-right">Revenue</th><th class="text-right">Mgmt fee</th><th class="text-right">Owner share</th><th class="text-right">Expenses</th><th class="text-right">Net to owner</th><th class="text-right">Still to come</th><th>Hostaway check</th><th>Statement</th></tr></thead>
            <tbody>
            @forelse ($rows as $row)
                @php $st = $row['statement']; @endphp
                <tr>
                    <td><a class="font-medium text-brand-600 hover:underline" href="{{ route('property-statements.show', [$row['property'], $period]) }}">{{ $row['property']->official_name }}</a></td>
                    <td><a class="hover:underline" href="{{ route('statements.show', [$row['property']->landlord, $period]) }}">{{ $row['property']->landlord->code }}</a> · {{ $row['property']->landlord->legal_name }}</td>
                    <td class="text-right tabular-nums">{{ $row['kpis']['reservations'] }}@if ($row['kpis']['cancelled']) <span class="text-xs text-slate-500">({{ $row['kpis']['cancelled'] }} cxl)</span>@endif</td>
                    <td class="text-right tabular-nums">{{ $row['kpis']['nights_sold'] }}</td>
                    <td class="text-right tabular-nums">{{ Money::format($row['totals']['revenue']) }}</td>
                    <td class="text-right tabular-nums">{{ Money::format($row['totals']['management_fee']) }}</td>
                    <td class="text-right tabular-nums">{{ Money::format($row['totals']['owner_share']) }}</td>
                    <td class="text-right tabular-nums">{{ Money::format($row['expenses_total']) }}</td>
                    <td class="text-right font-medium tabular-nums">{{ Money::format($row['net_to_owner']) }}</td>
                    <td class="text-right tabular-nums">{{ Money::format($row['future']['owner_share']) }}</td>
                    <td class="text-sm">
                        @if (! $st?->reconciled_at)<span class="text-slate-400">Not run</span>
                        @elseif ($st->reconciliation['pull_error'] ?? null)<span class="badge bg-amber-100 text-amber-800">Not pulled</span>
                        @elseif ($st->differences)<span class="badge bg-red-100 text-red-800">{{ $st->differences }} differences</span>
                        @else<span class="badge bg-emerald-100 text-emerald-800">Matches</span>@endif
                    </td>
                    <td><x-statement-status :status="$st?->status" :active="$row['kpis']['reservations'] > 0" /></td>
                </tr>
            @empty
                <tr><td colspan="12" class="text-slate-500">No properties for this month.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
</x-layouts.app>
