<x-layouts.app title="What to do now">
    <x-slot:subtitle>Everything waiting for you, in the order it is best done. A number means there is work in that step; a green tick means it is clear. This page only counts and links: nothing is posted from here.</x-slot:subtitle>
    <x-slot:actions><a class="btn btn-secondary" href="{{ route('guide') }}">Guide</a></x-slot:actions>

    @php
        $all = collect($sections)->flatten(1);
        $waiting = $all->filter(fn ($s) => $s[1] > 0)->count();
    @endphp
    <div @class(['rounded-2xl border px-4 py-3 text-sm font-medium', 'border-emerald-200 bg-emerald-50 text-emerald-800' => $waiting === 0, 'border-amber-200 bg-amber-50 text-amber-900' => $waiting > 0])>
        @if ($waiting === 0) All clear. Nothing is waiting for you. @else {{ $waiting }} of {{ $all->count() }} steps have work waiting. Start from the top. @endif
    </div>

    @foreach ($sections as $heading => $steps)
        <div class="card overflow-hidden">
            <div class="card-header"><h2 class="card-title">{{ $heading }}</h2></div>
            <ul class="divide-y divide-slate-100">
                @foreach ($steps as [$label, $count, $detail, $why, $url, $topic])
                    <li class="flex flex-wrap items-center gap-4 px-5 py-3 text-sm">
                        @if ($count > 0)
                            <span class="inline-flex h-8 min-w-8 shrink-0 items-center justify-center rounded-full bg-amber-100 px-2 text-sm font-bold text-amber-800 tabular-nums">{{ $count }}</span>
                        @else
                            <span class="inline-flex h-8 w-8 shrink-0 items-center justify-center rounded-full bg-emerald-100 text-emerald-700" aria-label="Clear"><svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="m5 12 5 5 9-10"/></svg></span>
                        @endif
                        <div class="min-w-0 flex-1">
                            <div class="font-semibold text-slate-900">{{ $label }} <span class="font-normal text-slate-500">· {{ $count > 0 ? $detail : 'clear' }}</span></div>
                            <div class="text-slate-500">{{ $why }}</div>
                        </div>
                        <span class="flex shrink-0 items-center gap-3">
                            @if ($topic)<a class="text-brand-600 hover:underline" href="{{ route('guide') }}#{{ $topic }}">How</a>@endif
                            <a @class(['btn px-3 py-1.5 text-xs', 'btn-primary' => $count > 0, 'btn-secondary' => $count === 0]) href="{{ $url }}">Open</a>
                        </span>
                    </li>
                @endforeach
            </ul>
        </div>
    @endforeach
</x-layouts.app>
