@php use App\Support\Money; @endphp
<x-layouts.app title="Payouts and bank">
    <x-slot:subtitle>Transfers are always made by a person in the bank. This page records them, with the bank reference and proof.</x-slot:subtitle>

    <div class="card overflow-x-auto">
        <div class="card-header"><h2 class="card-title">Balances held for landlords</h2></div>
        <table class="table">
            <thead><tr><th>Landlord</th><th class="text-right">Held</th><th class="text-right">Kept back (not yet invoiced)</th><th class="text-right">Payable</th><th></th></tr></thead>
            <tbody>
            @forelse ($landlords as $row)
                <tr>
                    <td><a class="font-medium text-brand-600 hover:underline" href="{{ route('ledger.landlord', $row['landlord']) }}">{{ $row['landlord']->code }}</a> · {{ $row['landlord']->legal_name }}</td>
                    <td class="text-right tabular-nums">{{ Money::format($row['held']) }}</td>
                    <td class="text-right tabular-nums">{{ Money::format($row['hold_back']) }}</td>
                    <td class="text-right font-medium tabular-nums">{{ Money::format($row['payable']) }}</td>
                    <td class="text-right">@can('record-payouts')<a class="btn btn-secondary" href="{{ route('payouts.create', $row['landlord']) }}">Record payout</a>@endcan</td>
                </tr>
            @empty
                <tr><td colspan="5" class="text-slate-500">Nothing is held for any landlord.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>

    <div class="card overflow-x-auto">
        <div class="card-header"><h2 class="card-title">Payouts recorded</h2></div>
        <table class="table">
            <thead><tr><th>Ref</th><th>Paid on</th><th>Landlord</th><th class="text-right">Amount</th><th>Bank reference</th><th>Proof</th><th>Recorded by</th><th></th></tr></thead>
            <tbody>
            @forelse ($payouts as $payout)
                <tr @class(['text-slate-400' => $payout->status === 'reversed'])>
                    <td class="whitespace-nowrap"><a class="font-medium text-brand-600 hover:underline" href="{{ route('ledger.journals', ['pair_id' => $payout->pair_id]) }}">{{ $payout->ref }}</a></td>
                    <td class="whitespace-nowrap">{{ $payout->paid_on->format('d M Y') }}</td>
                    <td>{{ $payout->landlord->code }}</td>
                    <td class="text-right tabular-nums">{{ Money::format($payout->amount) }}</td>
                    <td>{{ $payout->bank_reference }}
                        @if ($payout->override_reason)<div class="text-xs text-amber-700">Override: {{ $payout->override_reason }} (payable was {{ Money::format($payout->payable_before) }})</div>@endif
                        @if ($payout->reversal_reason)<div class="text-xs">Reversed: {{ $payout->reversal_reason }}</div>@endif
                    </td>
                    <td>@foreach ($payout->attachments as $file)<a class="text-brand-600 hover:underline" href="{{ route('attachments.download', $file) }}">{{ \Illuminate\Support\Str::limit($file->original_name, 24) }}</a>@endforeach</td>
                    <td>{{ $payout->recordedBy?->name }}</td>
                    <td class="text-right">
                        @can('record-payouts')
                            @if ($payout->status === 'recorded')
                                <form method="POST" action="{{ route('payouts.reverse', $payout) }}" class="flex items-center justify-end gap-2">@csrf
                                    <input class="input w-40" name="reason" placeholder="Reason" aria-label="Reason for reversing {{ $payout->ref }}" required>
                                    <button class="btn btn-secondary">Reverse</button>
                                </form>
                            @endif
                        @endcan
                    </td>
                </tr>
            @empty
                <tr><td colspan="8" class="text-slate-500">No payouts recorded yet.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    {{ $payouts->links() }}

    <div class="card p-5">
        <h2 class="card-title">Government fees paid to the authority</h2>
        <p class="mt-1 text-sm text-slate-600">Gala Guests is holding <strong class="tabular-nums">{{ Money::format($govtFeesPayable) }}</strong> of Tourism Dirham and other government fees to pay over. Channel payouts received are recorded on each reservation's page.</p>
        @can('record-payouts')
            <form method="POST" action="{{ route('bank.govt-fees') }}" class="mt-4 flex flex-wrap items-end gap-3">@csrf
                <div class="w-40"><x-field name="amount" label="Amount paid" inputmode="decimal" required /></div>
                <div class="w-44"><x-field name="date" label="Paid on" type="date" :value="$today" required /></div>
                <div class="w-56"><x-field name="bank_reference" label="Bank reference" required /></div>
                <button class="btn btn-secondary">Record payment</button>
            </form>
        @endcan
    </div>
</x-layouts.app>
