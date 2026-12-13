@php use App\Support\Money; use Illuminate\Support\Str; @endphp
<x-layouts.app title="Variances">
    <x-slot:subtitle>Every difference between what was expected and what the bank showed, each with its category, note and its own journal entry.</x-slot:subtitle>
    <x-slot:actions><a class="btn btn-secondary" href="{{ route('bank.reports.export', ['report' => 'variances', 'from' => $from, 'to' => $to]) }}">Export XLSX</a></x-slot:actions>

    <form method="GET" class="flex flex-wrap items-end gap-3">
        <x-field name="from" label="From" type="date" :value="$from" />
        <x-field name="to" label="To" type="date" :value="$to" />
        <button class="btn btn-secondary">Show</button>
    </form>

    <div class="grid gap-4 sm:grid-cols-3 xl:grid-cols-6">
        @foreach (\App\Models\BankLineMatch::VARIANCES as $key => $label)
            <div class="card p-4"><div class="text-xs font-medium tracking-wide text-slate-500 uppercase">{{ $label }}</div>
                <div class="mt-1 text-lg font-semibold tabular-nums text-slate-900">{{ Money::format($totals[$key]['amount'] ?? '0.00') }}</div><div class="text-xs text-slate-500">{{ $totals[$key]['count'] ?? 0 }} recorded</div></div>
        @endforeach
    </div>

    <div class="card overflow-x-auto">
        <table class="table">
            <thead><tr><th>Bank date</th><th>Category</th><th class="text-right">Amount</th><th>Against</th><th>Note</th><th>Journal</th><th>Attachment</th><th>By</th><th></th></tr></thead>
            <tbody>
            @forelse ($rows as $v)
                <tr>
                    <td class="whitespace-nowrap">{{ \Carbon\CarbonImmutable::parse($v->line->bankDate())->format('d M Y') }}<div class="text-xs text-slate-500">{{ $v->line->account?->name }} · {{ $v->line->cycle?->label() }}</div></td>
                    <td><span class="badge bg-amber-100 text-amber-800">{{ $v->categoryLabel() }}</span></td>
                    <td class="text-right font-medium tabular-nums {{ $v->amount < 0 ? 'text-red-700' : 'text-emerald-700' }}">{{ Money::format($v->amount) }}</td>
                    <td>{{ $v->expected?->description }}<div class="text-xs text-slate-500">{{ $v->expected?->channel?->name }}</div></td>
                    <td>{{ $v->note }}</td>
                    <td class="whitespace-nowrap">@if ($v->journalEntry)<a class="text-brand-600 hover:underline" href="{{ route('ledger.entry', $v->journalEntry) }}">{{ $v->journalEntry->ref }}</a>@endif</td>
                    <td class="text-xs">@foreach ($v->attachments as $attachment)<a class="text-brand-600 hover:underline" href="{{ route('attachments.download', $attachment) }}">{{ $attachment->original_name }}</a><br>@endforeach</td>
                    <td>{{ $v->createdBy?->name }}</td>
                    <td class="text-right"><a class="text-brand-600 hover:underline" href="{{ route('bank.review', ['queue' => 'all', 'line' => $v->bank_line_id]) }}">Bank line</a></td>
                </tr>
            @empty
                <tr><td colspan="9" class="text-slate-500">No variance was recorded in this range.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
</x-layouts.app>
