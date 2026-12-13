<x-layouts.app title="Bank reports">
    <x-slot:subtitle>All of these are also included in the audit pack for the range you export.</x-slot:subtitle>
    <x-slot:actions>
        <a class="btn btn-secondary" href="{{ route('bank.reports.export', ['report' => $report, 'from' => $from, 'to' => $to, 'format' => 'csv']) }}">CSV</a>
        <a class="btn btn-primary" href="{{ route('bank.reports.export', ['report' => $report, 'from' => $from, 'to' => $to]) }}">Export XLSX</a>
    </x-slot:actions>

    <form method="GET" class="flex flex-wrap items-end gap-3">
        <x-select name="report" label="Report" :options="$reports" :value="$report" />
        <x-field name="from" label="From" type="date" :value="$from" />
        <x-field name="to" label="To" type="date" :value="$to" />
        <button class="btn btn-secondary">Show</button>
    </form>

    <div class="card overflow-x-auto">
        <div class="card-header"><h2 class="card-title">{{ $reports[$report] }}</h2><span class="text-xs text-slate-500">{{ count($rows) - 1 }} {{ Str::plural('row', count($rows) - 1) }}</span></div>
        <table class="table">
            <thead><tr>@foreach ($rows[0] as $heading)<th class="whitespace-nowrap">{{ $heading }}</th>@endforeach</tr></thead>
            <tbody>
            @forelse (array_slice($rows, 1) as $row)
                <tr>@foreach ($row as $cell)<td @class(['whitespace-nowrap', 'text-right tabular-nums' => is_float($cell) || is_int($cell)])>{{ is_float($cell) ? number_format($cell, 2) : $cell }}</td>@endforeach</tr>
            @empty
                <tr><td colspan="{{ count($rows[0]) }}" class="text-slate-500">Nothing in this range.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>

    <div class="card p-5">
        <h2 class="card-title">Bank reconciliation statement</h2>
        <p class="mt-1 text-sm text-slate-600">Balance per bank statement, reconciling items, balance per ledger: for a cycle, a month or a VAT quarter. Uses the range above.</p>
        <div class="mt-3 flex flex-wrap gap-2">
            @forelse ($accounts as $account)
                <a class="btn btn-secondary" href="{{ route('bank.statement', [$account, 'pdf', 'from' => $from, 'to' => $to]) }}">{{ $account->name }} · PDF</a>
                <a class="btn btn-secondary" href="{{ route('bank.statement', [$account, 'xlsx', 'from' => $from, 'to' => $to]) }}">{{ $account->name }} · XLSX</a>
            @empty
                <span class="text-sm text-slate-500">No bank account yet.</span>
            @endforelse
        </div>
    </div>
</x-layouts.app>
