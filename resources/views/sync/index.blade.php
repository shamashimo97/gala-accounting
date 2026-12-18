<x-layouts.app title="Hostaway sync">
    <x-slot:subtitle>Runs every day at 02:00 Dubai for check-ins from 120 days back to 365 days ahead. Read-only: nothing is ever written to Hostaway.</x-slot:subtitle>

    @unless ($configured)
        <div class="rounded-2xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900">
            Hostaway is not connected yet. Add <span class="font-mono">HOSTAWAY_ACCOUNT_ID</span> and <span class="font-mono">HOSTAWAY_CLIENT_SECRET</span> to the server's <span class="font-mono">.env</span> file, then use "Test connection".
        </div>
    @endunless

    @can('run-sync')
        <div class="card">
            <div class="card-header"><h2 class="card-title">Run now</h2></div>
            <form method="POST" action="{{ route('sync.store') }}" class="flex flex-wrap items-end gap-4 p-5">
                @csrf
                <div class="w-44"><x-field name="from" label="Check-in from" type="date" :value="$defaultFrom" /></div>
                <div class="w-44"><x-field name="to" label="Check-in to" type="date" :value="$defaultTo" /></div>
                <button class="btn btn-primary" name="action" value="window">Sync reservations</button>
                <button class="btn btn-secondary" name="action" value="listings">Sync listings only</button>
                <button class="btn btn-secondary" name="action" value="test">Test connection</button>
            </form>
            <p class="help px-5 pb-4">Re-running is safe: a reservation that has not changed in Hostaway is left untouched. Webhook: {{ $webhookConfigured ? 'configured' : 'not configured' }} (<span class="font-mono">{{ route('webhooks.hostaway') }}</span>).</p>
        </div>
    @endcan

    <div class="card overflow-x-auto">
        <div class="card-header"><h2 class="card-title">Recent runs</h2></div>
        <table class="table">
            <thead><tr><th>Started</th><th>Scope</th><th>Source</th><th>Result</th><th>Listings</th><th>Fetched</th><th>New</th><th>Changed</th><th>Unchanged</th><th>Internal skipped</th></tr></thead>
            <tbody>
            @forelse ($runs as $run)
                <tr>
                    <td class="whitespace-nowrap">@dubai($run->started_at)<div class="text-xs text-slate-500">{{ $run->startedBy?->name }}</div></td>
                    <td>{{ $run->scope }}<div class="text-xs text-slate-500">{{ collect($run->params)->map(fn ($v, $k) => is_array($v) ? "$k ".count($v) : "$k $v")->implode(' · ') }}</div></td>
                    <td>{{ $run->source }}</td>
                    <td>
                        <span @class(['badge', 'bg-emerald-100 text-emerald-800' => $run->status === 'completed', 'bg-red-100 text-red-800' => $run->status === 'failed', 'bg-amber-100 text-amber-800' => $run->status === 'running'])>{{ ucfirst($run->status) }}</span>
                        @if ($run->error)<div class="mt-1 max-w-md text-xs text-red-800">{{ $run->error }}</div>@endif
                    </td>
                    @foreach (['listings', 'fetched', 'created', 'updated', 'unchanged', 'skipped_internal'] as $key)
                        <td class="tabular-nums">{{ $run->counts[$key] ?? 0 }}</td>
                    @endforeach
                </tr>
            @empty
                <tr><td colspan="10" class="text-slate-500">No sync has run yet.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>

    <div class="card overflow-hidden">
        <div class="card-header"><h2 class="card-title">Finance field classification</h2></div>
        <p class="px-5 pt-4 text-sm text-slate-600">Each money field Hostaway sends is classified into one of our components. A field with no classification is never guessed: the reservation is flagged until an accountant classifies it here, and every reservation that uses it is then re-derived.</p>

        @if ($unclassified->isNotEmpty())
            <table class="table mt-4">
                <thead><tr><th>Not classified yet</th><th>Label</th><th>Type</th><th>Reservations</th><th></th></tr></thead>
                <tbody>
                @foreach ($unclassified as $field)
                    <tr>
                        <td class="font-mono text-xs">{{ $field->name }}</td>
                        <td>{{ $field->label }}</td>
                        <td>{{ $field->type }}</td>
                        <td class="tabular-nums">{{ $field->uses }}</td>
                        <td>
                            @can('resolve-discrepancies')
                                <form method="POST" action="{{ route('finance-field-mappings.store') }}" class="flex justify-end gap-2">
                                    @csrf
                                    <input type="hidden" name="hostaway_name" value="{{ $field->name }}">
                                    <select class="input w-64" name="code" required aria-label="Classification for {{ $field->name }}">
                                        <option value="">Classify as…</option>
                                        @foreach ($codes as $code)<option value="{{ $code->value }}">{{ $code->label() }}</option>@endforeach
                                    </select>
                                    <button class="btn btn-secondary">Save</button>
                                </form>
                            @endcan
                        </td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        @endif

        <table class="table mt-4">
            <thead><tr><th>Hostaway field</th><th>Classified as</th><th>Note</th></tr></thead>
            <tbody>
            @foreach ($mappings as $mapping)
                <tr>
                    <td class="font-mono text-xs">{{ $mapping->hostaway_name }}</td>
                    <td>{{ $mapping->code->label() }}</td>
                    <td class="text-slate-500">{{ $mapping->note }}</td>
                </tr>
            @endforeach
            </tbody>
        </table>

        @can('resolve-discrepancies')
            <form method="POST" action="{{ route('finance-field-mappings.store') }}" class="flex flex-wrap items-end gap-4 border-t border-slate-200 p-5">
                @csrf
                <div class="w-64"><x-field name="hostaway_name" label="Hostaway field name" help="Exactly as Hostaway names it; case is ignored." required /></div>
                <div class="w-64"><x-select name="code" label="Classify as" :options="collect($codes)->mapWithKeys(fn ($c) => [$c->value => $c->label()])->all()" /></div>
                <div class="min-w-48 flex-1"><x-field name="note" label="Note" /></div>
                <button class="btn btn-secondary">Add or change</button>
            </form>
        @endcan
    </div>
</x-layouts.app>
