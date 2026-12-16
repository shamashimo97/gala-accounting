<x-layouts.app title="Financial statements">
    <x-slot:subtitle>{{ $p['entity'] }}, {{ $p['period']['label'] }}{{ $p['period']['compare'] ? ', compared with '.$p['period']['compare']['label'] : '' }}. From the posted journals, VAT excluded.</x-slot:subtitle>
    <x-slot:actions>
        <a class="btn btn-secondary" href="{{ route('financials.index', $filters + ['format' => 'xlsx']) }}">Export Excel</a>
        <a class="btn btn-primary" href="{{ route('financials.index', $filters + ['format' => 'pdf']) }}">Download PDF</a>
    </x-slot:actions>

    <form method="GET" class="flex flex-wrap items-end gap-3">
        <div class="w-72">
            <label class="label" for="landlord_id">Books</label>
            <select class="input" id="landlord_id" name="landlord_id">
                <option value="">Gala Guests</option>
                @foreach ($landlords as $option)<option value="{{ $option->id }}" @selected(($filters['landlord_id'] ?? null) == $option->id)>{{ $option->code }} · {{ $option->legal_name }}</option>@endforeach
            </select>
        </div>
        <div class="w-44">
            <label class="label" for="preset">Period</label>
            <select class="input" id="preset" name="preset">
                @foreach (['ytd' => 'Year to date', 'this_month' => 'This month', 'last_month' => 'Last month', 'this_quarter' => 'This quarter', 'last_quarter' => 'Last quarter', 'last_year' => 'Last financial year'] as $value => $label)
                    <option value="{{ $value }}" @selected(($filters['preset'] ?? 'ytd') === $value)>{{ $label }}</option>
                @endforeach
            </select>
        </div>
        <div class="w-40"><label class="label" for="from">Or from</label><input class="input" type="date" id="from" name="from" value="{{ $filters['from'] ?? '' }}"></div>
        <div class="w-40"><label class="label" for="to">To</label><input class="input" type="date" id="to" name="to" value="{{ $filters['to'] ?? '' }}"></div>
        <div class="w-52">
            <label class="label" for="compare">Compare with</label>
            <select class="input" id="compare" name="compare">
                @foreach (\App\Services\Ledger\FinancialStatements::COMPARE as $value => $label)<option value="{{ $value }}" @selected(($filters['compare'] ?? 'previous') === $value)>{{ $label }}</option>@endforeach
            </select>
        </div>
        <button class="btn btn-secondary">Show</button>
    </form>

    <nav class="flex gap-4 text-sm">
        <a class="text-brand-600 hover:underline" href="#pl">Profit and loss</a>
        <a class="text-brand-600 hover:underline" href="#bs">Balance sheet</a>
        @if ($p['cf'])<a class="text-brand-600 hover:underline" href="#cf">Cash flow</a>@endif
        <a class="text-brand-600 hover:underline" href="#tb">Trial balance</a>
    </nav>

    @include('financials._tables', ['p' => $p, 'pdf' => false])
</x-layouts.app>
