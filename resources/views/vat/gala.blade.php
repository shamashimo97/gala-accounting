@php
    use App\Support\Money;
    use App\Services\Vat\VatReturnBuilder as V;
    $due = \Carbon\CarbonImmutable::parse($r['due']);
    $row = function (string $box) use ($r) {
        $b = $r['boxes'][$box];
        return ['box' => $box, 'label' => $b['label'], 'amount' => $b['amount'], 'vat' => $b['vat'], 'adjustment' => $b['adjustment'], 'count' => $b['count']];
    };
@endphp
<x-layouts.app :title="'VAT return '.$r['period']">
    <x-slot:subtitle>Gala Guests Vacation Homes · {{ $r['label'] }} · return and payment due by {{ $due->format('d M Y') }}. Laid out like the FTA's VAT201 form.</x-slot:subtitle>
    <x-slot:actions>
        <a class="btn btn-secondary" href="{{ route('vat.gala', $previous) }}">{{ $previous }}</a>
        @if ($r['period'] !== $current)<a class="btn btn-secondary" href="{{ route('vat.gala', $next) }}">{{ $next }}</a>@endif
        <a class="btn btn-secondary" href="{{ route('vat.gala.export', $r['period']) }}">CSV</a>
        <a class="btn btn-secondary" href="{{ route('vat.gala.export', [$r['period'], 'format' => 'json']) }}">JSON</a>
    </x-slot:actions>

    @if ($r['ok'])
        <div class="rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800">Every figure ties to the ledger.@if ($r['to'] >= \App\Support\Dubai::today()->toDateString()) The quarter has not ended, so these figures can still change.@endif</div>
    @else
        <div class="rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800" role="alert">This return does not tie to the ledger. It is not ready to file. See the tie-out below.</div>
    @endif

    @foreach ($r['warnings'] as $warning)
        <div class="rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900" role="alert">
            <strong>{{ $warning['channel'] }} host commissions of {{ Money::format($warning['amount']) }}</strong> in this quarter are on no VAT return.
            It is not yet decided whether they are a service to Gala Guests (reverse charge, Boxes 3 and 10) or to the landlord. Ask the tax agent, then set it on the <a class="underline" href="{{ route('channels.index') }}">Channels</a> page.
        </div>
    @endforeach

    <div class="card overflow-x-auto">
        <div class="card-header"><h2 class="card-title">VAT on sales and all other outputs</h2></div>
        <table class="table">
            <thead><tr><th class="w-12">Box</th><th>Description</th><th class="text-right">Amount (AED)</th><th class="text-right">VAT amount (AED)</th><th class="text-right">Adjustment (AED)</th><th class="text-right">Lines</th></tr></thead>
            <tbody>
            @foreach (V::OUTPUT_BOXES as $box)
                @php $b = $row($box); @endphp
                <tr @class(['text-slate-400' => $b['count'] === 0])>
                    <td class="font-mono text-xs">{{ $box }}</td><td>{{ $b['label'] }}</td>
                    <td class="text-right tabular-nums">{{ Money::format($b['amount']) }}</td><td class="text-right tabular-nums">{{ Money::format($b['vat']) }}</td>
                    <td class="text-right tabular-nums">{{ Money::format($b['adjustment']) }}</td>
                    <td class="text-right">@if ($b['count'])<a class="text-brand-600 hover:underline" href="{{ route('vat.gala.box', [$r['period'], $box]) }}">{{ $b['count'] }}</a>@else 0 @endif</td>
                </tr>
            @endforeach
            <tr class="font-semibold"><td class="font-mono text-xs">8</td><td>Totals</td><td class="text-right tabular-nums">{{ Money::format($r['totals']['8']['amount']) }}</td><td class="text-right tabular-nums">{{ Money::format($r['totals']['8']['vat']) }}</td><td class="text-right tabular-nums">{{ Money::format($r['totals']['8']['adjustment']) }}</td><td></td></tr>
            </tbody>
        </table>
    </div>

    <div class="card overflow-x-auto">
        <div class="card-header"><h2 class="card-title">VAT on expenses and all other inputs</h2></div>
        <table class="table">
            <thead><tr><th class="w-12">Box</th><th>Description</th><th class="text-right">Amount (AED)</th><th class="text-right">Recoverable VAT (AED)</th><th class="text-right">Adjustment (AED)</th><th class="text-right">Lines</th></tr></thead>
            <tbody>
            @foreach (V::INPUT_BOXES as $box)
                @php $b = $row($box); @endphp
                <tr @class(['text-slate-400' => $b['count'] === 0])>
                    <td class="font-mono text-xs">{{ $box }}</td><td>{{ $b['label'] }}</td>
                    <td class="text-right tabular-nums">{{ Money::format($b['amount']) }}</td><td class="text-right tabular-nums">{{ Money::format($b['vat']) }}</td>
                    <td class="text-right tabular-nums">{{ Money::format($b['adjustment']) }}</td>
                    <td class="text-right">@if ($b['count'])<a class="text-brand-600 hover:underline" href="{{ route('vat.gala.box', [$r['period'], $box]) }}">{{ $b['count'] }}</a>@else 0 @endif</td>
                </tr>
            @endforeach
            <tr class="font-semibold"><td class="font-mono text-xs">11</td><td>Totals</td><td class="text-right tabular-nums">{{ Money::format($r['totals']['11']['amount']) }}</td><td class="text-right tabular-nums">{{ Money::format($r['totals']['11']['vat']) }}</td><td class="text-right tabular-nums">{{ Money::format($r['totals']['11']['adjustment']) }}</td><td></td></tr>
            </tbody>
        </table>
        @if ($r['not_reported'])
            <p class="border-t border-slate-100 px-4 py-3 text-sm text-slate-600"><a class="text-brand-600 hover:underline" href="{{ route('vat.gala.box', [$r['period'], 'not-reported']) }}">{{ count($r['not_reported']) }} line(s)</a> are zero-rated, exempt or out-of-scope purchases and are not reported in Box 9.</p>
        @endif
    </div>

    <div class="grid gap-4 lg:grid-cols-2">
        <div class="card overflow-x-auto">
            <div class="card-header"><h2 class="card-title">Net VAT due</h2></div>
            <table class="table">
                <tbody>
                @foreach (['12', '13', '14'] as $box)
                    <tr @class(['font-semibold' => $box === '14'])><td class="w-12 font-mono text-xs">{{ $box }}</td><td>{{ $r['totals'][$box]['label'] }}</td><td class="text-right tabular-nums">{{ Money::format($r['totals'][$box]['vat']) }}</td></tr>
                @endforeach
                <tr><td class="font-mono text-xs">15</td><td>Refund requested</td><td class="text-right">No</td></tr>
                <tr><td></td><td>Profit margin scheme used</td><td class="text-right">No</td></tr>
                </tbody>
            </table>
        </div>

        <div class="card overflow-x-auto">
            <div class="card-header"><h2 class="card-title">Tie-out to the ledger</h2></div>
            <table class="table">
                <thead><tr><th>Check</th><th class="text-right">Return</th><th class="text-right">Ledger</th><th></th></tr></thead>
                <tbody>
                @foreach ($r['tie_out'] as $tie)
                    <tr>
                        <td>{{ $tie['label'] }}
                            @foreach (array_slice($tie['problems'], 0, 5) as $problem)<div class="text-xs text-red-700">{{ $problem }}</div>@endforeach
                            @if (count($tie['problems']) > 5)<div class="text-xs text-red-700">and {{ count($tie['problems']) - 5 }} more</div>@endif
                        </td>
                        <td class="text-right tabular-nums">{{ $tie['return'] !== null ? Money::format($tie['return']) : '' }}</td>
                        <td class="text-right tabular-nums">{{ $tie['ledger'] !== null ? Money::format($tie['ledger']) : '' }}</td>
                        <td>@if ($tie['ok'])<span class="badge bg-emerald-100 text-emerald-800">Ties</span>@else<span class="badge bg-red-100 text-red-800">Fails</span>@endif</td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
    </div>

    <div class="card overflow-x-auto">
        <div class="card-header"><h2 class="card-title">Stays in one quarter, tax point in another</h2><span class="text-xs text-slate-500">VAT follows the date of the tax invoice, not the date of the stay.</span></div>
        <table class="table">
            <thead><tr><th>Reservation</th><th>Check-in</th><th>Fee invoice</th><th>Invoice date</th><th>Effect</th><th class="text-right">Net</th><th class="text-right">VAT</th></tr></thead>
            <tbody>
            @forelse ($r['cross_quarter'] as $item)
                <tr>
                    <td><a class="text-brand-600 hover:underline" href="{{ route('reservations.show', $item['reservation_id']) }}">{{ $item['hostaway_reservation_id'] }}</a></td>
                    <td class="whitespace-nowrap">{{ \Carbon\CarbonImmutable::parse($item['check_in'])->format('d M Y') }}</td>
                    <td><a class="text-brand-600 hover:underline" href="{{ route('documents.show', $item['document_id']) }}">{{ $item['serial'] }}</a></td>
                    <td class="whitespace-nowrap">{{ \Carbon\CarbonImmutable::parse($item['issue_date'])->format('d M Y') }}</td>
                    <td>{{ $item['direction'] === 'in' ? 'Stay in '.$item['stay_period'].', reported here' : 'Stay in this quarter, reported in '.$item['tax_period'] }}</td>
                    <td class="text-right tabular-nums">{{ Money::format($item['net']) }}</td><td class="text-right tabular-nums">{{ Money::format($item['vat']) }}</td>
                </tr>
            @empty
                <tr><td colspan="7" class="text-slate-500">None this quarter.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>

    <p class="text-sm text-slate-500">Adjustments, the filing steps and the FTA audit file come with the next part of this phase. Nothing here is submitted to the FTA.</p>
</x-layouts.app>
