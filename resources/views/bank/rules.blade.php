<x-layouts.app title="Matching rules">
    <x-slot:subtitle>Narratives you have explained once. A line whose description contains the text is explained the same way and pre-selected for confirmation. A rule never posts on its own.</x-slot:subtitle>

    <div class="card overflow-x-auto">
        <table class="table">
            <thead><tr><th>Narrative contains</th><th>Direction</th><th>Explained as</th><th>Ledger account</th><th>Note</th><th class="text-right">Used</th><th>By</th><th></th></tr></thead>
            <tbody>
            @forelse ($rules as $rule)
                <tr @class(['text-slate-400' => ! $rule->active])>
                    <td class="font-mono text-xs font-semibold">{{ $rule->pattern }}</td>
                    <td>{{ ['in' => 'Money in', 'out' => 'Money out'][$rule->direction] ?? 'Either' }}</td>
                    <td>{{ \App\Models\BankLineMatch::EXPLANATIONS[$rule->category] ?? $rule->category }}</td>
                    <td>{{ $rule->gl_account ? ($glAccounts[$rule->gl_account] ?? $rule->gl_account) : '' }}</td>
                    <td>{{ $rule->note }}</td>
                    <td class="text-right tabular-nums">{{ $rule->hits }}</td>
                    <td>{{ $rule->createdBy?->name }}</td>
                    <td class="text-right">@can('manage-bank')<form method="POST" action="{{ route('bank.rules.toggle', $rule) }}">@csrf<button class="text-brand-600 hover:underline">{{ $rule->active ? 'Switch off' : 'Switch on' }}</button></form>@endcan</td>
                </tr>
            @empty
                <tr><td colspan="8" class="text-slate-500">No rule yet. Tick "Remember" when you explain a bank line, or add one below.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>

    @can('manage-bank')
        <form method="POST" action="{{ route('bank.rules.store') }}" class="card space-y-4 p-5">@csrf
            <h2 class="card-title">Add a rule</h2>
            <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-5">
                <x-field name="pattern" label="Narrative contains" help="Capitals, spaces and punctuation are ignored." required />
                <x-select name="direction" label="Direction" :options="['out' => 'Money out', 'in' => 'Money in']" placeholder="Either" />
                <x-select name="category" label="Explain as" :options="$categories" />
                <x-select name="gl_account" label="Ledger account" :options="$glAccounts" placeholder="For Other" />
                <x-field name="note" label="Note" />
            </div>
            <button class="btn btn-primary">Save rule</button>
        </form>
    @endcan
</x-layouts.app>
