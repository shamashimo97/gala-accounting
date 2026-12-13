<x-layouts.app title="Upload statement">
    <x-slot:subtitle>PDF, CSV, XLSX, MT940 or CAMT.053. You see what was read, next to the file, before anything is imported.</x-slot:subtitle>
    <x-slot:actions><a class="btn btn-secondary" href="{{ route('bank.index') }}">Bank cycles</a></x-slot:actions>

    @if ($accounts->isEmpty())
        <div class="card p-6 text-sm text-slate-600">Add a bank account first. <a class="font-semibold text-brand-600 hover:underline" href="{{ route('bank.accounts') }}">Bank accounts</a></div>
    @else
        <form method="POST" enctype="multipart/form-data" action="{{ route('bank.upload.preview') }}" class="card space-y-4 p-5" id="upload-form">@csrf
            <div class="grid gap-4 lg:grid-cols-3">
                <div>
                    <label class="label" for="bank_account_id">Bank account</label>
                    <select class="input" id="bank_account_id" name="bank_account_id" required>
                        @foreach ($accounts as $account)<option value="{{ $account->id }}" @selected(old('bank_account_id', request('account')) == $account->id)>{{ $account->name }} · {{ $account->maskedIban() }} · {{ $account->currency }}</option>@endforeach
                    </select>
                </div>
                <div class="lg:col-span-2">
                    <span class="label">Statement file</span>
                    <label for="file" id="drop" class="flex cursor-pointer flex-col items-center justify-center rounded-xl border-2 border-dashed border-slate-300 bg-slate-50 px-6 py-10 text-center text-sm text-slate-600 transition hover:border-brand-500">
                        <span class="font-semibold text-slate-900" id="drop-title">Drop the statement here, or click to choose</span>
                        <span class="mt-1 text-xs text-slate-500" id="drop-hint">PDF, CSV, XLSX, MT940 (.sta) or CAMT.053 (.xml), up to 20 MB</span>
                        <input class="sr-only" type="file" id="file" name="file" accept=".csv,.txt,.xlsx,.pdf,.xml,.sta,.mt940,.940" required>
                    </label>
                </div>
            </div>
            <div class="flex items-center justify-between gap-4">
                <p class="text-xs text-slate-500">The original file is kept unchanged with its SHA-256, who uploaded it and when, and every bank line links back to it.
                    @if ($ai) AI help is on: a PDF that cannot be read as text is sent to the Anthropic API to be read. @else PDFs are read as text. AI help for scanned PDFs is switched off in Settings. @endif</p>
                <button class="btn btn-primary">Read the statement</button>
            </div>
        </form>
    @endif

    @if ($due->isNotEmpty())
        <div class="card divide-y divide-slate-100">
            <div class="card-header"><h2 class="card-title">Waiting for a statement</h2></div>
            @foreach ($due as $cycle)
                <div class="flex items-center justify-between gap-4 px-5 py-3 text-sm">
                    <span><strong>{{ $cycle->account->name }}</strong> · {{ $cycle->label() }} · {{ $cycle->from_date->format('d M') }} – {{ $cycle->to_date->format('d M Y') }}</span>
                    <span class="badge {{ $cycle->overdue ? 'bg-red-100 text-red-800' : 'bg-amber-100 text-amber-800' }}">{{ $cycle->overdue ? 'Overdue by '.$cycle->days_late.' days' : 'Due' }}</span>
                </div>
            @endforeach
        </div>
    @endif

    @if ($previews->isNotEmpty())
        <div class="card overflow-x-auto">
            <div class="card-header"><h2 class="card-title">Previews not committed yet</h2></div>
            <table class="table"><tbody>
            @foreach ($previews as $import)
                <tr><td class="whitespace-nowrap">@dubai($import->created_at)</td><td>{{ $import->bankAccount?->name }}</td><td class="font-medium text-slate-900">{{ $import->original_name }}</td><td>{{ $import->importedBy?->name }}</td>
                    <td class="text-right"><a class="text-brand-600 hover:underline" href="{{ route('bank.imports.show', $import) }}">Continue</a></td></tr>
            @endforeach
            </tbody></table>
        </div>
    @endif

    <div class="card overflow-x-auto">
        <div class="card-header"><h2 class="card-title">Recent uploads</h2></div>
        <table class="table">
            <thead><tr><th>Committed</th><th>Account</th><th>File</th><th>Covers</th><th class="text-right">Lines</th><th>Read as</th><th>By</th><th>SHA-256</th></tr></thead>
            <tbody>
            @forelse ($recent as $import)
                <tr>
                    <td class="whitespace-nowrap">@dubai($import->confirmed_at ?? $import->created_at)</td>
                    <td>{{ $import->bankAccount?->name }}</td>
                    <td><a class="font-medium text-brand-600 hover:underline" href="{{ route('bank.imports.show', $import) }}">{{ $import->original_name }}</a></td>
                    <td class="whitespace-nowrap">{{ $import->from_date?->format('d M Y') }} – {{ $import->to_date?->format('d M Y') }}</td>
                    <td class="text-right tabular-nums">{{ $import->rows }}</td>
                    <td class="uppercase">{{ $import->parser }}</td>
                    <td>{{ $import->importedBy?->name }}</td>
                    <td class="font-mono text-xs text-slate-500">{{ substr($import->sha256, 0, 12) }}…</td>
                </tr>
            @empty
                <tr><td colspan="8" class="text-slate-500">No statement uploaded yet.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>

    <script>
        (function () {
            var drop = document.getElementById('drop'), input = document.getElementById('file');
            if (! drop) return;
            var show = function () {
                if (input.files.length) {
                    document.getElementById('drop-title').textContent = input.files[0].name;
                    document.getElementById('drop-hint').textContent = Math.max(1, Math.round(input.files[0].size / 1024)) + ' KB · press "Read the statement"';
                }
            };
            ['dragenter', 'dragover'].forEach(function (name) { drop.addEventListener(name, function (e) { e.preventDefault(); drop.classList.add('border-brand-500', 'bg-white'); }); });
            ['dragleave', 'drop'].forEach(function (name) { drop.addEventListener(name, function (e) { e.preventDefault(); drop.classList.remove('border-brand-500', 'bg-white'); }); });
            drop.addEventListener('drop', function (e) { if (e.dataTransfer.files.length) { input.files = e.dataTransfer.files; show(); } });
            input.addEventListener('change', show);
        })();
    </script>
</x-layouts.app>
