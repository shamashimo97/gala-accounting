<x-layouts.app title="What to do now">
    <x-slot:subtitle>Only what is due today, in the order it is best done. Anything not due yet is under "Coming up" with its date, and clear steps fold away. This page only counts and links: nothing is posted from here.</x-slot:subtitle>
    <x-slot:actions><a class="btn btn-secondary" href="{{ route('guide') }}">Guide</a></x-slot:actions>

    @php
        $rows = collect($sections)->flatMap(fn ($steps, $cadence) => collect($steps)->map(fn ($s) => [...$s, $cadence]));
        $due = $rows->filter(fn ($s) => $s[1] > 0)->values();
        $clear = $rows->filter(fn ($s) => $s[1] <= 0)->values();
        $chip = ['Bank cycle' => 'Every ~10 days', 'Every day' => 'Daily', 'Every week' => 'Weekly', 'Month end' => 'Month end', 'Payout day' => '15th monthly', 'Quarter end' => 'Quarter end'];
    @endphp

    <div @class(['flex flex-wrap items-center justify-between gap-3 rounded-2xl border px-4 py-3 text-sm font-medium', 'border-emerald-200 bg-emerald-50 text-emerald-800' => $due->isEmpty(), 'border-amber-200 bg-amber-50 text-amber-900' => $due->isNotEmpty()])>
        <span>@if ($due->isEmpty()) All clear. Nothing is due today. @else {{ $due->count() }} {{ Str::plural('thing', $due->count()) }} to do today. Start from the top. @endif</span>
        @if ($coverage)
            <span class="text-xs font-semibold opacity-80">
                @foreach ($coverage as $c){{ $c['account'] }}: {{ $c['through'] ? 'bank lines in up to '.$c['through'] : 'no statement yet' }}@if (! $loop->last) · @endif @endforeach
            </span>
        @endif
    </div>

    <div class="grid gap-6 xl:grid-cols-[minmax(0,1fr)_360px]">
        <div class="space-y-6">
            <div class="card overflow-hidden">
                <div class="card-header"><h2 class="card-title">To do today</h2><span class="text-xs text-slate-500">{{ $due->count() }} open</span></div>
                @if ($due->isEmpty())
                    <div class="flex items-center gap-3 px-5 py-6 text-sm text-slate-600">
                        <span class="inline-flex h-9 w-9 shrink-0 items-center justify-center rounded-full bg-emerald-100 text-emerald-700"><svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="m5 12 5 5 9-10"/></svg></span>
                        Nothing waiting. Check "Coming up" for the next date.
                    </div>
                @else
                    <ul class="divide-y divide-slate-100">
                        @foreach ($due as [$label, $count, $detail, $why, $url, $topic, $cadence])
                            <li class="grid grid-cols-[auto_minmax(0,1fr)_auto] items-center gap-4 px-5 py-3.5 text-sm">
                                <span class="inline-flex h-9 min-w-9 items-center justify-center rounded-full bg-amber-100 px-2 font-display text-sm font-semibold text-amber-800 tabular-nums">{{ $count }}</span>
                                <div class="min-w-0">
                                    <div class="flex flex-wrap items-center gap-x-2 gap-y-1">
                                        <span class="font-semibold text-slate-900">{{ $label }}</span>
                                        <span class="badge bg-slate-100 text-slate-600">{{ $chip[$cadence] ?? $cadence }}</span>
                                    </div>
                                    <div class="mt-0.5 text-slate-600">{{ $detail }}</div>
                                    <div class="text-xs text-slate-500">{{ $why }}</div>
                                </div>
                                <span class="flex items-center gap-3">
                                    @if ($topic)<a class="text-xs font-semibold text-brand-600 hover:underline" href="{{ route('guide') }}#{{ $topic }}">How</a>@endif
                                    <a class="btn btn-primary" href="{{ $url }}">Open</a>
                                </span>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </div>

            <details class="card overflow-hidden">
                <summary class="card-header cursor-pointer list-none select-none">
                    <h2 class="card-title">All clear</h2>
                    <span class="text-xs text-slate-500">{{ $clear->count() }} {{ Str::plural('step', $clear->count()) }} with nothing waiting · show</span>
                </summary>
                <ul class="divide-y divide-slate-100">
                    @foreach ($clear as [$label, $count, $detail, $why, $url, $topic, $cadence])
                        <li class="grid grid-cols-[auto_minmax(0,1fr)_auto] items-center gap-4 px-5 py-2.5 text-sm">
                            <span class="inline-flex h-7 w-7 items-center justify-center rounded-full bg-emerald-100 text-emerald-700" aria-label="Clear"><svg class="h-3.5 w-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="m5 12 5 5 9-10"/></svg></span>
                            <div class="min-w-0"><span class="font-medium text-slate-800">{{ $label }}</span> <span class="text-xs text-slate-500">· {{ $chip[$cadence] ?? $cadence }}</span></div>
                            <a class="btn btn-secondary" href="{{ $url }}">Open</a>
                        </li>
                    @endforeach
                </ul>
            </details>
        </div>

        <div class="card h-fit overflow-hidden">
            <div class="card-header"><h2 class="card-title">Coming up</h2></div>
            <ul class="divide-y divide-slate-100">
                @forelse ($upcoming as $u)
                    <li class="grid grid-cols-[52px_minmax(0,1fr)] items-center gap-3 px-5 py-3 text-sm">
                        <a href="{{ $u['url'] }}" class="flex flex-col items-center rounded-xl bg-navy-tint py-1.5 text-navy">
                            <span class="text-[10px] font-semibold tracking-wide uppercase">{{ $u['date']->format('M') }}</span>
                            <span class="font-display text-lg leading-none font-semibold">{{ $u['date']->format('j') }}</span>
                        </a>
                        <div class="min-w-0">
                            <a href="{{ $u['url'] }}" class="font-semibold text-slate-900 hover:text-brand-600">{{ $u['label'] }}</a>
                            <div class="text-xs text-slate-500">{{ $u['date']->isToday() ? 'Today' : ($u['date']->isTomorrow() ? 'Tomorrow' : 'In '.(int) \App\Support\Dubai::today()->diffInDays($u['date']).' days') }} · {{ $u['note'] }}</div>
                        </div>
                    </li>
                @empty
                    <li class="px-5 py-4 text-sm text-slate-500">Nothing scheduled.</li>
                @endforelse
            </ul>
        </div>
    </div>
</x-layouts.app>
