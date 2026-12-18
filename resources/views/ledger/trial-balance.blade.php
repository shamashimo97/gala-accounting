@php use App\Support\Money; @endphp
<x-layouts.app title="Trial balance">
    <x-slot:subtitle>{{ $landlord ? $landlord->code.' · '.$landlord->legal_name : 'Gala Guests' }}{{ $asOf ? ', as at '.\Illuminate\Support\Carbon::parse($asOf)->format('d M Y') : ', to date' }}. Memo entries are not included.</x-slot:subtitle>
    <x-slot:actions>
        <a class="btn btn-secondary" href="{{ route('ledger.trial-balance', request()->query() + ['format' => 'csv']) }}">Export CSV</a>
    </x-slot:actions>

    <form method="GET" class="flex flex-wrap items-end gap-3">
        <div class="w-72">
            <label class="label" for="landlord_id">Books</label>
            <select class="input" id="landlord_id" name="landlord_id">
                <option value="">Gala Guests</option>
                @foreach ($landlords as $option)<option value="{{ $option->id }}" @selected($landlord?->id === $option->id)>{{ $option->code }} · {{ $option->legal_name }}</option>@endforeach
            </select>
        </div>
        <div class="w-44">
            <label class="label" for="as_of">As at</label>
            <input class="input" type="date" id="as_of" name="as_of" value="{{ $asOf }}">
        </div>
        <button class="btn btn-secondary">Show</button>
    </form>

    @if ($tb['balanced'])
        <div class="rounded-2xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800">Balanced: debits and credits are both {{ Money::format($tb['debit']) }}.</div>
    @else
        <div class="rounded-2xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800" role="alert">Not balanced: debits {{ Money::format($tb['debit']) }}, credits {{ Money::format($tb['credit']) }}.</div>
    @endif

    <div class="card overflow-x-auto">
        <table class="table">
            <thead><tr><th>Code</th><th>Account</th><th>Type</th><th class="text-right">Debit</th><th class="text-right">Credit</th></tr></thead>
            <tbody>
            @foreach ($tb['rows'] as $row)
                <tr @class(['text-slate-400' => ! $row['active']])>
                    <td>{{ $row['account']->code }}</td>
                    <td><a class="text-brand-600 hover:underline" href="{{ route('ledger.account', [$row['account']] + array_filter(['landlord_id' => $landlord?->id])) }}">{{ $row['account']->name }}</a></td>
                    <td>{{ ucfirst($row['account']->type) }}</td>
                    <td class="text-right tabular-nums">{{ $row['debit'] ? Money::format(Money::decimal($row['debit'])) : '' }}</td>
                    <td class="text-right tabular-nums">{{ $row['credit'] ? Money::format(Money::decimal($row['credit'])) : '' }}</td>
                </tr>
            @endforeach
            <tr class="font-semibold">
                <td></td><td>Total</td><td></td>
                <td class="text-right tabular-nums">{{ Money::format($tb['debit']) }}</td>
                <td class="text-right tabular-nums">{{ Money::format($tb['credit']) }}</td>
            </tr>
            </tbody>
        </table>
    </div>
</x-layouts.app>
