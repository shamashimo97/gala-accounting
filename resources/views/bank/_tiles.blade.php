@php use App\Support\Money; use Illuminate\Support\Str; @endphp
<div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
    @foreach ([
        ['Bank cycles due', $kpis['cycles_due'], $kpis['cycles_overdue'] ? $kpis['cycles_overdue'].' overdue: upload the statement' : 'Statements still to upload', 'bank.upload', $kpis['cycles_overdue'] > 0],
        ['To confirm', $kpis['to_review'], 'Matched automatically, waiting for you', 'bank.review', false],
        ['Unmatched lines', $kpis['unmatched'], $kpis['unexpected'].' with nothing expected', 'bank.review', $kpis['unmatched'] > 0],
        ['Missing money', Money::format($kpis['missing_amount']), $kpis['missing_count'].' overdue '.Str::plural('receipt', $kpis['missing_count']), 'bank.missing', $kpis['missing_count'] > 0],
        ['Expected in, 7 days', Money::format($kpis['in_7']), 'Out: '.Money::format($kpis['out_7']), 'bank.expected', false],
        ['Expected in, 30 days', Money::format($kpis['in_30']), 'Out: '.Money::format($kpis['out_30']), 'bank.expected', false],
        ['Variances this month', Money::format($kpis['variances_month']), $kpis['variances_count'].' recorded', 'bank.variances', false],
        ['In suspense', Money::format($kpis['suspense']), 'Has to be zero before a cycle locks', 'bank.review', Money::fils($kpis['suspense']) !== 0],
    ] as [$label, $value, $hint, $route, $alert])
        <a href="{{ route($route) }}" @class(['card block p-5 transition hover:border-slate-300', 'border-red-200' => $alert])>
            <div class="text-xs font-medium tracking-wide text-slate-500 uppercase">{{ $label }}</div>
            <div @class(['mt-2 text-2xl font-semibold tabular-nums', 'text-red-700' => $alert, 'text-slate-900' => ! $alert])>{{ $value }}</div>
            <div class="mt-1 text-xs text-slate-500">{{ $hint }}</div>
        </a>
    @endforeach
</div>
