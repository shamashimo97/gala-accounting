@php use App\Support\Money; @endphp
<x-layouts.app title="Ledgers">
    <x-slot:subtitle>Two sets of books: Gala Guests' own, and one for each landlord. Money Gala holds for a landlord always appears in both, for the same amount.</x-slot:subtitle>
    <x-slot:actions>
        <a class="btn btn-secondary" href="{{ route('ledger.trial-balance') }}">Trial balance</a>
        @can('post-journals')<a class="btn btn-primary" href="{{ route('ledger.create') }}">Manual journal</a>@endcan
    </x-slot:actions>

    @if ($problems)
        <div class="rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800" role="alert">
            <p class="font-semibold">The ledger checks found {{ count($problems) }} problem(s). Conversions for an affected landlord are on hold.</p>
            <ul class="mt-1 list-disc pl-5">@foreach ($problems as $problem)<li>{{ $problem }}</li>@endforeach</ul>
        </div>
    @else
        <div class="rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800">Every journal balances, both sets of books balance, and every landlord's mirror check holds.</div>
    @endif

    <div class="grid gap-4 sm:grid-cols-3">
        <div class="card p-4"><div class="text-xs text-slate-500">Client money held for landlords</div><div class="mt-1 text-2xl font-semibold tabular-nums">{{ Money::format($held) }}</div></div>
        <div class="card p-4"><div class="text-xs text-slate-500">Gala Guests trial balance, debits</div><div class="mt-1 text-2xl font-semibold tabular-nums">{{ Money::format($gala['debit']) }}</div></div>
        <div class="card p-4"><div class="text-xs text-slate-500">Gala Guests trial balance, credits</div><div class="mt-1 text-2xl font-semibold tabular-nums">{{ Money::format($gala['credit']) }}</div></div>
    </div>

    <div class="card overflow-x-auto">
        <div class="card-header"><h2 class="card-title">Landlord ledgers</h2></div>
        <table class="table">
            <thead><tr><th>Landlord</th><th class="text-right">Client money (Gala's books)</th><th class="text-right">Due from Gala (landlord's books)</th><th>Mirror check</th></tr></thead>
            <tbody>
            @forelse ($landlords as $row)
                <tr>
                    <td><a class="font-medium text-brand-600 hover:underline" href="{{ route('ledger.landlord', $row['landlord']) }}">{{ $row['landlord']->code }}</a> · {{ $row['landlord']->legal_name }}</td>
                    <td class="text-right tabular-nums">{{ Money::format($row['client_money']) }}</td>
                    <td class="text-right tabular-nums">{{ Money::format($row['due_from_gala']) }}</td>
                    <td><x-mirror-badge :mirror="$row" /></td>
                </tr>
            @empty
                <tr><td colspan="4" class="text-slate-500">No landlords yet.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
</x-layouts.app>
