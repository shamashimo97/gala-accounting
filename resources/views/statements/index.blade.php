@php
    use App\Support\Money;
    $month = \Carbon\CarbonImmutable::parse($period.'-01');
@endphp
<x-layouts.app title="Owner statements">
    <x-slot:subtitle>{{ $month->format('F Y') }}. Each statement is built from the landlord's ledger, so it always equals it. Draft, then final, then locked.</x-slot:subtitle>

    <form method="GET" class="flex flex-wrap items-end gap-3">
        <div class="w-44"><label class="label" for="period">Month</label><input class="input" type="month" id="period" name="period" value="{{ $period }}"></div>
        <button class="btn btn-secondary">Show</button>
        <a class="btn btn-secondary" href="{{ route('statements.index', ['period' => $month->subMonth()->format('Y-m')]) }}">Previous month</a>
        <a class="btn btn-secondary" href="{{ route('statements.index', ['period' => $month->addMonth()->format('Y-m')]) }}">Next month</a>
    </form>

    @unless ($ended)
        <div class="rounded-2xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800">This month has not ended yet, so its statements are drafts and can still change.</div>
    @endunless

    <div class="card overflow-x-auto">
        <table class="table">
            <thead><tr><th>Landlord</th><th class="text-right">Opening</th><th class="text-right">Owner share</th><th class="text-right">Paid out</th><th class="text-right">Closing</th><th>Statement</th></tr></thead>
            <tbody>
            @forelse ($rows as $row)
                <tr @class(['text-slate-400' => ! $row['active']])>
                    <td><a class="font-medium text-brand-600 hover:underline" href="{{ route('statements.show', [$row['landlord'], $period]) }}">{{ $row['landlord']->code }}</a> · {{ $row['landlord']->legal_name }}</td>
                    <td class="text-right tabular-nums">{{ Money::format($row['opening']) }}</td>
                    <td class="text-right tabular-nums">{{ Money::format($row['owner_share']) }}</td>
                    <td class="text-right tabular-nums">{{ Money::format($row['paid_out']) }}</td>
                    <td class="text-right font-medium tabular-nums">{{ Money::format($row['closing']) }}</td>
                    <td><x-statement-status :status="$row['statement']?->status" :active="$row['active']" /></td>
                </tr>
            @empty
                <tr><td colspan="6" class="text-slate-500">No landlords yet.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
</x-layouts.app>
