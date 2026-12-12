@props(['mirror'])
@if ($mirror['ok'])
    <span class="badge bg-emerald-100 text-emerald-800">Matches</span>
@else
    <span class="badge bg-red-100 text-red-800">Out by {{ \App\Support\Money::format($mirror['difference']) }}</span>
@endif
