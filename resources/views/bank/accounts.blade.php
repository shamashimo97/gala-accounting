@php use App\Support\Money; use Illuminate\Support\Str; @endphp
<x-layouts.app title="Bank accounts">
    <x-slot:subtitle>Each account has its own ledger account. Landlords' money stays in the client money account; Gala Guests' own money in the operating account.</x-slot:subtitle>
    <x-slot:actions><a class="btn btn-secondary" href="{{ route('bank.index') }}">Bank cycles</a></x-slot:actions>

    <div class="card overflow-x-auto">
        <table class="table">
            <thead><tr><th>Account</th><th>Bank</th><th>IBAN</th><th>Type</th><th>Currency</th><th>Ledger</th><th class="text-right">Opening balance</th><th class="text-right">Balance per statements</th><th>File layout</th><th></th></tr></thead>
            <tbody>
            @forelse ($accounts as $account)
                <tr>
                    <td class="font-medium text-slate-900">{{ $account->name }} @unless ($account->active)<span class="badge bg-slate-100 text-slate-600">Inactive</span>@endunless</td>
                    <td>{{ $account->bank }}</td>
                    <td class="font-mono text-xs">{{ $account->maskedIban() }}</td>
                    <td>{{ \App\Models\BankAccount::TYPES[$account->type] ?? $account->type }}</td>
                    <td>{{ $account->currency }}</td>
                    <td>{{ $account->glCode() }} {{ $account->ledgerAccount?->name }}</td>
                    <td class="text-right tabular-nums">{{ Money::format($account->opening_balance) }}<div class="text-xs text-slate-500">at {{ $account->opening_date->format('d M Y') }}</div></td>
                    <td class="text-right tabular-nums">{{ Money::format(Money::decimal($balances[$account->id])) }}</td>
                    <td>{{ $account->profile?->name ?? 'Recognised automatically' }}</td>
                    <td class="text-right">
                        @can('manage-bank')
                            <details class="text-left">
                                <summary class="cursor-pointer text-brand-600">Edit</summary>
                                <form method="POST" action="{{ route('bank.accounts.update', $account) }}" class="mt-2 w-64 space-y-2">@csrf @method('PUT')
                                    <input class="input" name="name" value="{{ $account->name }}" aria-label="Name" required>
                                    <input class="input" name="bank" value="{{ $account->bank }}" aria-label="Bank" placeholder="Bank">
                                    <input class="input" name="iban" value="" aria-label="IBAN" placeholder="New IBAN (leave empty to keep)" autocomplete="off">
                                    <select class="input" name="bank_parser_profile_id" aria-label="File layout"><option value="">Recognise automatically</option>@foreach ($profiles as $id => $name)<option value="{{ $id }}" @selected($account->bank_parser_profile_id === $id)>{{ $name }}</option>@endforeach</select>
                                    <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="active" value="1" @checked($account->active)> Active</label>
                                    <button class="btn btn-secondary">Save</button>
                                </form>
                            </details>
                        @endcan
                    </td>
                </tr>
            @empty
                <tr><td colspan="10" class="text-slate-500">No bank account yet.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>

    @can('manage-bank')
        <form method="POST" action="{{ route('bank.accounts.store') }}" class="card space-y-4 p-5">@csrf
            <h2 class="card-title">Add a bank account</h2>
            <p class="text-sm text-slate-600">The opening balance is posted to the ledger on the opening date against Opening Balances. The opening balance and currency cannot be changed afterwards, so check them against the statement.</p>
            <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                <x-field name="name" label="Name" required />
                <x-field name="bank" label="Bank" />
                <x-field name="iban" label="IBAN" help="Shown masked everywhere, last four digits only." autocomplete="off" />
                <x-select name="type" label="Type" :options="\App\Models\BankAccount::TYPES" />
                <x-field name="currency" label="Currency" value="AED" maxlength="3" required />
                <x-field name="opening_date" label="Opening date" type="date" value="2026-10-01" required />
                <x-field name="opening_balance" label="Opening balance" value="0.00" help="In the account's own currency." />
                <x-field name="opening_rate" label="Rate to AED" help="Only for an account that is not in AED." />
            </div>
            <button class="btn btn-primary">Add account</button>
        </form>
    @endcan
</x-layouts.app>
