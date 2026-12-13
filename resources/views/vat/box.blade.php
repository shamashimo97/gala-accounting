@php use App\Support\Money; @endphp
<x-layouts.app :title="($box === 'not-reported' ? 'Not reported' : 'Box '.$box).' · VAT return '.$r['period']">
    <x-slot:subtitle>{{ $label }} · {{ $r['label'] }}. Each line opens its invoice or expense, and from there its journal.</x-slot:subtitle>
    <x-slot:actions><a class="btn btn-secondary" href="{{ $landlord ? route('vat.landlord', [$landlord, $r['period']]) : route('vat.gala', $r['period']) }}">Back to the return</a></x-slot:actions>

    <div class="card overflow-x-auto">
        <table class="table">
            <thead><tr><th>Date</th><th>Reference</th><th>Counterparty</th><th>Description</th><th>Tax code</th><th class="text-right">Amount</th><th class="text-right">VAT</th></tr></thead>
            <tbody>
            @forelse ($items as $item)
                <tr>
                    <td class="whitespace-nowrap">{{ \Carbon\CarbonImmutable::parse($item['date'])->format('d M Y') }}</td>
                    <td class="whitespace-nowrap">
                        <a class="font-medium text-brand-600 hover:underline" href="{{ $item['kind'] === 'document' ? route('documents.show', $item['id']) : route('expenses.show', $item['id']) }}">{{ $item['ref'] }}</a>
                        @if ($item['master_serial'] ?? null)<div class="text-xs text-slate-500">{{ $item['master_serial'] }}</div>@endif
                        @if ($item['credit_note'] ?? false)<span class="badge bg-amber-100 text-amber-800">Credit note</span>@endif
                    </td>
                    <td>{{ $item['party'] }}</td>
                    <td>{{ $item['description'] }}@if ((float) ($item['blocked_vat'] ?? 0) != 0)<div class="text-xs text-slate-500">VAT of {{ Money::format($item['blocked_vat']) }} is not recoverable</div>@endif</td>
                    <td class="font-mono text-xs">{{ $item['tax_code'] }}</td>
                    <td class="text-right tabular-nums">{{ Money::format($item['amount']) }}</td>
                    <td class="text-right tabular-nums">{{ Money::format($item['vat']) }}</td>
                </tr>
            @empty
                <tr><td colspan="7" class="text-slate-500">No lines.</td></tr>
            @endforelse
            @if ($items)
                <tr class="font-semibold"><td colspan="5">Total</td>
                    <td class="text-right tabular-nums">{{ Money::format(Money::decimal(array_sum(array_map(fn ($i) => Money::fils($i['amount']), $items)))) }}</td>
                    <td class="text-right tabular-nums">{{ Money::format(Money::decimal(array_sum(array_map(fn ($i) => Money::fils($i['vat']), $items)))) }}</td></tr>
            @endif
            </tbody>
        </table>
    </div>
</x-layouts.app>
