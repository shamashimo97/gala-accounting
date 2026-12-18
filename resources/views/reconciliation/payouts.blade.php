@php use App\Services\Reconciliation\PayoutComparison as P; use App\Support\Money; $fmt = fn ($f) => $f === null ? '—' : number_format($f / 100, 2); @endphp
<x-layouts.app title="Payouts side by side">
    <x-slot:subtitle>Each reservation from 1 Oct 2026: what Hostaway says the channel owes, what the channel's own statement paid, and why they differ.</x-slot:subtitle>
    <x-slot:actions>
        <a class="btn btn-secondary" href="{{ route('reconciliation.index') }}">Reconciliation</a>
    </x-slot:actions>

    <div class="rounded-2xl border border-slate-200 bg-white px-4 py-3 text-sm text-slate-700">
        <strong>Why Booking.com pays a little less than Hostaway shows:</strong> Booking.com charges 5% VAT on its commission and payment fee and takes it out of the payout.
        Hostaway's breakdown has no line for that VAT, so those payouts are shown as <em>{{ P::LABELS[P::CHANNEL_VAT] }}</em>: the gap is explained, nothing is missing.
        @if ($totals['channel_vat']) So far {{ $fmt($totals['channel_vat']) }} AED of channel VAT on {{ $counts[P::CHANNEL_VAT] ?? 0 }} reservations. @endif
    </div>

    <form method="GET" class="flex flex-wrap items-end gap-3">
        <label class="text-sm">Channel
            <select name="channel_id" class="input mt-1 w-48" onchange="this.form.submit()">
                <option value="">All channels</option>
                @foreach ($channels as $c)<option value="{{ $c->id }}" @selected(($filters['channel_id'] ?? null) == $c->id)>{{ $c->name }}</option>@endforeach
            </select>
        </label>
        <div class="flex flex-wrap gap-2">
            <a class="badge {{ empty($filters['status']) ? 'bg-slate-800 text-white' : 'bg-slate-100 text-slate-700' }}" href="{{ route('reconciliation.payouts', array_filter(['channel_id' => $filters['channel_id'] ?? null])) }}">All {{ $counts->sum() }}</a>
            @foreach (P::LABELS as $key => $label)
                <a class="badge {{ ($filters['status'] ?? null) === $key ? 'bg-slate-800 text-white' : 'bg-slate-100 text-slate-700' }}" href="{{ route('reconciliation.payouts', array_filter(['channel_id' => $filters['channel_id'] ?? null, 'status' => $key])) }}">{{ $label }} {{ $counts[$key] ?? 0 }}</a>
            @endforeach
        </div>
    </form>

    <div class="card overflow-x-auto">
        <table class="table">
            <thead><tr>
                <th>Reservation</th><th>Channel</th><th>Stay</th>
                <th class="text-right">Hostaway expects</th><th class="text-right">Channel VAT on fees</th><th class="text-right">Channel paid</th><th class="text-right">Difference</th>
                <th>Paid on</th><th>Result</th>
            </tr></thead>
            <tbody>
            @forelse ($rows as $row)
                @php $r = $row['reservation']; @endphp
                <tr>
                    <td><a class="text-brand-600 hover:underline" href="{{ route('reservations.show', $r) }}">{{ $r->hostaway_reservation_id }}</a>
                        <div class="text-xs text-slate-500">{{ $row['code'] }} · {{ $r->guest_name }}</div></td>
                    <td>{{ $row['channel'] }}<div class="text-xs text-slate-500">{{ $r->listing?->name }}</div></td>
                    <td class="whitespace-nowrap text-xs">{{ $r->check_in->format('d M') }} – {{ $r->check_out->format('d M Y') }}<div class="text-slate-500">due {{ \Carbon\Carbon::parse($row['due'])->format('d M') }}</div></td>
                    <td class="text-right tabular-nums">{{ $fmt($row['expected']) }}</td>
                    <td class="text-right tabular-nums text-slate-500">{{ $row['channel_vat'] ? $fmt($row['channel_vat']) : '—' }}</td>
                    <td class="text-right tabular-nums">{{ $fmt($row['received']) }}</td>
                    <td class="text-right tabular-nums {{ ($row['unexplained'] ?? 0) < 0 ? 'text-red-700' : (($row['unexplained'] ?? 0) > 0 ? 'text-amber-700' : '') }}">{{ $fmt($row['difference']) }}</td>
                    <td class="whitespace-nowrap text-xs">{{ $row['paid_on'] ? \Carbon\Carbon::parse($row['paid_on'])->format('d M Y') : '—' }}@if ($row['payouts'])<div class="max-w-[10rem] truncate text-slate-500" title="{{ implode(', ', $row['payouts']) }}">{{ implode(', ', $row['payouts']) }}</div>@endif</td>
                    <td>
                        @php $tone = match ($row['status']) { P::TIES, P::CHANNEL_VAT => 'bg-emerald-100 text-emerald-800', P::SHORT => 'bg-red-100 text-red-800', P::OVER, P::NOT_PAID => 'bg-amber-100 text-amber-800', default => 'bg-slate-100 text-slate-600' }; @endphp
                        <span class="badge {{ $tone }}">{{ P::LABELS[$row['status']] }}</span>
                    </td>
                </tr>
            @empty
                <tr><td colspan="9" class="py-6 text-center text-slate-500">Nothing to show.</td></tr>
            @endforelse
            </tbody>
            <tfoot><tr class="font-semibold">
                <td colspan="3">Total ({{ $counts->sum() }} reservations)</td>
                <td class="text-right tabular-nums">{{ $fmt($totals['expected']) }}</td><td></td>
                <td class="text-right tabular-nums">{{ $fmt($totals['received']) }}</td><td colspan="3"></td>
            </tr></tfoot>
        </table>
    </div>
</x-layouts.app>
