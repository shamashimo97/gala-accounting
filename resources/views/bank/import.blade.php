@php use App\Support\Money; use Illuminate\Support\Str; @endphp
<x-layouts.app :title="$import->original_name">
    <x-slot:subtitle>{{ $import->bankAccount->name }} · {{ $import->bankAccount->maskedIban() }} · uploaded @dubai($import->created_at) by {{ $import->importedBy?->name }} · SHA-256 {{ substr($import->sha256, 0, 16) }}…</x-slot:subtitle>
    <x-slot:actions>
        <a class="btn btn-secondary" href="{{ route('bank.imports.file', $import) }}">Original file</a>
        <a class="btn btn-secondary" href="{{ route('bank.upload') }}">Uploads</a>
    </x-slot:actions>

    @if ($import->status === 'discarded')
        <div class="card p-6 text-sm text-slate-600">This preview was discarded. Nothing was imported from it.</div>
    @elseif ($preview)
        @php $o = $preview['options'] ?? []; $ccy = $import->bankAccount->currency; @endphp
        @if ($preview['error'] ?? null)
            <div class="rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800" role="alert">{{ $preview['error'] }}</div>
        @endif

        <div class="grid gap-4 lg:grid-cols-4">
            @foreach ([['Opening balance', isset($preview['opening']) ? Money::format(Money::decimal($preview['opening'])) : 'Not in the file'], ['Closing balance', isset($preview['closing']) ? Money::format(Money::decimal($preview['closing'])) : 'Not in the file'],
                ['New lines', $preview['new'] ?? 0], ['Already held (skipped)', $preview['duplicates'] ?? 0]] as [$label, $value])
                <div class="card p-5"><div class="text-xs font-medium tracking-wide text-slate-500 uppercase">{{ $label }}</div><div class="mt-2 text-2xl font-semibold tabular-nums text-slate-900">{{ $value }}</div></div>
            @endforeach
        </div>

        <div class="card divide-y divide-slate-100">
            <div class="card-header"><h2 class="card-title">Checks before commit</h2><span class="text-xs text-slate-500">Read as {{ strtoupper($preview['parser'] ?? '?') }} · {{ $preview['from'] ?? '' }} to {{ $preview['to'] ?? '' }}</span></div>
            @foreach ($preview['checks'] ?? [] as $check)
                <div class="flex items-start justify-between gap-4 px-5 py-3 text-sm">
                    <div><div class="font-medium text-slate-900">{{ $check['label'] }}</div><div class="text-slate-600">{{ $check['detail'] }}</div></div>
                    <span class="badge shrink-0 {{ $check['ok'] ? 'bg-emerald-100 text-emerald-800' : (($check['blocking'] ?? true) ? 'bg-red-100 text-red-800' : 'bg-amber-100 text-amber-800') }}">{{ $check['ok'] ? 'Pass' : (($check['blocking'] ?? true) ? 'Blocks commit' : 'Check') }}</span>
                </div>
            @endforeach
        </div>

        @can('manage-bank')
            <div class="flex flex-wrap items-center gap-3">
                <form method="POST" action="{{ route('bank.imports.confirm', $import) }}">@csrf
                    <button class="btn btn-primary" @disabled(! ($preview['can_commit'] ?? false))>Commit {{ $preview['new'] ?? 0 }} {{ Str::plural('line', $preview['new'] ?? 0) }}</button>
                </form>
                <form method="POST" action="{{ route('bank.imports.discard', $import) }}">@csrf<button class="btn btn-danger">Discard</button></form>
                <span class="text-xs text-slate-500">Committing imports the lines and looks for matches. Nothing is posted to the ledger until you confirm a match.</span>
            </div>

            <details class="card p-5" @if (($preview['needs_mapping'] ?? false) || ! ($preview['can_commit'] ?? false)) open @endif>
                <summary class="card-title cursor-pointer">Reading settings and column mapping</summary>
                <form method="POST" action="{{ route('bank.imports.remap', $import) }}" class="mt-4 space-y-4">@csrf
                    @if (! empty($preview['headers']))
                        <p class="text-sm text-slate-600">Tell the system which column of the file is which. Use either one signed amount column, or a money-out and a money-in column. The mapping can be saved as this bank's layout and is then used for every later upload.</p>
                        <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                            @foreach ($fields as $key => $label)
                                <div><label class="label" for="col_{{ $key }}">{{ $label }}</label>
                                    <select class="input" id="col_{{ $key }}" name="columns[{{ $key }}]"><option value="">Find automatically</option>
                                        @foreach ($preview['headers'] as $header)<option value="{{ $header }}" @selected(($o['columns'][$key] ?? '') === $header)>{{ $header }}</option>@endforeach
                                    </select></div>
                            @endforeach
                        </div>
                    @endif
                    <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                        <x-select name="date_format" label="Date format" :value="$o['date_format'] ?? ''" placeholder="Recognise automatically" :options="['d/m/Y' => 'Day/month/year (31/10/2026)', 'm/d/Y' => 'Month/day/year (10/31/2026)', 'Y-m-d' => 'Year-month-day (2026-10-31)', 'd-m-Y' => 'Day-month-year (31-10-2026)', 'd M Y' => '31 Oct 2026', 'd.m.Y' => '31.10.2026']" />
                        <x-field name="opening_balance" label="Opening balance" :value="$o['opening_balance'] ?? ''" help="Only when the file does not carry it." />
                        <x-field name="closing_balance" label="Closing balance" :value="$o['closing_balance'] ?? ''" help="Only when the file does not carry it." />
                        @if ($ccy !== 'AED')<x-field name="fx_rate" label="Rate {{ $ccy }} to AED" :value="$o['fx_rate'] ?? ''" help="The rate at the bank date. Lines are posted in AED at this rate." />@endif
                        <x-field name="save_profile" label="Save as this bank's layout" :value="$o['save_profile'] ?? ''" help="A name, for example the bank's. Leave empty not to save." />
                    </div>
                    <input type="hidden" name="invert_sign" value="0">
                    <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="invert_sign" value="1" @checked($o['invert_sign'] ?? false)> Amounts are the wrong way round (the bank shows money out as positive)</label>
                    <button class="btn btn-secondary">Read again</button>
                </form>
            </details>
        @endcan

        <div class="grid gap-4 xl:grid-cols-2">
            <div class="card overflow-hidden">
                <div class="card-header"><h2 class="card-title">The file</h2><a class="text-sm text-brand-600 hover:underline" href="{{ route('bank.imports.file', $import) }}">Open original</a></div>
                @if (! empty($preview['sample']))
                    <div class="max-h-[36rem] overflow-auto"><table class="table"><tbody>
                        @foreach ($preview['sample'] as $row)<tr>@foreach ((array) $row as $cell)<td class="whitespace-nowrap font-mono text-xs">{{ $cell }}</td>@endforeach</tr>@endforeach
                    </tbody></table></div>
                @else
                    <pre class="max-h-[36rem] overflow-auto px-5 py-4 font-mono text-xs whitespace-pre-wrap text-slate-700">{{ $preview['text'] ?? 'No text could be shown for this file. Open the original to compare.' }}</pre>
                @endif
            </div>
            <div class="card overflow-hidden">
                <div class="card-header"><h2 class="card-title">What was read</h2><span class="text-xs text-slate-500">{{ count($preview['rows'] ?? []) }} lines</span></div>
                <div class="max-h-[36rem] overflow-auto">
                    <table class="table">
                        <thead><tr><th>Date</th><th>Description</th><th>Reference</th><th class="text-right">Amount</th><th class="text-right">Balance</th><th>Cycle</th><th></th></tr></thead>
                        <tbody>
                        @forelse ($preview['rows'] ?? [] as $row)
                            <tr @class(['bg-slate-50 text-slate-400' => $row['duplicate'] ?? false, 'bg-red-50' => $row['locked'] ?? false])>
                                <td class="whitespace-nowrap">{{ $row['booked_on'] }}</td>
                                <td>{{ $row['description'] }}</td>
                                <td class="font-mono text-xs">{{ $row['reference'] }}</td>
                                <td class="text-right tabular-nums whitespace-nowrap {{ $row['amount'] < 0 ? 'text-red-700' : 'text-emerald-700' }}">{{ Money::format(Money::decimal($row['amount'])) }}</td>
                                <td class="text-right tabular-nums whitespace-nowrap">{{ isset($row['balance']) ? Money::format(Money::decimal($row['balance'])) : '' }}</td>
                                <td class="whitespace-nowrap">{{ $row['cycle'] ?? '' }}</td>
                                <td>@if ($row['duplicate'] ?? false)<span class="badge bg-slate-200 text-slate-600">Already held</span>@elseif ($row['locked'] ?? false)<span class="badge bg-red-100 text-red-800">Locked cycle</span>@else<span class="badge bg-emerald-100 text-emerald-800">New</span>@endif</td>
                            </tr>
                        @empty
                            <tr><td colspan="7" class="text-slate-500">No lines were read. Map the columns above, or check the file.</td></tr>
                        @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    @else
        <div class="card overflow-x-auto">
            <div class="card-header"><h2 class="card-title">{{ $import->rows }} lines committed @dubai($import->confirmed_at)</h2>
                <span class="text-xs text-slate-500">Opening {{ Money::format($import->opening_balance) }} · closing {{ Money::format($import->closing_balance) }} · read as {{ strtoupper($import->parser ?? '') }}</span></div>
            <table class="table">
                <thead><tr><th>Date</th><th>Description</th><th>Reference</th><th class="text-right">Amount</th><th class="text-right">Balance</th><th>Cycle</th><th>Status</th><th></th></tr></thead>
                <tbody>
                @foreach ($lines as $line)
                    <tr>
                        <td class="whitespace-nowrap">{{ $line->booked_on->format('d M Y') }}</td><td>{{ $line->description }}</td><td class="font-mono text-xs">{{ $line->reference }}</td>
                        <td class="text-right tabular-nums whitespace-nowrap">{{ Money::format($line->amount_fcy ?? $line->amount) }}</td>
                        <td class="text-right tabular-nums whitespace-nowrap">{{ $line->running_balance !== null ? Money::format($line->running_balance) : '' }}</td>
                        <td>{{ $line->cycle?->label() }}</td><td>@include('bank._status', ['status' => $line->status])</td>
                        <td class="text-right"><a class="text-brand-600 hover:underline" href="{{ route('bank.review', ['queue' => 'all', 'account' => $line->bank_account_id, 'cycle' => $line->bank_cycle_id, 'line' => $line->id]) }}">Open</a></td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
    @endif
</x-layouts.app>
