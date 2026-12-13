@php use App\Support\Money; @endphp
<x-layouts.app :title="'Record payout · '.$landlord->code">
    <x-slot:subtitle>{{ $landlord->legal_name }}. Make the transfer in the bank first, then record it here with the proof.</x-slot:subtitle>

    <div class="grid gap-4 lg:grid-cols-2">
        <div class="card overflow-x-auto">
            <div class="card-header"><h2 class="card-title">What can be paid</h2></div>
            <table class="table">
                <tbody>
                <tr><td>Held by Gala Guests</td><td class="text-right tabular-nums">{{ Money::format($position['held']) }}</td></tr>
                @foreach ($position['items'] as $item)
                    <tr class="text-slate-600"><td>Kept back for {{ $item['hostaway_reservation_id'] }} ({{ $item['pro_forma'] }}, converts {{ $item['conversion_due'] ? \Carbon\CarbonImmutable::parse($item['conversion_due'])->format('d M') : 'later' }})</td><td class="text-right tabular-nums">{{ Money::format(-(float) $item['total']) }}</td></tr>
                @endforeach
                <tr class="font-semibold"><td>Payable</td><td class="text-right tabular-nums">{{ Money::format($position['payable']) }}</td></tr>
                </tbody>
            </table>
            <dl class="space-y-1 border-t border-slate-100 px-4 py-3 text-sm">
                <div class="flex justify-between gap-4"><dt class="text-slate-500">Pay to</dt><dd>{{ $landlord->bank_account_name ?? 'No bank details on file' }}</dd></div>
                <div class="flex justify-between gap-4"><dt class="text-slate-500">Bank</dt><dd>{{ $landlord->bank_name ?? '—' }}</dd></div>
                <div class="flex justify-between gap-4"><dt class="text-slate-500">IBAN</dt><dd class="font-mono">{{ $landlord->bank_iban ?? '—' }}</dd></div>
            </dl>
        </div>

        <form method="POST" enctype="multipart/form-data" action="{{ route('payouts.store', $landlord) }}" class="card space-y-4 p-5">@csrf
            <x-field name="amount" label="Amount transferred (AED)" inputmode="decimal" :value="(float) $position['payable'] > 0 ? $position['payable'] : ''" required />
            <x-field name="paid_on" label="Date of transfer" type="date" :value="$today" max="{{ $today }}" required />
            <x-field name="bank_reference" label="Bank reference" required />
            <div>
                <label class="label" for="proof">Proof of transfer</label>
                <input class="input" type="file" id="proof" name="proof" accept=".pdf,.jpg,.jpeg,.png,.heic" required>
                @error('proof')<p class="error">{{ $message }}</p>@enderror
            </div>
            @can('override-payouts')
                <x-field name="override_reason" label="Override reason (super admin, only if paying more than the payable amount)" />
            @endcan
            <div class="flex gap-2">
                <button class="btn btn-primary">Record payout</button>
                <a class="btn btn-secondary" href="{{ route('payouts.index') }}">Cancel</a>
            </div>
        </form>
    </div>
</x-layouts.app>
