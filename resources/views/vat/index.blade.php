@php use App\Support\Money; use App\Models\VatReturn; @endphp
<x-layouts.app title="VAT">
    <x-slot:subtitle>Gala Guests' own return, the returns of VAT-registered landlords, the FTA audit file and the registration watch. Nothing is sent to the FTA from here.</x-slot:subtitle>
    <x-slot:actions>
        <a class="btn btn-secondary" href="{{ route('vat.gala', $previous) }}">{{ $previous }}</a>
        <a class="btn btn-primary" href="{{ route('vat.gala', $current) }}">Current quarter {{ $current }}</a>
    </x-slot:actions>

    @if ($errors->any())
        <div class="rounded-2xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800" role="alert">
            <ul class="list-disc space-y-1 pl-5">@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
        </div>
    @endif

    <div class="card overflow-x-auto">
        <div class="card-header"><h2 class="card-title">Returns to file</h2><span class="text-xs text-slate-500">The return and the payment are due by the 28th day after the period ends.</span></div>
        <table class="table">
            <thead><tr><th>Taxable person</th><th>Period</th><th>Status</th><th>Due</th><th></th></tr></thead>
            <tbody>
            @forelse ($deadlines as $d)
                <tr>
                    <td class="font-medium text-slate-900">{{ $d['entity_name'] }}</td>
                    <td><a class="text-brand-600 hover:underline" href="{{ $d['landlord_id'] ? route('vat.landlord', [$d['landlord_id'], $d['period']]) : route('vat.gala', $d['period']) }}">{{ $d['period'] }}</a> <span class="text-xs text-slate-500">{{ $d['label'] }}</span></td>
                    <td>{{ VatReturn::STATUSES[$d['status']] }}@if ($d['unpaid']) · not paid @endif</td>
                    <td class="whitespace-nowrap">{{ \Carbon\CarbonImmutable::parse($d['due'])->format('d M Y') }}</td>
                    <td>
                        @if ($d['overdue'])<span class="badge bg-red-100 text-red-800">Overdue by {{ abs($d['days_left']) }} {{ abs($d['days_left']) === 1 ? 'day' : 'days' }}</span>
                        @elseif ($d['days_left'] <= 30)<span class="badge bg-amber-100 text-amber-800">{{ $d['days_left'] }} {{ $d['days_left'] === 1 ? 'day' : 'days' }} left</span>
                        @else<span class="text-xs text-slate-500">{{ $d['days_left'] }} days left</span>@endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="5" class="text-slate-500">Nothing to file yet.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>

    @if ($returns->isNotEmpty())
        <div class="card overflow-x-auto">
            <div class="card-header"><h2 class="card-title">Filed returns</h2></div>
            <table class="table">
                <thead><tr><th>Taxable person</th><th>Period</th><th>Filed</th><th>FTA reference</th><th class="text-right">Box 14</th><th>Paid</th><th></th></tr></thead>
                <tbody>
                @foreach ($returns as $return)
                    <tr>
                        <td class="font-medium text-slate-900">{{ $return->landlord?->legal_name ?? 'Gala Guests' }}</td>
                        <td><a class="text-brand-600 hover:underline" href="{{ $return->landlord_id ? route('vat.landlord', [$return->landlord_id, $return->period]) : route('vat.gala', $return->period) }}">{{ $return->period }}</a></td>
                        <td class="whitespace-nowrap">{{ $return->filed_on->format('d M Y') }}</td>
                        <td class="font-mono text-xs">{{ $return->fta_reference }}</td>
                        <td class="text-right tabular-nums">{{ Money::format($return->payable) }}</td>
                        <td>@if ($return->paid_on){{ $return->paid_on->format('d M Y') }}@elseif (Money::fils($return->payable) <= 0) Nothing to pay @else <span class="badge bg-amber-100 text-amber-800">Not yet</span>@endif</td>
                        <td class="text-right"><a class="text-brand-600 hover:underline" href="{{ route('vat.returns.download', [$return, 'pdf']) }}">PDF</a></td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
    @endif

    <div class="grid gap-4 lg:grid-cols-2">
        <div class="card overflow-x-auto">
            <div class="card-header"><h2 class="card-title">VAT-registered landlords</h2></div>
            <table class="table">
                <thead><tr><th>Landlord</th><th>TRN</th><th>Returns</th><th>Filed by</th><th></th></tr></thead>
                <tbody>
                @forelse ($landlords as $row)
                    <tr>
                        <td class="font-medium text-slate-900">{{ $row['landlord']->code }} · {{ $row['landlord']->legal_name }}</td>
                        <td class="font-mono text-xs">{{ $row['landlord']->trn ?: '—' }}</td>
                        <td>{{ ucfirst($row['landlord']->vat_period_type ?: 'quarterly') }}</td>
                        <td>{{ $row['landlord']->gala_files_return ? 'Gala Guests' : 'The landlord' }}</td>
                        <td class="text-right"><a class="text-brand-600 hover:underline" href="{{ route('vat.landlord', [$row['landlord'], $row['period']]) }}">{{ $row['period'] }}</a></td>
                    </tr>
                @empty
                    <tr><td colspan="5" class="text-slate-500">No landlord is recorded as VAT-registered.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>

        @can('manage-vat')
            <form method="POST" action="{{ route('vat.faf') }}" class="card space-y-4 p-5">@csrf
                <h2 class="card-title">FTA audit file (FAF)</h2>
                <p class="text-sm text-slate-600">One CSV with the seven tables the FTA asks for, for any dates. It is checked before it is handed to you; a file with a problem is not produced.</p>
                <div class="grid gap-4 sm:grid-cols-2">
                    <x-field name="from" label="From" type="date" :value="$quarter['from']->toDateString()" required />
                    <x-field name="to" label="To" type="date" :value="$quarter['to']->toDateString()" required />
                </div>
                <x-select name="landlord_id" label="Taxable person" :options="$allLandlords->mapWithKeys(fn ($l) => [$l->id => $l->code.' · '.$l->legal_name])->all()" placeholder="Gala Guests Vacation Homes" />
                <button class="btn btn-primary">Generate audit file</button>
            </form>
        @endcan
    </div>

    <div class="card overflow-x-auto">
        <div class="card-header"><h2 class="card-title">Registration watch</h2><span class="text-xs text-slate-500">Landlords who are not VAT-registered, against the registration thresholds. Registering is the landlord's decision.</span></div>
        <table class="table">
            <thead><tr><th>Landlord</th><th class="text-right">Last 12 months</th><th class="text-right">Next 30 days</th><th class="text-right">Of mandatory</th><th class="text-right">Of voluntary</th><th></th></tr></thead>
            <tbody>
            @forelse ($thresholds as $t)
                <tr>
                    <td class="font-medium text-slate-900"><a class="hover:underline" href="{{ route('landlords.show', $t['landlord_id']) }}">{{ $t['code'] }} · {{ $t['name'] }}</a>@unless ($t['confirmed'])<div class="text-xs font-normal text-slate-500">VAT status not confirmed</div>@endunless</td>
                    <td class="text-right tabular-nums">{{ Money::format($t['rolling_12_months']) }}</td>
                    <td class="text-right tabular-nums">{{ Money::format($t['next_30_days']) }}</td>
                    <td class="text-right tabular-nums">{{ $t['percent_of_mandatory'] }}%</td>
                    <td class="text-right tabular-nums">{{ $t['percent_of_voluntary'] }}%</td>
                    <td>@if ($t['alert'])<span class="badge {{ str_starts_with($t['level'], 'mandatory') ? 'bg-red-100 text-red-800' : 'bg-amber-100 text-amber-800' }}">{{ $t['message'] }}</span>@endif</td>
                </tr>
            @empty
                <tr><td colspan="6" class="text-slate-500">Every landlord is VAT-registered.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
</x-layouts.app>
