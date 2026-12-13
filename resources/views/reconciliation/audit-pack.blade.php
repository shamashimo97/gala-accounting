<x-layouts.app title="Audit pack">
    <x-slot:subtitle>One ZIP with everything an auditor or the FTA asks for, for the dates and landlord you choose.</x-slot:subtitle>

    <div class="grid gap-4 lg:grid-cols-2">
        <form method="POST" action="{{ route('audit-pack.export') }}" class="card space-y-4 p-5">@csrf
            <div class="grid gap-4 sm:grid-cols-2">
                <x-field name="from" label="From" type="date" :value="$from" required />
                <x-field name="to" label="To" type="date" :value="$to" required />
            </div>
            <x-select name="landlord_id" label="Landlord" :options="$landlords->mapWithKeys(fn ($l) => [$l->id => $l->code.' · '.$l->legal_name])->all()" placeholder="All landlords, with Gala Guests' own books" />
            <button class="btn btn-primary">Download audit pack</button>
            <p class="help">The download is recorded in the audit log. A large range can take a minute.</p>
        </form>

        <div class="card p-5 text-sm text-slate-700">
            <h2 class="card-title">What is in it</h2>
            <ul class="mt-3 list-disc space-y-1 pl-5">
                <li>Every tax invoice and credit note PDF, exactly as issued</li>
                <li>The serial register of each series, with document and PDF hashes</li>
                <li>All journals, line by line, for each set of books</li>
                <li>Trial balances as of the end date</li>
                <li>Owner statements, with the PDF of each finalised one</li>
                <li>Payouts with their proof of transfer</li>
                <li>Gala Guests' VAT return figures, the lines behind each box and the tie-out (all-landlords pack only)</li>
                <li>Company expenses with the supplier invoices (all-landlords pack only)</li>
                <li>The reconciliation report: discrepancies and the latest run of the checks</li>
                <li>A manifest listing every file with its SHA-256</li>
            </ul>
        </div>
    </div>
</x-layouts.app>
