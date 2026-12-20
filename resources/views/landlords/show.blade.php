<x-layouts.app :title="$landlord->legal_name">
    <x-slot:subtitle>{{ $landlord->code }} · {{ $landlord->type->label() }} · {{ $landlord->status->label() }}</x-slot:subtitle>
    <x-slot:actions>
        <a class="btn btn-secondary" href="{{ route('ledger.landlord', $landlord) }}">Ledger</a>
        @can('manage-masterdata')
            <a class="btn btn-secondary" href="{{ route('properties.create', ['landlord_id' => $landlord->id]) }}">Add property</a>
            <a class="btn btn-primary" href="{{ route('landlords.edit', $landlord) }}">Edit</a>
        @endcan
    </x-slot:actions>

    <div class="grid gap-6 lg:grid-cols-3">
        <div class="card p-5">
            <h2 class="card-title mb-3">VAT</h2>
            <dl class="space-y-2 text-sm">
                <div class="flex justify-between gap-4"><dt class="text-slate-500">Registered</dt><dd>{{ $landlord->vat_registered === null ? 'Not confirmed' : ($landlord->vat_registered ? 'Yes' : 'No') }}</dd></div>
                <div class="flex justify-between gap-4"><dt class="text-slate-500">TRN</dt><dd class="font-mono">{{ $landlord->trn ?? '—' }}</dd></div>
                <div class="flex justify-between gap-4"><dt class="text-slate-500">Return period</dt><dd>{{ $landlord->vat_period_type ? ucfirst($landlord->vat_period_type) : '—' }}</dd></div>
                <div class="flex justify-between gap-4"><dt class="text-slate-500">Gala files return</dt><dd>{{ $landlord->gala_files_return ? 'Yes' : 'No' }}</dd></div>
            </dl>
        </div>
        <div class="card p-5">
            <h2 class="card-title mb-3">Contact (internal only)</h2>
            <dl class="space-y-2 text-sm">
                <div class="flex justify-between gap-4"><dt class="text-slate-500">Email</dt><dd>{{ $landlord->email ?? '—' }}</dd></div>
                <div class="flex justify-between gap-4"><dt class="text-slate-500">Phone</dt><dd>{{ $landlord->phone ?? '—' }}</dd></div>
                <div class="flex justify-between gap-4"><dt class="text-slate-500">ID document</dt><dd>{{ $landlord->id_document_type ? str_replace('_', ' ', ucfirst($landlord->id_document_type)) : '—' }}{{ filled($landlord->id_document_ref) ? ' · reference stored' : '' }}</dd></div>
            </dl>
        </div>
        <div class="card p-5">
            <h2 class="card-title mb-3">Payout bank details</h2>
            <dl class="space-y-2 text-sm">
                <div class="flex justify-between gap-4"><dt class="text-slate-500">Account name</dt><dd>{{ $landlord->bank_account_name ?? '—' }}</dd></div>
                <div class="flex justify-between gap-4"><dt class="text-slate-500">Bank</dt><dd>{{ $landlord->bank_name ?? '—' }}</dd></div>
                <div class="flex justify-between gap-4"><dt class="text-slate-500">IBAN</dt><dd class="font-mono">{{ $landlord->bank_iban ? substr($landlord->bank_iban, 0, 4).' •••• '.substr($landlord->bank_iban, -4) : '—' }}</dd></div>
                <div class="flex justify-between gap-4"><dt class="text-slate-500">Payout rule</dt><dd class="text-right">{{ \App\Models\Landlord::PAYOUT_RULES[$landlord->payout_rule ?? 'monthly'] ?? $landlord->payout_rule }}@if ($landlord->payout_note)<br><span class="text-xs text-slate-500">{{ $landlord->payout_note }}</span>@endif</dd></div>
            </dl>
        </div>
    </div>

    @if ($issues !== [])
        <div class="rounded-2xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900">
            <span class="font-semibold">Missing on this landlord (clears for all {{ $landlord->properties->count() }} {{ Str::plural('unit', $landlord->properties->count()) }}):</span>
            {{ implode(' · ', array_column($issues, 'label')) }}
        </div>
    @endif

    @if ($bankChange)
        <div class="rounded-2xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900" role="alert">
            <p class="font-semibold">New payout bank details are waiting for approval. Payouts to this landlord are on hold until then.</p>
            <p class="mt-1">Requested by {{ $bankChange->requestedBy?->name ?? $bankChange->requested_source }} on {{ \App\Support\Dubai::format($bankChange->created_at, 'd M Y H:i') }}:
                {{ $bankChange->bank_account_name ?? '—' }} · {{ $bankChange->bank_name ?? '—' }} · <span class="font-mono">{{ $bankChange->bank_iban ?? '—' }}</span></p>
            @can('approve-bank-changes')
                <form method="POST" action="{{ route('landlords.bank-change', $bankChange) }}" class="mt-3 flex flex-wrap gap-2">@csrf
                    @if ($bankChange->requested_by !== auth()->id())
                        <button class="btn btn-primary" name="decision" value="approve">Approve new bank details</button>
                    @else
                        <span class="self-center">A second person has to approve what you entered.</span>
                    @endif
                    <button class="btn btn-secondary" name="decision" value="reject">Reject</button>
                </form>
            @endcan
        </div>
    @endif

    @if ($bank['months'] !== [])
        <div class="card overflow-x-auto">
            <div class="card-header"><h2 class="card-title">Bank: received against expected</h2>
                <span class="text-xs text-slate-500">Channel payouts for this landlord's reservations · outstanding {{ \App\Support\Money::format($bank['outstanding']) }}@if (\App\Support\Money::fils($bank['overdue'])) · <span class="text-red-700">{{ \App\Support\Money::format($bank['overdue']) }} overdue</span>@endif</span></div>
            <table class="table">
                <thead><tr><th>Month expected</th><th class="text-right">Reservations</th><th class="text-right">Expected</th><th class="text-right">Received</th><th class="text-right">Variances</th><th class="text-right">Outstanding</th></tr></thead>
                <tbody>
                @foreach ($bank['months'] as $month => $row)
                    <tr><td>{{ \Carbon\CarbonImmutable::parse($month.'-01')->format('F Y') }}</td><td class="text-right tabular-nums">{{ $row['count'] }}</td><td class="text-right tabular-nums">{{ \App\Support\Money::format($row['expected']) }}</td>
                        <td class="text-right tabular-nums">{{ \App\Support\Money::format($row['received']) }}</td><td class="text-right tabular-nums">{{ \App\Support\Money::fils($row['variance']) ? \App\Support\Money::format($row['variance']) : '' }}</td>
                        <td class="text-right font-medium tabular-nums">{{ \App\Support\Money::format($row['outstanding']) }}</td></tr>
                @endforeach
                </tbody>
            </table>
        </div>
    @endif

    <div class="card overflow-hidden">
        <div class="card-header"><h2 class="card-title">Properties</h2></div>
        <table class="table">
            <thead><tr><th>Official name</th><th>Invoice address</th><th>Listings</th><th>Status</th></tr></thead>
            <tbody>
            @forelse ($landlord->properties as $property)
                <tr>
                    <td><a class="font-medium text-brand-600 hover:underline" href="{{ route('properties.show', $property) }}">{{ $property->official_name }}</a></td>
                    <td>{{ $property->invoiceAddress() ?? '—' }}</td>
                    <td>{{ $property->listings->pluck('hostaway_listing_id')->implode(', ') ?: '—' }}</td>
                    <td><span class="badge bg-slate-100 text-slate-600">{{ $property->status->label() }}</span></td>
                </tr>
            @empty
                <tr><td colspan="4" class="text-slate-500">No properties yet.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>

    @php $propertyStatements = \App\Models\PropertyStatement::where('landlord_id', $landlord->id)->with('property')->orderByDesc('period')->orderBy('property_id')->limit(24)->get(); @endphp
    <div class="card overflow-hidden">
        <div class="card-header"><h2 class="card-title">Monthly property statements</h2></div>
        <table class="table">
            <thead><tr><th>Month</th><th>Property</th><th class="text-right">Owner share</th><th class="text-right">Still to come</th><th>Hostaway check</th><th>Status</th></tr></thead>
            <tbody>
            @forelse ($propertyStatements as $ps)
                <tr>
                    <td><a class="font-medium text-brand-600 hover:underline" href="{{ route('property-statements.show', [$ps->property, $ps->period]) }}">{{ \Carbon\CarbonImmutable::parse($ps->period.'-01')->format('M Y') }}</a></td>
                    <td>{{ $ps->property->official_name }}</td>
                    <td class="text-right tabular-nums">{{ \App\Support\Money::format($ps->owner_share) }}</td>
                    <td class="text-right tabular-nums">{{ \App\Support\Money::format($ps->future_owner_share) }}</td>
                    <td class="text-sm">{{ $ps->reconciled_at ? ($ps->differences ? $ps->differences.' differences' : 'Matches') : 'Not run' }}</td>
                    <td><x-statement-status :status="$ps->status" /></td>
                </tr>
            @empty
                <tr><td colspan="6" class="text-slate-500">No property statements yet. They are generated on the 1st of each month.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>

    <x-attachments :attachments="$landlord->attachments" target-type="landlord" :target-id="$landlord->id" :types="$attachmentTypes" />

    @if ($landlord->notes)
        <div class="card p-5 text-sm whitespace-pre-line text-slate-700">{{ $landlord->notes }}</div>
    @endif
</x-layouts.app>
