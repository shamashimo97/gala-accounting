@php
    use App\Support\Money;
    $cmp = $p['period']['compare'] !== null;
    $f = fn ($fils) => $fils === null ? '' : ($fils < 0 ? '('.Money::format(Money::decimal(-$fils)).')' : Money::format(Money::decimal($fils)));
    $th = $pdf ? '' : 'text-right';
    $num = $pdf ? 'num' : 'text-right tabular-nums';
    $grp = $pdf ? 'group' : 'bg-slate-50 font-semibold';
    $tot = $pdf ? 'total' : 'font-semibold border-t-2 border-slate-300';
    $sub = $pdf ? 'subtotal' : 'font-semibold';
    $cols = $cmp ? 4 : 3;
    $head = '<tr><th style="width:12%">Code</th><th>Account</th><th class="'.$num.'">'.e($p['period']['label']).'</th>'.($cmp ? '<th class="'.$num.'">'.e($p['period']['compare']['label']).'</th>' : '').'</tr>';
    $pl = $p['pl']; $t = $pl['totals'];
    $isLandlord = $p['landlord'] !== null;
@endphp

{{-- Profit and loss --}}
<h2 id="pl" class="{{ $pdf ? '' : 'text-lg font-semibold text-brand-950' }}">Profit and loss</h2>
<div class="{{ $pdf ? '' : 'card overflow-x-auto' }}">
<table class="{{ $pdf ? 'lines' : 'table' }}">
    <thead>{!! $head !!}</thead>
    <tbody>
    @foreach ($pl['sections'] as $section)
        @continue($section['rows']->isEmpty() && $section['key'] !== 'revenue')
        <tr class="{{ $grp }}"><td colspan="{{ $cols }}">{{ $section['title'] }}</td></tr>
        @foreach ($section['rows'] as $r)
            <tr><td>{{ $r['code'] }}</td><td>@if (! $pdf && $r['account_id'])<a class="text-brand-600 hover:underline" href="{{ route('ledger.account', [$r['account_id']] + array_filter(['landlord_id' => $p['landlord']?->id])) }}">{{ $r['name'] }}</a>@else{{ $r['name'] }}@endif</td>
                <td class="{{ $num }}">{{ $f($r['amount']) }}</td>@if ($cmp)<td class="{{ $num }}">{{ $f($r['compare']) }}</td>@endif</tr>
        @endforeach
        <tr class="{{ $sub }}"><td></td><td>Total {{ mb_strtolower($section['title']) }}</td><td class="{{ $num }}">{{ $f($t[$section['key']][0]) }}</td>@if ($cmp)<td class="{{ $num }}">{{ $f($t[$section['key']][1]) }}</td>@endif</tr>
        @if ($section['key'] === 'direct')
            <tr class="{{ $tot }}"><td></td><td>Gross profit</td><td class="{{ $num }}">{{ $f($t['gross_profit'][0]) }}</td>@if ($cmp)<td class="{{ $num }}">{{ $f($t['gross_profit'][1]) }}</td>@endif</tr>
        @elseif ($section['key'] === 'operating')
            <tr class="{{ $tot }}"><td></td><td>Operating profit</td><td class="{{ $num }}">{{ $f($t['operating_profit'][0]) }}</td>@if ($cmp)<td class="{{ $num }}">{{ $f($t['operating_profit'][1]) }}</td>@endif</tr>
        @endif
    @endforeach
    <tr class="{{ $tot }}"><td></td><td>{{ $isLandlord ? 'Net income to the owner' : 'Net profit for the period' }}</td><td class="{{ $num }}">{{ $f($t['net_profit'][0]) }}</td>@if ($cmp)<td class="{{ $num }}">{{ $f($t['net_profit'][1]) }}</td>@endif</tr>
    @if (! $isLandlord && $t['revenue'][0])
        <tr><td></td><td class="{{ $pdf ? 'small' : 'text-xs text-slate-500' }}">Net margin</td><td class="{{ $num }} {{ $pdf ? 'small' : 'text-xs text-slate-500' }}">{{ number_format($t['net_profit'][0] / $t['revenue'][0] * 100, 1) }}%</td>@if ($cmp)<td class="{{ $num }} {{ $pdf ? 'small' : 'text-xs text-slate-500' }}">{{ $t['revenue'][1] ? number_format($t['net_profit'][1] / $t['revenue'][1] * 100, 1).'%' : '' }}</td>@endif</tr>
    @endif
    </tbody>
</table>
</div>
<p class="{{ $pdf ? 'small' : 'text-xs text-slate-500' }}">Figures exclude VAT. {{ $isLandlord ? 'Revenue is the owner\'s rental income; channel costs are OTA commissions and fees; the management fee is Gala Guests\' fee for the period.' : 'Revenue is Gala Guests\' own income (management fees and cleaning recovery). Guest rent collected for landlords is client money, not Gala revenue.' }}</p>

@if ($pdf)<div class="page-break"></div>@endif

{{-- Balance sheet --}}
<h2 id="bs" class="{{ $pdf ? '' : 'text-lg font-semibold text-brand-950' }}">Balance sheet as at {{ \Carbon\CarbonImmutable::parse($p['period']['to'])->format('j M Y') }}</h2>
@unless ($p['bs']['balanced'])<div class="{{ $pdf ? 'alert' : 'rounded-2xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800' }}">The balance sheet does not balance. Check the ledger integrity on the Ledgers page.</div>@endunless
@if ($p['bs']['suspense'] !== 0)<div class="{{ $pdf ? 'alert' : 'rounded-2xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900' }}">{{ Money::format(Money::decimal(abs($p['bs']['suspense']))) }} AED sits in Suspense (bank lines not yet categorised). Categorise them in Bank → Match review so expenses and income land in the right account.</div>@endif
<div class="{{ $pdf ? '' : 'card overflow-x-auto' }}">
<table class="{{ $pdf ? 'lines' : 'table' }}">
    <thead><tr><th style="width:12%">Code</th><th>Account</th><th class="{{ $num }}">{{ \Carbon\CarbonImmutable::parse($p['period']['to'])->format('j M Y') }}</th>@if ($cmp)<th class="{{ $num }}">{{ \Carbon\CarbonImmutable::parse($p['period']['compare']['to'])->format('j M Y') }}</th>@endif</tr></thead>
    <tbody>
    @foreach ($p['bs']['groups'] as $group)
        <tr class="{{ $grp }}"><td colspan="{{ $cols }}">{{ $group['title'] }}</td></tr>
        @foreach ($group['rows'] as $r)
            <tr><td>{{ $r['code'] }}</td><td>{{ $r['name'] }}</td><td class="{{ $num }}">{{ $f($r['amount']) }}</td>@if ($cmp)<td class="{{ $num }}">{{ $f($r['compare']) }}</td>@endif</tr>
        @endforeach
        <tr class="{{ $sub }}"><td></td><td>Total {{ mb_strtolower($group['title']) }}</td><td class="{{ $num }}">{{ $f($p['bs']['totals'][$group['key']][0]) }}</td>@if ($cmp)<td class="{{ $num }}">{{ $f($p['bs']['totals'][$group['key']][1]) }}</td>@endif</tr>
    @endforeach
    <tr class="{{ $tot }}"><td></td><td>Total liabilities and equity</td><td class="{{ $num }}">{{ $f($p['bs']['totals']['liabilities_and_equity'][0]) }}</td>@if ($cmp)<td class="{{ $num }}">{{ $f($p['bs']['totals']['liabilities_and_equity'][1]) }}</td>@endif</tr>
    </tbody>
</table>
</div>

@if ($p['cf'])
@if ($pdf)<div class="page-break"></div>@endif
{{-- Cash flow --}}
<h2 id="cf" class="{{ $pdf ? '' : 'text-lg font-semibold text-brand-950' }}">Cash flow (direct method)</h2>
@unless ($p['cf']['ties'])<div class="{{ $pdf ? 'alert' : 'rounded-2xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800' }}">The cash flow does not tie to the bank balances.</div>@endunless
<div class="{{ $pdf ? '' : 'card overflow-x-auto' }}">
<table class="{{ $pdf ? 'lines' : 'table' }}">
    <thead>{!! $head !!}</thead>
    <tbody>
    <tr class="{{ $sub }}"><td></td><td>Cash at start of period</td><td class="{{ $num }}">{{ $f($p['cf']['opening'][0]) }}</td>@if ($cmp)<td class="{{ $num }}">{{ $f($p['cf']['opening'][1]) }}</td>@endif</tr>
    @foreach ($p['cf']['sections'] as $section)
        @continue($section['rows']->isEmpty())
        <tr class="{{ $grp }}"><td colspan="{{ $cols }}">{{ $section['title'] }}</td></tr>
        @foreach ($section['rows'] as $r)
            <tr><td>{{ $r['code'] }}</td><td>{{ $r['amount'] >= 0 ? 'Received' : 'Paid' }}: {{ $r['name'] }}</td><td class="{{ $num }}">{{ $f($r['amount']) }}</td>@if ($cmp)<td class="{{ $num }}">{{ $f($r['compare']) }}</td>@endif</tr>
        @endforeach
        <tr class="{{ $sub }}"><td></td><td>Net cash: {{ mb_strtolower($section['title']) }}</td><td class="{{ $num }}">{{ $f($section['total'][0]) }}</td>@if ($cmp)<td class="{{ $num }}">{{ $f($section['total'][1]) }}</td>@endif</tr>
    @endforeach
    <tr class="{{ $sub }}"><td></td><td>Net change in cash</td><td class="{{ $num }}">{{ $f($p['cf']['net'][0]) }}</td>@if ($cmp)<td class="{{ $num }}">{{ $f($p['cf']['net'][1]) }}</td>@endif</tr>
    <tr class="{{ $tot }}"><td></td><td>Cash at end of period</td><td class="{{ $num }}">{{ $f($p['cf']['closing'][0]) }}</td>@if ($cmp)<td class="{{ $num }}">{{ $f($p['cf']['closing'][1]) }}</td>@endif</tr>
    </tbody>
</table>
</div>
<p class="{{ $pdf ? 'small' : 'text-xs text-slate-500' }}">Cash is every bank account in the books, including the client money account. At {{ \Carbon\CarbonImmutable::parse($p['period']['to'])->format('j M Y') }} Gala Guests owes landlords {{ Money::format(Money::decimal($p['cf']['client_money']['liability'])) }} AED (Client Money){{ $p['cf']['client_money']['has_client_bank'] ? ' and the client money bank account holds '.Money::format(Money::decimal($p['cf']['client_money']['bank'])).' AED' : '' }}.</p>
@endif

@if ($pdf)<div class="page-break"></div>@endif
{{-- Trial balance --}}
<h2 id="tb" class="{{ $pdf ? '' : 'text-lg font-semibold text-brand-950' }}">Trial balance</h2>
@php $x = $p['tb']['totals']; @endphp
<div class="{{ $pdf ? '' : 'card overflow-x-auto' }}">
<table class="{{ $pdf ? 'lines' : 'table' }}">
    <thead><tr><th>Code</th><th>Account</th><th class="{{ $num }}">Opening Dr</th><th class="{{ $num }}">Opening Cr</th><th class="{{ $num }}">Period Dr</th><th class="{{ $num }}">Period Cr</th><th class="{{ $num }}">Closing Dr</th><th class="{{ $num }}">Closing Cr</th></tr></thead>
    <tbody>
    @foreach ($p['tb']['rows'] as $r)
        <tr><td>{{ $r['code'] }}</td><td>{{ $r['name'] }}</td>
            @foreach (['opening_debit', 'opening_credit', 'debit', 'credit', 'closing_debit', 'closing_credit'] as $c)<td class="{{ $num }}">{{ $r[$c] ? $f($r[$c]) : '' }}</td>@endforeach</tr>
    @endforeach
    <tr class="{{ $tot }}"><td></td><td>Total{{ $p['tb']['balanced'] ? '' : ' (NOT BALANCED)' }}</td>
        @foreach (['opening_debit', 'opening_credit', 'debit', 'credit', 'closing_debit', 'closing_credit'] as $c)<td class="{{ $num }}">{{ $f($x[$c]) }}</td>@endforeach</tr>
    </tbody>
</table>
</div>
