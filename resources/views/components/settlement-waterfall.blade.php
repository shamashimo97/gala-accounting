@props(['w', 'title' => 'From guest paid to zero'])
@php use App\Support\Money; @endphp
<div class="card overflow-x-auto">
    <div class="card-header"><h2 class="card-title">{{ $title }}</h2><span class="text-xs text-slate-500">Running balance, ends at {{ Money::format($w['balance']) }}</span></div>
    <table class="table">
        <thead><tr><th>Step</th><th class="text-right">%</th><th class="text-right">Amount (AED)</th><th class="text-right">Balance (AED)</th><th>Note</th></tr></thead>
        <tbody>
        @foreach ($w['rows'] as $row)
            <tr @class(['font-semibold bg-slate-50' => $row['kind'] !== 'less'])>
                <td>{{ $row['kind'] === 'less' ? 'Less ' : ($row['kind'] === 'total' ? '= ' : '') }}{{ $row['label'] }}</td>
                <td class="text-right tabular-nums">{{ $row['percent'] !== null ? $row['percent'].'%' : '' }}</td>
                <td class="text-right tabular-nums">{{ $row['kind'] === 'total' ? '' : Money::format($row['amount']) }}</td>
                <td class="text-right tabular-nums">{{ Money::format($row['balance']) }}</td>
                <td class="text-xs text-slate-500">{{ $row['note'] }}</td>
            </tr>
            @if ($row['kind'] === 'start')
                @foreach ($w['guest_items'] as $item)
                    <tr class="text-slate-500"><td class="pl-10">{{ $item['label'] }}</td><td></td><td class="text-right tabular-nums">{{ Money::format($item['amount']) }}</td><td></td><td></td></tr>
                @endforeach
            @endif
        @endforeach
        </tbody>
    </table>
    <p class="border-t border-slate-200 px-5 py-3 text-xs text-slate-500">
        The owner receives {{ Money::format($w['owner_receives']) }} for this reservation (rental share{{ collect($w['rows'])->contains(fn ($r) => str_starts_with($r['label'], 'VAT')) ? ' plus the VAT on the guest invoice' : '' }}).
        @if ($w['payout_check'])
            <span class="text-amber-700">The channel's payout figure is {{ Money::format($w['payout_check']['channel_figure']) }}, {{ Money::format($w['payout_check']['difference']) }} different from the payout worked out above.</span>
        @endif
    </p>
</div>
