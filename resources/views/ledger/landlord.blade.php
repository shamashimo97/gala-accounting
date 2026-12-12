@php use App\Support\Money; @endphp
<x-layouts.app :title="'Ledger · '.$landlord->code">
    <x-slot:subtitle>{{ $landlord->legal_name }}. What Gala Guests holds for this landlord, seen from each side.</x-slot:subtitle>
    <x-slot:actions>
        <a class="btn btn-secondary" href="{{ route('ledger.journals', ['landlord_id' => $landlord->id]) }}">Journals</a>
        <a class="btn btn-secondary" href="{{ route('ledger.trial-balance', ['landlord_id' => $landlord->id]) }}">Trial balance</a>
    </x-slot:actions>

    <div class="grid gap-4 sm:grid-cols-3">
        <div class="card p-4"><div class="text-xs text-slate-500">Client money (Gala's books)</div><div class="mt-1 text-2xl font-semibold tabular-nums">{{ Money::format($mirror['client_money']) }}</div></div>
        <div class="card p-4"><div class="text-xs text-slate-500">Due from Gala Guests (landlord's books)</div><div class="mt-1 text-2xl font-semibold tabular-nums">{{ Money::format($mirror['due_from_gala']) }}</div></div>
        <div class="card p-4"><div class="text-xs text-slate-500">Mirror check</div><div class="mt-2"><x-mirror-badge :mirror="$mirror" /></div>
            @unless ($mirror['ok'])<p class="mt-2 text-xs text-red-700">Conversions for this landlord are on hold until the difference is explained.</p>@endunless
        </div>
    </div>

    <div class="flex flex-wrap gap-2" role="tablist" aria-label="Which side to show">
        @foreach (['landlord' => 'Landlord view: Due from Gala Guests', 'gala' => 'Gala\'s view: Client Money – '.$landlord->code] as $key => $label)
            <a href="{{ route('ledger.landlord', [$landlord, 'view' => $key]) }}" role="tab" aria-selected="{{ $view === $key ? 'true' : 'false' }}"
               @class(['btn', 'btn-secondary' => $view !== $key, 'bg-slate-900 text-white' => $view === $key])>{{ $label }}</a>
        @endforeach
    </div>

    <div class="card overflow-x-auto">
        @include('ledger._rows', ['rows' => $rows])
    </div>

    <div class="card overflow-x-auto">
        <div class="card-header"><h2 class="card-title">Landlord's accounts to date</h2></div>
        <table class="table">
            <thead><tr><th>Code</th><th>Account</th><th class="text-right">Debit</th><th class="text-right">Credit</th></tr></thead>
            <tbody>
            @forelse ($tb['rows']->where('active', true) as $row)
                <tr>
                    <td>{{ $row['account']->code }}</td>
                    <td><a class="text-brand-600 hover:underline" href="{{ route('ledger.account', [$row['account'], 'landlord_id' => $landlord->id]) }}">{{ $row['account']->name }}</a></td>
                    <td class="text-right tabular-nums">{{ $row['debit'] ? Money::format(Money::decimal($row['debit'])) : '' }}</td>
                    <td class="text-right tabular-nums">{{ $row['credit'] ? Money::format(Money::decimal($row['credit'])) : '' }}</td>
                </tr>
            @empty
                <tr><td colspan="4" class="text-slate-500">Nothing posted yet. Entries start on a booking's date of supply.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
</x-layouts.app>
