@php use App\Support\Money; use Illuminate\Support\Str; @endphp
<x-layouts.app :title="$cycle->account->name.' · '.$cycle->label()">
    <x-slot:subtitle>{{ $cycle->from_date->format('d M') }} – {{ $cycle->to_date->format('d M Y') }} · {{ $cycle->account->maskedIban() }} · {{ $cycle->account->currency }} · ledger account {{ $cycle->account->glCode() }}</x-slot:subtitle>
    <x-slot:actions>
        @include('bank._status', ['status' => $cycle->status, 'label' => $cycle->statusLabel()])
        <a class="btn btn-secondary" href="{{ route('bank.statement', [$cycle->account, 'pdf', 'from' => $cycle->from_date->toDateString(), 'to' => $cycle->to_date->toDateString()]) }}">Reconciliation PDF</a>
        <a class="btn btn-secondary" href="{{ route('bank.statement', [$cycle->account, 'xlsx', 'from' => $cycle->from_date->toDateString(), 'to' => $cycle->to_date->toDateString()]) }}">XLSX</a>
        <a class="btn btn-secondary" href="{{ route('bank.index', ['period' => $cycle->period]) }}">Bank cycles</a>
    </x-slot:actions>

    @php $f = $report['figures']; $fmt = fn ($fils) => $fils === null ? '—' : Money::format(Money::decimal($fils)); @endphp
    <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-5">
        @foreach ([['Opening balance', $fmt($f['opening'])], ['Money in', $fmt($f['money_in'])], ['Money out', $fmt($f['money_out'])], ['Closing balance', $fmt($f['closing'])], ['Lines matched', $f['matched'].' of '.$f['lines']]] as [$label, $value])
            <div class="card p-5"><div class="text-xs font-medium tracking-wide text-slate-500 uppercase">{{ $label }}</div><div class="mt-2 text-xl font-semibold tabular-nums text-slate-900">{{ $value }}</div></div>
        @endforeach
    </div>

    <div class="card divide-y divide-slate-100">
        <div class="card-header"><h2 class="card-title">Reconciliation</h2><span class="text-xs text-slate-500">{{ $report['ok'] ? 'Everything ties. The cycle can be locked.' : 'Not everything ties yet.' }}</span></div>
        @foreach ($report['checks'] as $check)
            <div class="flex items-start justify-between gap-4 px-5 py-3 text-sm">
                <div><div class="font-medium text-slate-900">{{ $check['label'] }}</div><div class="text-slate-600">{{ $check['detail'] }}</div></div>
                <span class="badge shrink-0 {{ $check['ok'] ? 'bg-emerald-100 text-emerald-800' : 'bg-red-100 text-red-800' }}">{{ $check['ok'] ? 'Pass' : 'Open' }}</span>
            </div>
        @endforeach
        <div class="flex flex-wrap items-center gap-3 px-5 py-4">
            @if ($cycle->isLocked())
                <span class="text-sm text-slate-600">Locked @dubai($cycle->locked_at). Read-only.</span>
                @can('unlock-bank-cycles')
                    <form method="POST" action="{{ route('bank.cycles.unlock', $cycle) }}" class="flex items-center gap-2">@csrf
                        <input class="input w-72" name="unlock_reason" placeholder="Reason for unlocking (goes to the audit log)" required>
                        <button class="btn btn-danger">Unlock</button>
                    </form>
                @else
                    <span class="text-xs text-slate-500">Only the Owner can unlock a cycle, with a reason.</span>
                @endcan
            @else
                @can('manage-bank')
                    <form method="POST" action="{{ route('bank.cycles.lock', $cycle) }}">@csrf<button class="btn btn-primary" @disabled(! $report['ok'])>Lock cycle</button></form>
                    @if ($f['unmatched'] + $f['suggested'] > 0)<a class="btn btn-secondary" href="{{ route('bank.review', ['account' => $cycle->bank_account_id, 'cycle' => $cycle->id]) }}">Match {{ $f['unmatched'] + $f['suggested'] }} open {{ Str::plural('line', $f['unmatched'] + $f['suggested']) }}</a>@endif
                    @if (! $cycle->uploaded_at)
                        <a class="btn btn-secondary" href="{{ route('bank.upload', ['account' => $cycle->bank_account_id]) }}">Upload statement</a>
                        @if ($cycle->to_date->isPast())
                            <form method="POST" action="{{ route('bank.cycles.no-movement', $cycle) }}" class="flex items-center gap-2">@csrf
                                <input class="input w-44" name="closing" placeholder="Closing balance" value="{{ Money::decimal($f['opening']) }}" required>
                                <button class="btn btn-secondary" title="The account did not move in this cycle">Confirm no movement</button>
                            </form>
                        @endif
                    @elseif ($cycle->statement_closing === null)
                        <form method="POST" action="{{ route('bank.cycles.closing', $cycle) }}" class="flex items-center gap-2">@csrf
                            <input class="input w-44" name="closing" placeholder="Statement closing balance" required><button class="btn btn-secondary">Save closing balance</button>
                        </form>
                    @endif
                @endcan
            @endif
            @if ($cycle->unlock_reason)<span class="text-xs text-slate-500">Last unlocked @dubai($cycle->unlocked_at): {{ $cycle->unlock_reason }}</span>@endif
        </div>
    </div>

    <div class="card overflow-x-auto">
        <div class="card-header"><h2 class="card-title">Bank lines</h2>
            <span class="text-xs text-slate-500">@foreach ($imports as $import)<a class="text-brand-600 hover:underline" href="{{ route('bank.imports.show', $import) }}">{{ $import->original_name }}</a>@unless ($loop->last) · @endunless @endforeach</span></div>
        <table class="table">
            <thead><tr><th>Date</th><th>Description</th><th>Reference</th><th class="text-right">Amount</th><th class="text-right">Balance</th><th>Status</th><th>Matched to</th><th>Journal</th><th></th></tr></thead>
            <tbody>
            @forelse ($lines as $line)
                <tr @class(['bg-red-50' => in_array($line->id, $untied, true)])>
                    <td class="whitespace-nowrap">{{ $line->booked_on->format('d M Y') }}</td>
                    <td>{{ $line->description }}</td>
                    <td class="font-mono text-xs">{{ $line->reference }}</td>
                    <td class="text-right tabular-nums whitespace-nowrap {{ $line->amount < 0 ? 'text-red-700' : 'text-emerald-700' }}">{{ Money::format($line->amount_fcy ?? $line->amount) }}</td>
                    <td class="text-right tabular-nums whitespace-nowrap">{{ $line->running_balance !== null ? Money::format($line->running_balance) : '' }}</td>
                    <td>@include('bank._status', ['status' => $line->status])@if (in_array($line->id, $untied, true))<div class="mt-1 text-xs text-red-700">Journals do not add up to the line</div>@endif</td>
                    <td class="text-xs">
                        @foreach ($line->matches as $match)
                            <div>@if ($match->kind === 'variance')<span class="font-semibold text-amber-700">{{ $match->categoryLabel() }} {{ Money::format($match->amount) }}</span>: {{ $match->note }}
                                @else{{ $match->expected?->description ?? $match->categoryLabel() }}@if ($match->note && ! $match->expected): {{ $match->note }}@endif @endif</div>
                        @endforeach
                    </td>
                    <td class="text-xs whitespace-nowrap">@foreach ($line->matches->pluck('journalEntry')->filter()->unique('id') as $entry)<a class="text-brand-600 hover:underline" href="{{ route('ledger.entry', $entry) }}">{{ $entry->ref }}</a><br>@endforeach</td>
                    <td class="text-right"><a class="text-brand-600 hover:underline" href="{{ route('bank.review', ['queue' => 'all', 'account' => $line->bank_account_id, 'cycle' => $cycle->id, 'line' => $line->id]) }}">Open</a></td>
                </tr>
            @empty
                <tr><td colspan="9" class="text-slate-500">No bank lines in this cycle yet.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
</x-layouts.app>
