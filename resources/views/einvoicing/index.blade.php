<x-layouts.app title="E-invoicing">
    <x-slot:subtitle>UAE e-invoicing readiness: PINT AE documents over Peppol through an Accredited Service Provider (ASP).</x-slot:subtitle>

    @error('einvoicing')<div class="rounded-2xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800" role="alert">{{ $message }}</div>@enderror

    <div class="grid gap-4 lg:grid-cols-3">
        <div class="card p-4 lg:col-span-2">
            <div class="text-sm font-semibold text-brand-950">The mandate</div>
            <table class="table mt-2 text-sm">
                <thead><tr><th>Group</th><th>Appoint an ASP by</th><th>Go live by</th></tr></thead>
                <tbody>
                @foreach ($timeline as $t)
                    <tr @class(['font-semibold' => str_contains($t['group'], 'Gala')])><td>{{ $t['group'] }}</td>
                        <td>{{ \Carbon\CarbonImmutable::parse($t['appoint_asp_by'])->format('j M Y') }}</td><td>{{ \Carbon\CarbonImmutable::parse($t['go_live'])->format('j M Y') }}</td></tr>
                @endforeach
                </tbody>
            </table>
            <p class="mt-2 text-xs text-slate-500">B2B and B2G are in scope; B2C (guest invoices) is out of scope for now. Management fee invoices and credit notes to landlords with a TRN are Gala's B2B documents; landlords without a TRN are treated as B2C. Penalties start only from the go-live date.</p>
        </div>
        <div class="card p-4">
            <div class="text-sm font-semibold text-brand-950">Gala Guests readiness</div>
            @if ($company === [])
                <p class="mt-2 text-sm text-emerald-700">Company profile has everything PINT AE needs.</p>
            @else
                <ul class="mt-2 list-disc space-y-1 pl-4 text-sm text-amber-900">@foreach ($company as $p)<li>{{ $p }}</li>@endforeach</ul>
                @can('manage-company')<a class="mt-2 inline-block text-sm text-brand-600 hover:underline" href="{{ route('company.edit') }}">Open company profile</a>@endcan
            @endif
            <div class="mt-3 text-sm"><span class="text-slate-500">ASP connection:</span>
                <strong>{{ $connector->canSend() ? ucfirst($connector->name()) : 'None yet (XML download only)' }}</strong></div>
        </div>
    </div>

    <form method="GET" class="flex items-end gap-3">
        <div class="w-64">
            <label class="label" for="scope">Documents</label>
            <select class="input" id="scope" name="scope" onchange="this.form.submit()">
                <option value="b2b" @selected($scope === 'b2b')>Management fee</option>
                <option value="b2c" @selected($scope === 'b2c')>Guest</option>
                <option value="all" @selected($scope === 'all')>All tax documents</option>
            </select>
        </div>
    </form>

    <div class="card overflow-x-auto">
        <table class="table">
            <thead><tr><th>Document</th><th>Type</th><th>Issued</th><th>Landlord</th><th class="text-right">Gross</th><th>Scope</th><th>Checks</th><th>Exchange</th><th></th></tr></thead>
            <tbody>
            @forelse ($rows as $r)
                @php $d = $r['document']; @endphp
                <tr>
                    <td class="font-mono text-xs">{{ $d->serial }}<div class="text-[10px] text-slate-400">{{ $r['uuid'] }}</div></td>
                    <td>{{ $d->type->label() }}</td>
                    <td>{{ $d->issue_date->format('d M Y') }}</td>
                    <td>{{ $d->landlord?->code }}</td>
                    <td class="text-right tabular-nums">{{ \App\Support\Money::format($d->gross) }}</td>
                    <td>{!! $r['scope'] === 'b2b' ? '<span class="badge bg-brand-50 text-brand-700">B2B</span>' : '<span class="badge bg-slate-100 text-slate-600">B2C</span>' !!}</td>
                    <td class="text-xs">@if ($r['problems'] === [])<span class="text-emerald-700">OK</span>@else<ul class="list-disc pl-4 text-amber-900">@foreach ($r['problems'] as $p)<li>{{ $p }}</li>@endforeach</ul>@endif</td>
                    <td class="text-xs">{{ $r['submission'] ? ucfirst($r['submission']->status).' · '.$r['submission']->connector : 'Not sent' }}</td>
                    <td class="whitespace-nowrap text-right">
                        <a class="text-sm text-brand-600 hover:underline" href="{{ route('einvoicing.xml', $d) }}">XML</a>
                        @if ($connector->canSend() && $r['scope'] === 'b2b' && ! $r['submission'])
                            @can('issue-documents')
                                <form method="POST" action="{{ route('einvoicing.submit', $d) }}" class="inline">@csrf<button class="ml-2 text-sm text-brand-600 hover:underline">Send to ASP</button></form>
                            @endcan
                        @endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="9" class="text-slate-500">No tax documents yet.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    {{ $documents->links() }}
    <p class="text-xs text-slate-500">Each XML is a PINT AE UBL 2.1 file (specification urn:peppol:pint:billing-1@ae-1). Guest invoices carry the disclosed-agent flag. The ASP validates against the official schematron, signs nothing extra (no QR code) and reports to the FTA.</p>
</x-layouts.app>
