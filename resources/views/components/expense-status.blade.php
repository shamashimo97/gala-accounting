@props(['expense'])
@if ($expense->status === 'draft')
    <span class="badge bg-slate-100 text-slate-700">Draft</span>
@elseif ($expense->status === 'reversed')
    <span class="badge bg-amber-100 text-amber-800">Reversed</span>
@elseif ($expense->isPaid())
    <span class="badge bg-emerald-100 text-emerald-800">Posted · paid</span>
@else
    <span class="badge bg-sky-100 text-sky-800">Posted · unpaid</span>
@endif
