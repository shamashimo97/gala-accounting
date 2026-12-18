<x-layouts.app title="Reconciliation">
    <x-slot:subtitle>Eight checks run every night at 04:00 and whenever you ask. Anything that does not tie becomes a discrepancy.</x-slot:subtitle>
    <x-slot:actions>
        <a class="btn btn-secondary" href="{{ route('reconciliation.payouts') }}">Payouts side by side</a>
        <a class="btn btn-secondary" href="{{ route('discrepancies.index') }}">Discrepancies</a>
        @can('export-audit-pack')<a class="btn btn-secondary" href="{{ route('audit-pack.form') }}">Audit pack</a>@endcan
        @can('run-reconciliation')<form method="POST" action="{{ route('reconciliation.run') }}">@csrf<button class="btn btn-primary">Run all checks now</button></form>@endcan
    </x-slot:actions>

    @if ($blocking)
        <div class="rounded-2xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800" role="alert">
            {{ $blocking }} open high-severity {{ $blocking === 1 ? 'discrepancy is' : 'discrepancies are' }} blocking conversion of the reservation concerned and locking of the month concerned.
            <a class="font-semibold underline" href="{{ route('discrepancies.index') }}">Review</a>
        </div>
    @endif

    <div class="card overflow-x-auto">
        <div class="card-header">
            <h2 class="card-title">Checks</h2>
            <span class="text-xs text-slate-500">
                @if ($run) Last run @dubai($run->finished_at) · {{ $run->triggeredBy?->name ?? ucfirst($run->source) }} · {{ $run->raised }} raised, {{ $run->cleared }} cleared
                @else Not run yet @endif
            </span>
        </div>
        <table class="table">
            <thead><tr><th>#</th><th>Check</th><th>Result</th><th class="text-right">Checked</th><th class="text-right">Open</th><th></th></tr></thead>
            <tbody>
            @foreach ($checks as $key => $label)
                @php $result = $run?->results[$key] ?? null; $n = $open[$key] ?? 0; @endphp
                <tr>
                    <td class="text-slate-500">{{ $loop->iteration }}</td>
                    <td class="font-medium text-slate-900">{{ $label }}@if ($result['note'] ?? null)<div class="text-xs font-normal text-slate-500">{{ $result['note'] }}</div>@endif</td>
                    <td>
                        @if (! $result)<span class="badge bg-slate-100 text-slate-600">Not run</span>
                        @elseif ($result['status'] === 'error')<span class="badge bg-red-100 text-red-800">Could not run</span>
                        @elseif ($n > 0)<span class="badge bg-amber-100 text-amber-800">Needs attention</span>
                        @else<span class="badge bg-emerald-100 text-emerald-800">All ties</span>@endif
                    </td>
                    <td class="text-right tabular-nums">{{ $result ? number_format($result['checked']) : '—' }}</td>
                    <td class="text-right tabular-nums">{{ $n }}</td>
                    <td class="text-right">@if ($n)<a class="text-brand-600 hover:underline" href="{{ route('discrepancies.index', ['check' => $key]) }}">View</a>@endif</td>
                </tr>
            @endforeach
            </tbody>
        </table>
    </div>

    @can('import-statements')
        <div class="grid gap-4 lg:grid-cols-2">
            <form method="POST" enctype="multipart/form-data" action="{{ route('reconciliation.imports.channel') }}" class="card space-y-4 p-5">@csrf
                <h2 class="card-title">Import a channel payout statement</h2>
                <p class="text-sm text-slate-600">A CSV from Airbnb, Booking.com, Expedia, Blueground, Travel Station or Stripe, in AED. Each line is matched to its reservation by confirmation code.</p>
                <div class="grid gap-4 sm:grid-cols-2">
                    <x-select name="channel_id" label="Channel" :options="$channels->pluck('name', 'id')->all()" />
                    <div>
                        <label class="label" for="channel_file">File (CSV)</label>
                        <input class="input" type="file" id="channel_file" name="file" accept=".csv,.txt" required>
                    </div>
                </div>
                <details class="text-sm">
                    <summary class="cursor-pointer text-brand-600">The columns were not recognised</summary>
                    <p class="help mt-2">Type the column heading exactly as it appears in the file. Leave a box empty to let the system find it.</p>
                    <div class="mt-2 grid gap-3 sm:grid-cols-2">
                        <x-field name="columns[date]" label="Payout date column" />
                        <x-field name="columns[reference]" label="Booking reference column" />
                        <x-field name="columns[amount]" label="Amount column" />
                        <x-field name="columns[payout_reference]" label="Payout batch column (optional)" />
                    </div>
                    <label class="mt-3 flex items-center gap-2"><input type="checkbox" name="date_format" value="mdy"> Dates are written month first (US style, 10/25/2026)</label>
                </details>
                <button class="btn btn-primary">Import statement</button>
            </form>

            <form method="POST" enctype="multipart/form-data" action="{{ route('reconciliation.imports.bank') }}" class="card space-y-4 p-5">@csrf
                <h2 class="card-title">Import a bank statement</h2>
                <p class="text-sm text-slate-600">CSV or MT940 from Gala Guests' bank account. Money in is matched to channel payouts; money out to landlord payouts, government fees and supplier payments.</p>
                <div>
                    <label class="label" for="bank_file">File (CSV or MT940)</label>
                    <input class="input" type="file" id="bank_file" name="file" accept=".csv,.txt,.sta,.mt940,.940" required>
                </div>
                <details class="text-sm">
                    <summary class="cursor-pointer text-brand-600">The columns were not recognised</summary>
                    <p class="help mt-2">Type the column heading exactly as it appears in the file. Use either one amount column, or a debit and a credit column.</p>
                    <div class="mt-2 grid gap-3 sm:grid-cols-2">
                        <x-field name="columns[date]" label="Date column" />
                        <x-field name="columns[amount]" label="Amount column" />
                        <x-field name="columns[debit]" label="Money out column" />
                        <x-field name="columns[credit]" label="Money in column" />
                        <x-field name="columns[description]" label="Description column" />
                        <x-field name="columns[reference]" label="Reference column" />
                    </div>
                    <label class="mt-3 flex items-center gap-2"><input type="checkbox" name="date_format" value="mdy"> Dates are written month first (US style)</label>
                </details>
                <button class="btn btn-primary">Import statement</button>
            </form>
        </div>
    @endcan

    <div class="card overflow-x-auto">
        <div class="card-header"><h2 class="card-title">Imported statements</h2></div>
        <table class="table">
            <thead><tr><th>Imported</th><th>Kind</th><th>File</th><th>Covers</th><th class="text-right">Lines</th><th>By</th></tr></thead>
            <tbody>
            @forelse ($imports as $import)
                <tr>
                    <td class="whitespace-nowrap">@dubai($import->created_at)</td>
                    <td>{{ $import->kind === 'bank' ? 'Bank' : $import->channel?->name.' payouts' }}</td>
                    <td><a class="font-medium text-brand-600 hover:underline" href="{{ route('reconciliation.imports.show', $import) }}">{{ $import->original_name }}</a></td>
                    <td class="whitespace-nowrap">{{ $import->from_date?->format('d M Y') }} – {{ $import->to_date?->format('d M Y') }}</td>
                    <td class="text-right tabular-nums">{{ $import->rows }}</td>
                    <td>{{ $import->importedBy?->name }}</td>
                </tr>
            @empty
                <tr><td colspan="6" class="text-slate-500">Nothing imported yet. Until a channel statement or bank statement is imported, payouts are checked against what was recorded by hand.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
</x-layouts.app>
