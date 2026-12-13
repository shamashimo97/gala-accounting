@php
    use App\Support\Money;
    use App\Services\Vat\VatReturnBuilder as V;
    $copy = fn (string $value) => '<button type="button" class="btn btn-secondary px-2 py-1 text-xs" data-copy="'.e($value).'">Copy</button>';
    $back = $landlord ? route('vat.landlord', [$landlord, $r['period']]) : route('vat.gala', $r['period']);
@endphp
<x-layouts.app :title="'File '.$r['period'].' on EmaraTax'">
    <x-slot:subtitle>{{ $r['taxable_person']['name'] }} · TRN {{ $r['taxable_person']['trn'] }} · {{ $r['label'] }}. Each value in the order the portal asks for it.</x-slot:subtitle>
    <x-slot:actions><a class="btn btn-secondary" href="{{ $back }}">Back to the return</a></x-slot:actions>

    @if ($record->status !== \App\Models\VatReturn::READY)
        <div class="rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900" role="alert">This return is {{ strtolower($record->statusLabel()) }}, not ready to file. Use these values only once it is marked ready.</div>
    @endif

    <div class="rounded-lg border border-slate-200 bg-white px-4 py-3 text-sm text-slate-700">
        <strong>You submit, and you pay.</strong> Type or paste these values into the VAT201 form on EmaraTax, check the portal's own totals against Boxes 8, 11 and 14 here, then submit it yourself.
        Afterwards, record the FTA reference and upload the acknowledgment on the return page.
    </div>

    <div class="card overflow-x-auto">
        <div class="card-header"><h2 class="card-title">VAT on sales and all other outputs</h2></div>
        <table class="table">
            <thead><tr><th class="w-12">Box</th><th>Description</th><th class="text-right">Amount (AED)</th><th class="text-right">VAT amount (AED)</th><th class="text-right">Adjustment (AED)</th></tr></thead>
            <tbody>
            @foreach (V::OUTPUT_BOXES as $box)
                @php $b = $r['boxes'][$box]; @endphp
                <tr>
                    <td class="font-mono text-xs">{{ $box }}</td><td>{{ $b['label'] }}</td>
                    <td class="text-right tabular-nums whitespace-nowrap">{{ $b['amount'] }} {!! $copy($b['amount']) !!}</td>
                    <td class="text-right tabular-nums whitespace-nowrap">{{ $b['vat'] }} {!! $copy($b['vat']) !!}</td>
                    <td class="text-right tabular-nums whitespace-nowrap">{{ $b['adjustment'] }} {!! $copy($b['adjustment']) !!}</td>
                </tr>
            @endforeach
            <tr class="font-semibold"><td class="font-mono text-xs">8</td><td>Totals (the portal calculates these)</td><td class="text-right tabular-nums">{{ $r['totals']['8']['amount'] }}</td><td class="text-right tabular-nums">{{ $r['totals']['8']['vat'] }}</td><td class="text-right tabular-nums">{{ $r['totals']['8']['adjustment'] }}</td></tr>
            </tbody>
        </table>
    </div>

    <div class="card overflow-x-auto">
        <div class="card-header"><h2 class="card-title">VAT on expenses and all other inputs</h2></div>
        <table class="table">
            <thead><tr><th class="w-12">Box</th><th>Description</th><th class="text-right">Amount (AED)</th><th class="text-right">Recoverable VAT (AED)</th><th class="text-right">Adjustment (AED)</th></tr></thead>
            <tbody>
            @foreach (V::INPUT_BOXES as $box)
                @php $b = $r['boxes'][$box]; @endphp
                <tr>
                    <td class="font-mono text-xs">{{ $box }}</td><td>{{ $b['label'] }}</td>
                    <td class="text-right tabular-nums whitespace-nowrap">{{ $b['amount'] }} {!! $copy($b['amount']) !!}</td>
                    <td class="text-right tabular-nums whitespace-nowrap">{{ $b['vat'] }} {!! $copy($b['vat']) !!}</td>
                    <td class="text-right tabular-nums whitespace-nowrap">{{ $b['adjustment'] }} {!! $copy($b['adjustment']) !!}</td>
                </tr>
            @endforeach
            <tr class="font-semibold"><td class="font-mono text-xs">11</td><td>Totals (the portal calculates these)</td><td class="text-right tabular-nums">{{ $r['totals']['11']['amount'] }}</td><td class="text-right tabular-nums">{{ $r['totals']['11']['vat'] }}</td><td class="text-right tabular-nums">{{ $r['totals']['11']['adjustment'] }}</td></tr>
            </tbody>
        </table>
    </div>

    <div class="card overflow-x-auto">
        <div class="card-header"><h2 class="card-title">Net VAT due</h2></div>
        <table class="table">
            <tbody>
            @foreach (['12', '13', '14'] as $box)
                <tr @class(['font-semibold' => $box === '14'])><td class="w-12 font-mono text-xs">{{ $box }}</td><td>{{ $r['totals'][$box]['label'] }}</td><td class="text-right tabular-nums">{{ $r['totals'][$box]['vat'] }}</td></tr>
            @endforeach
            <tr><td class="font-mono text-xs">15</td><td>Do you wish to request a refund for the excess recoverable tax?</td><td class="text-right">@if (Money::fils($r['totals']['14']['vat']) < 0) Your choice: say which when you record the filing @else Not applicable @endif</td></tr>
            <tr><td></td><td>Did you apply the profit margin scheme during the tax period?</td><td class="text-right">No</td></tr>
            </tbody>
        </table>
    </div>

    <script>
        document.querySelectorAll('[data-copy]').forEach(function (button) {
            button.addEventListener('click', function () {
                navigator.clipboard.writeText(button.dataset.copy).then(function () {
                    button.textContent = 'Copied';
                    setTimeout(function () { button.textContent = 'Copy'; }, 1500);
                });
            });
        });
    </script>
</x-layouts.app>
