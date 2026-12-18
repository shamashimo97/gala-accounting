@php
    use App\Support\Money;
    use App\Services\Vat\VatReturnBuilder as V;
    $t = V::FORM_TEXT;
    $back = $landlord ? route('vat.landlord', [$landlord, $r['period']]) : route('vat.gala', $r['period']);
    // A value exactly as the portal takes it: no thousands separator, two decimals.
    $cell = function (string $box, string $field, ?string $value) {
        if (! in_array($field, V::FORM_FIELDS[$box] ?? [], true)) {
            return '<td class="bg-slate-50 text-right text-slate-300" aria-label="Not an input on the form">—</td>';
        }
        $v = e($value ?? '0.00');
        $id = 'box-'.$box.'-'.$field;

        return '<td class="text-right whitespace-nowrap"><span class="tabular-nums font-mono" id="'.$id.'">'.$v.'</span> '
            .'<button type="button" class="btn btn-secondary ml-1 px-2 py-1 text-xs" data-copy="'.$v.'" aria-label="Copy Box '.e($box).' '.e($field).'">Copy</button></td>';
    };
    $calc = fn (?string $value) => '<td class="text-right tabular-nums font-mono text-slate-600">'.e($value ?? '').'</td>';
    $payable = Money::fils($r['totals']['14']['vat']);
@endphp
<x-layouts.app :title="'VAT201 · '.$r['period'].' · EmaraTax copy sheet'">
    <x-slot:subtitle>{{ $r['taxable_person']['name'] }} · TRN {{ $r['taxable_person']['trn'] }} · {{ $r['label'] }}. The VAT201 form exactly as EmaraTax shows it: same boxes, same order, same columns.</x-slot:subtitle>
    <x-slot:actions><a class="btn btn-secondary" href="{{ $back }}">Back to the return</a></x-slot:actions>

    @if ($record->status !== \App\Models\VatReturn::READY)
        <div class="rounded-2xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900" role="alert">This return is {{ strtolower($record->statusLabel()) }}, not ready to file. Copy these values only once the accountant has signed off and it is marked ready to file.</div>
    @endif

    <div class="rounded-2xl border border-slate-200 bg-white px-4 py-3 text-sm text-slate-700">
        <strong>You submit, and you pay.</strong> On EmaraTax open VAT → VAT Returns → the {{ $r['label'] }} return. Press <em>Copy</em> next to each value and paste it into the same box and column.
        Cells marked — are not inputs on the form. Boxes 8, 11, 12, 13 and 14 are calculated by the portal: check they equal the figures here before you submit.
    </div>

    <div class="card overflow-x-auto">
        <div class="card-header"><h2 class="card-title">{{ $t['outputs'] }}</h2></div>
        <table class="table">
            <thead><tr><th class="w-12">Box</th><th>Description</th><th class="text-right">{{ $t['amount'] }}</th><th class="text-right">{{ $t['vat'] }}</th><th class="text-right">{{ $t['adjustment'] }}</th></tr></thead>
            <tbody>
            @foreach (V::OUTPUT_BOXES as $box)
                @php $b = $r['boxes'][$box]; @endphp
                <tr>
                    <td class="font-mono text-xs">{{ $box }}</td><td>{{ V::BOXES[$box] }}</td>
                    {!! $cell($box, 'amount', $b['amount']) !!}{!! $cell($box, 'vat', $b['vat']) !!}{!! $cell($box, 'adjustment', $b['adjustment']) !!}
                </tr>
            @endforeach
            <tr class="font-semibold"><td class="font-mono text-xs">8</td><td>{{ $t['8'] }} <span class="text-xs font-normal text-slate-500">(calculated by the portal)</span></td>{!! $calc($r['totals']['8']['amount']) !!}{!! $calc($r['totals']['8']['vat']) !!}{!! $calc($r['totals']['8']['adjustment']) !!}</tr>
            </tbody>
        </table>
    </div>

    <div class="card overflow-x-auto">
        <div class="card-header"><h2 class="card-title">{{ $t['inputs'] }}</h2></div>
        <table class="table">
            <thead><tr><th class="w-12">Box</th><th>Description</th><th class="text-right">{{ $t['amount'] }}</th><th class="text-right">{{ $t['recoverable'] }}</th><th class="text-right">{{ $t['adjustment'] }}</th></tr></thead>
            <tbody>
            @foreach (V::INPUT_BOXES as $box)
                @php $b = $r['boxes'][$box]; @endphp
                <tr>
                    <td class="font-mono text-xs">{{ $box }}</td><td>{{ V::BOXES[$box] }}</td>
                    {!! $cell($box, 'amount', $b['amount']) !!}{!! $cell($box, 'vat', $b['vat']) !!}{!! $cell($box, 'adjustment', $b['adjustment']) !!}
                </tr>
            @endforeach
            <tr class="font-semibold"><td class="font-mono text-xs">11</td><td>{{ $t['11'] }} <span class="text-xs font-normal text-slate-500">(calculated by the portal)</span></td>{!! $calc($r['totals']['11']['amount']) !!}{!! $calc($r['totals']['11']['vat']) !!}{!! $calc($r['totals']['11']['adjustment']) !!}</tr>
            </tbody>
        </table>
    </div>

    <div class="card overflow-x-auto">
        <div class="card-header"><h2 class="card-title">{{ $t['net'] }}</h2></div>
        <table class="table">
            <thead><tr><th class="w-12">Box</th><th>Description</th><th class="text-right">{{ $t['amount'] }}</th></tr></thead>
            <tbody>
            @foreach (['12', '13', '14'] as $box)
                <tr @class(['font-semibold' => $box === '14'])><td class="font-mono text-xs">{{ $box }}</td><td>{{ $t[$box] }} <span class="text-xs font-normal text-slate-500">(calculated by the portal)</span></td>{!! $calc($r['totals'][$box]['vat']) !!}</tr>
            @endforeach
            <tr><td class="font-mono text-xs">15</td><td>{{ $t['15'] }}</td><td class="text-right">@if ($payable < 0) Yes or No: the owner decides. Say which when you record the filing. @else Not shown: Box 14 is not a refund. @endif</td></tr>
            </tbody>
        </table>
    </div>

    <div class="card overflow-x-auto">
        <div class="card-header"><h2 class="card-title">{{ $t['additional'] }}</h2></div>
        <table class="table">
            <thead><tr><th>Profit Margin Scheme</th><th class="text-right">Value</th></tr></thead>
            <tbody><tr><td>{{ $t['pms'] }}</td><td class="text-right font-semibold">No</td></tr></tbody>
        </table>
    </div>

    <script>
        document.querySelectorAll('[data-copy]').forEach(function (button) {
            button.addEventListener('click', function () {
                navigator.clipboard.writeText(button.dataset.copy).then(function () {
                    button.textContent = 'Copied';
                    button.closest('tr').classList.add('bg-emerald-50');
                    setTimeout(function () { button.textContent = 'Copy'; }, 1500);
                });
            });
        });
    </script>
</x-layouts.app>
