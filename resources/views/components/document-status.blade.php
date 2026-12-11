@props(['document'])
@php
    $credited = $document->isTaxDocument() && ! $document->type->isCreditNote() && $document->creditNotes()->exists();
    [$label, $class] = match (true) {
        $credited => ['Credited', 'bg-amber-100 text-amber-800'],
        $document->status === 'issued' => ['Issued', 'bg-emerald-100 text-emerald-800'],
        $document->status === 'current' => ['Awaiting conversion', 'bg-sky-100 text-sky-800'],
        $document->status === 'converted' => ['Converted', 'bg-emerald-100 text-emerald-800'],
        $document->status === 'voided' => ['Voided', 'bg-slate-100 text-slate-600'],
        default => ['Superseded', 'bg-slate-100 text-slate-600'],
    };
@endphp
<span class="badge {{ $class }}">{{ $label }}</span>
