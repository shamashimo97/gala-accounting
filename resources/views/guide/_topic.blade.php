<div class="space-y-5 px-6 py-5 text-sm leading-relaxed text-slate-700">
    <div>
        <h3 class="text-xs font-semibold tracking-wide text-slate-500 uppercase">What this page is for</h3>
        <p class="mt-1">{{ $topic['for'] }}</p>
    </div>
    <div>
        <h3 class="text-xs font-semibold tracking-wide text-slate-500 uppercase">When you use it</h3>
        <p class="mt-1">{{ $topic['when'] }}</p>
    </div>
    <div>
        <h3 class="text-xs font-semibold tracking-wide text-slate-500 uppercase">Steps</h3>
        <ol class="mt-2 space-y-2">
            @foreach ($topic['steps'] as $i => $step)
                <li class="flex gap-3"><span class="inline-flex h-6 w-6 shrink-0 items-center justify-center rounded-full bg-brand-50 text-xs font-bold text-brand-700">{{ $i + 1 }}</span><span>{{ $step }}</span></li>
            @endforeach
        </ol>
    </div>
    <div class="rounded-2xl border border-slate-200 bg-slate-50 px-4 py-3">
        <h3 class="text-xs font-semibold tracking-wide text-slate-500 uppercase">What it does in the books</h3>
        <p class="mt-1">{{ $topic['books'] }}</p>
    </div>
    @if (! empty($topic['tips']))
        <div>
            <h3 class="text-xs font-semibold tracking-wide text-slate-500 uppercase">Good to know</h3>
            <ul class="mt-1 list-disc space-y-1 pl-5">@foreach ($topic['tips'] as $tip)<li>{{ $tip }}</li>@endforeach</ul>
        </div>
    @endif
</div>
