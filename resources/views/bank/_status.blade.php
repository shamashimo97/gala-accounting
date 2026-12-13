@props(['status', 'label' => null])
@php
    $colours = [
        'awaiting_upload' => 'bg-slate-100 text-slate-600', 'uploaded' => 'bg-sky-100 text-sky-800', 'parsed' => 'bg-sky-100 text-sky-800',
        'matching' => 'bg-amber-100 text-amber-800', 'review' => 'bg-amber-100 text-amber-800', 'reconciled' => 'bg-emerald-100 text-emerald-800', 'locked' => 'bg-brand-950 text-white',
        'expected' => 'bg-slate-100 text-slate-600', 'due' => 'bg-amber-100 text-amber-800', 'overdue' => 'bg-red-100 text-red-800', 'matched' => 'bg-emerald-100 text-emerald-800',
        'partially_matched' => 'bg-sky-100 text-sky-800', 'written_off' => 'bg-slate-200 text-slate-700',
        'unmatched' => 'bg-red-100 text-red-800', 'suggested' => 'bg-amber-100 text-amber-800',
    ];
@endphp
<span class="badge {{ $colours[$status] ?? 'bg-slate-100 text-slate-600' }}">{{ $label ?? ucfirst(str_replace('_', ' ', $status)) }}</span>
