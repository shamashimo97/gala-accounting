@php use App\Support\Money; use Illuminate\Support\Str; @endphp
<x-layouts.app title="Bank cycles">
    <x-slot:subtitle>Three statements a month per account. A cycle locks when the bank and the ledger agree to the fil; a month locks when all its cycles have.</x-slot:subtitle>
    <x-slot:actions>
        <a class="btn btn-secondary" href="{{ route('bank.accounts') }}">Bank accounts</a>
        @can('manage-bank')<a class="btn btn-primary" href="{{ route('bank.upload') }}">Upload statement</a>@endcan
    </x-slot:actions>

    @include('bank._tiles')

    @if ($accounts->isEmpty())
        <div class="card p-6 text-sm text-slate-600">No bank account yet. <a class="font-semibold text-brand-600 hover:underline" href="{{ route('bank.accounts') }}">Add the client money account and the operating account</a> with their balances at the opening date, then upload the first statement.</div>
    @endif

    @if ($due->isNotEmpty())
        <div class="card divide-y divide-slate-100">
            <div class="card-header"><h2 class="card-title">Statements due</h2></div>
            @foreach ($due as $cycle)
                <a class="flex items-center justify-between gap-4 px-5 py-3 text-sm hover:bg-slate-50" href="{{ route('bank.cycles.show', $cycle) }}">
                    <span><strong>{{ $cycle->account->name }}</strong> · {{ $cycle->label() }} · {{ $cycle->from_date->format('d M') }} – {{ $cycle->to_date->format('d M Y') }} ended {{ $cycle->days_late }} {{ Str::plural('day', $cycle->days_late) }} ago</span>
                    <span class="badge {{ $cycle->overdue ? 'bg-red-100 text-red-800' : 'bg-amber-100 text-amber-800' }}">{{ $cycle->overdue ? 'Overdue' : 'Due' }}</span>
                </a>
            @endforeach
        </div>
    @endif

    @if ($periods->isNotEmpty())
        <form method="GET" class="flex items-end gap-3">
            <div><label class="label" for="period">Month</label>
                <select class="input" id="period" name="period" onchange="this.form.submit()">
                    @foreach ($periods as $p)<option value="{{ $p }}" @selected($p === $period)>{{ \Carbon\CarbonImmutable::parse($p.'-01')->format('F Y') }}</option>@endforeach
                </select>
            </div>
        </form>
    @endif

    @foreach ($accounts as $account)
        <div class="card overflow-x-auto">
            <div class="card-header">
                <h2 class="card-title">{{ $account->name }} <span class="ml-2 font-normal text-slate-500">{{ \App\Models\BankAccount::TYPES[$account->type] ?? $account->type }} · {{ $account->maskedIban() }} · {{ $account->currency }} · ledger {{ $account->glCode() }}</span></h2>
                @if ($cycles->get($account->id)?->isNotEmpty())
                    @php $first = $cycles[$account->id]->first(); $last = $cycles[$account->id]->last(); @endphp
                    <span class="flex gap-3 text-sm">
                        <a class="text-brand-600 hover:underline" href="{{ route('bank.statement', [$account, 'pdf', 'from' => $first->from_date->toDateString(), 'to' => $last->to_date->toDateString()]) }}">Month reconciliation PDF</a>
                        <a class="text-brand-600 hover:underline" href="{{ route('bank.statement', [$account, 'xlsx', 'from' => $first->from_date->toDateString(), 'to' => $last->to_date->toDateString()]) }}">XLSX</a>
                    </span>
                @endif
            </div>
            @if ($account->recordedByHand())
                @can('manage-bank')
                    <details class="border-b border-slate-200 px-5 py-3">
                        <summary class="cursor-pointer text-sm font-medium text-brand-600">Record a {{ $account->type === 'crypto' ? 'crypto' : 'cash' }} movement</summary>
                        <form method="POST" action="{{ route('bank.accounts.records', $account) }}" enctype="multipart/form-data" class="mt-3 grid gap-3 sm:grid-cols-6">@csrf
                            <x-field name="date" type="date" label="Date" :value="\App\Support\Dubai::today()->toDateString()" required />
                            <x-field name="amount" label="Amount (AED, minus for money out)" placeholder="1500.00" required />
                            <div class="sm:col-span-2"><x-field name="description" label="What it is" placeholder="Guest paid cash, booking 123456" required /></div>
                            <x-field name="reference" label="Reference" />
                            <x-field name="receipt" type="file" label="Receipt (optional)" />
                            <div class="sm:col-span-6"><p class="help">A guest payment for a booking that was expected in the bank is easier from Missing money: it is recorded and matched in one step. Anything else is matched or explained next, like a bank line.</p><button class="btn btn-primary mt-2">Record</button></div>
                        </form>
                    </details>
                @endcan
            @endif
            <table class="table">
                <thead><tr><th>Cycle</th><th>Dates</th><th>Status</th><th class="text-right">Opening</th><th class="text-right">Closing</th><th class="text-right">Lines</th><th class="text-right">To confirm</th><th class="text-right">Unmatched</th><th></th></tr></thead>
                <tbody>
                @forelse ($cycles->get($account->id, []) as $cycle)
                    @php $n = $counts->get($cycle->id, collect())->pluck('n', 'status'); @endphp
                    <tr>
                        <td class="font-medium text-slate-900"><a class="hover:underline" href="{{ route('bank.cycles.show', $cycle) }}">{{ $cycle->label() }}</a></td>
                        <td class="whitespace-nowrap">{{ $cycle->from_date->format('d M') }} – {{ $cycle->to_date->format('d M Y') }}</td>
                        <td>@include('bank._status', ['status' => $cycle->status, 'label' => $cycle->statusLabel()])</td>
                        <td class="text-right tabular-nums">{{ $cycle->statement_opening !== null ? Money::format($cycle->statement_opening) : '—' }}</td>
                        <td class="text-right tabular-nums">{{ $cycle->statement_closing !== null ? Money::format($cycle->statement_closing) : '—' }}</td>
                        <td class="text-right tabular-nums">{{ $n->sum() }}</td>
                        <td class="text-right tabular-nums">{{ $n['suggested'] ?? 0 }}</td>
                        <td class="text-right tabular-nums">{{ $n['unmatched'] ?? 0 }}</td>
                        <td class="text-right whitespace-nowrap">
                            @if (($n['suggested'] ?? 0) + ($n['unmatched'] ?? 0) > 0)<a class="text-brand-600 hover:underline" href="{{ route('bank.review', ['account' => $account->id, 'cycle' => $cycle->id]) }}">Match</a> · @endif
                            <a class="text-brand-600 hover:underline" href="{{ route('bank.cycles.show', $cycle) }}">Open</a>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="9" class="text-slate-500">No cycles in this month for this account.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
    @endforeach
</x-layouts.app>
