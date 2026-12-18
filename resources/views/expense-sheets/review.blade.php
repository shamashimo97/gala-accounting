@php use App\Support\Money; @endphp
<x-layouts.app title="Review expense sheet">
    <x-slot:subtitle>{{ $sheet['file'] }} · {{ count($sheet['rows']) }} lines · header on row {{ $sheet['header_row'] }}. Green lines matched for sure and are ticked. Amber lines need you to confirm the property. Nothing is saved until you press Apply.</x-slot:subtitle>

    @php
        $exact = collect($sheet['rows'])->where('status', 'exact')->count();
        $confirm = collect($sheet['rows'])->where('status', 'confirm')->count();
        $none = collect($sheet['rows'])->where('status', 'none')->count();
    @endphp
    <div class="flex flex-wrap gap-2 text-sm">
        <span class="badge bg-emerald-100 text-emerald-800">{{ $exact }} matched</span>
        <span class="badge bg-amber-100 text-amber-800">{{ $confirm }} to confirm</span>
        <span class="badge bg-red-100 text-red-800">{{ $none }} no property found</span>
        @if ($sheet['sheet_property'])<span class="badge bg-slate-100 text-slate-700">Sheet is for {{ $properties[$sheet['sheet_property']]?->code }} · {{ $properties[$sheet['sheet_property']]?->official_name }}</span>@endif
    </div>

    <form method="POST" action="{{ route('expense-sheets.apply', $token) }}">
        @csrf
        <div class="card overflow-x-auto">
            <table class="table">
                <thead><tr><th>Apply</th><th>Line</th><th>Date</th><th>Description</th><th>In the sheet</th><th class="text-right">Amount</th><th>Property</th><th>Match</th></tr></thead>
                <tbody>
                @foreach ($sheet['rows'] as $row)
                    @php
                        $credit = $row['amount'] <= 0;
                        $candidates = collect($row['candidate_ids'])->map(fn ($id) => $properties[$id] ?? null)->filter();
                    @endphp
                    <tr @class(['bg-emerald-50' => $row['status'] === 'exact' && ! $credit, 'bg-amber-50' => $row['status'] === 'confirm', 'text-slate-400' => $credit])>
                        <td><input type="checkbox" name="apply[]" value="{{ $row['line'] }}" id="apply-{{ $row['line'] }}" @checked($row['status'] === 'exact' && ! $credit) @disabled($credit) aria-label="Apply line {{ $row['line'] }}"></td>
                        <td class="text-xs text-slate-500">{{ $row['line'] }}</td>
                        <td class="whitespace-nowrap">{{ \Carbon\CarbonImmutable::parse($row['date'])->format('d M Y') }}</td>
                        <td>{{ $row['concept'] }}@if ($row['category'])<div class="text-xs text-slate-500">{{ $row['category'] }}</div>@endif</td>
                        <td class="text-xs">{{ $row['property_text'] ?: '—' }}</td>
                        <td class="text-right whitespace-nowrap">{{ Money::format($row['amount']) }}@if ($credit)<div class="text-xs">credit / payment, not an expense</div>@endif</td>
                        <td>
                            <select class="input py-0 text-xs" name="property[{{ $row['line'] }}]" aria-label="Property for line {{ $row['line'] }}" @disabled($credit)
                                    onchange="document.getElementById('apply-{{ $row['line'] }}').checked = this.value !== ''">
                                <option value="">{{ $row['status'] === 'exact' ? 'Choose property' : 'Confirm property…' }}</option>
                                @if ($candidates->isNotEmpty() && $row['status'] !== 'exact')
                                    <optgroup label="Suggested">
                                        @foreach ($candidates as $p)<option value="{{ $p->id }}">{{ $p->code }} · {{ $p->official_name }}</option>@endforeach
                                    </optgroup>
                                @endif
                                <optgroup label="All properties">
                                    @foreach ($properties as $p)<option value="{{ $p->id }}" @selected($row['status'] === 'exact' && $row['property_id'] === $p->id)>{{ $p->code }} · {{ $p->official_name }}</option>@endforeach
                                </optgroup>
                            </select>
                        </td>
                        <td class="text-xs whitespace-nowrap">
                            @if ($row['status'] === 'exact')<span class="badge bg-emerald-100 text-emerald-800">Sure</span>
                            @elseif ($row['status'] === 'confirm')<span class="badge bg-amber-100 text-amber-800">Confirm</span>
                            @else<span class="badge bg-red-100 text-red-800">Not found</span>@endif
                            <div class="text-slate-500">{{ $row['reason'] }}</div>
                        </td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
        <div class="mt-4 flex gap-3">
            <button class="btn btn-primary">Apply ticked lines</button>
            <a class="btn btn-secondary" href="{{ route('owner-expenses.index') }}">Cancel</a>
        </div>
    </form>
</x-layouts.app>
