@props(['status', 'active' => true])
@if ($status === 'locked')
    <span class="badge bg-slate-800 text-white">Locked</span>
@elseif ($status === 'final')
    <span class="badge bg-emerald-100 text-emerald-800">Final</span>
@elseif ($active)
    <span class="badge bg-slate-100 text-slate-700">Draft</span>
@else
    <span class="text-xs text-slate-400">No activity</span>
@endif
