@php use App\Support\Money; @endphp
{{-- Account ledger rows with a running balance. $rows from LedgerReports::accountLedger (amounts in fils). --}}
<table class="table">
    <thead><tr><th>Date</th><th>Entry</th><th>Stage</th><th>Description</th><th class="text-right">Debit</th><th class="text-right">Credit</th><th class="text-right">Balance</th></tr></thead>
    <tbody>
    @forelse ($rows as $row)
        <tr>
            <td class="whitespace-nowrap">{{ \Illuminate\Support\Carbon::parse($row['date'])->format('d M Y') }}</td>
            <td class="whitespace-nowrap"><a class="text-brand-600 hover:underline" href="{{ route('ledger.entry', $row['entry_id']) }}">{{ $row['ref'] }}</a></td>
            <td>{{ $row['stage'] }}</td>
            <td>{{ $row['description'] }}</td>
            <td class="text-right tabular-nums">{{ $row['debit'] ? Money::format(Money::decimal($row['debit'])) : '' }}</td>
            <td class="text-right tabular-nums">{{ $row['credit'] ? Money::format(Money::decimal($row['credit'])) : '' }}</td>
            <td class="text-right font-medium tabular-nums">{{ Money::format(Money::decimal($row['balance'])) }}</td>
        </tr>
    @empty
        <tr><td colspan="7" class="text-slate-500">Nothing has been posted to this account yet.</td></tr>
    @endforelse
    </tbody>
</table>
