<x-layouts.app title="Guide">
    <x-slot:subtitle>How the app works, page by page: what each page is for, when to use it, the steps, and what it does in the books. The same text opens on each page under "How this page works" (or press ?).</x-slot:subtitle>
    <x-slot:actions><a class="btn btn-primary" href="{{ route('today') }}">What to do now</a></x-slot:actions>

    <div class="card p-4">
        <label class="label" for="guide-search">Search the guide</label>
        <input class="input" id="guide-search" type="search" placeholder="For example: suspense, payout, VAT, lock" autocomplete="off">
    </div>

    <div class="card" data-guide-item>
        <div class="card-header"><h2 class="card-title">The month end, in order</h2></div>
        <ol class="divide-y divide-slate-100">
            @foreach ($monthEnd as $i => [$step, $key])
                <li class="flex items-center justify-between gap-4 px-5 py-3 text-sm">
                    <span class="flex items-center gap-3"><span class="inline-flex h-6 w-6 shrink-0 items-center justify-center rounded-full bg-brand-50 text-xs font-bold text-brand-700">{{ $i + 1 }}</span>{{ $step }}</span>
                    <span class="flex shrink-0 gap-3"><a class="text-brand-600 hover:underline" href="#{{ $key }}">How</a><a class="font-semibold text-brand-600 hover:underline" href="{{ route($topics[$key]['link']) }}">Open</a></span>
                </li>
            @endforeach
        </ol>
    </div>

    <div class="grid gap-4 lg:grid-cols-[14rem_1fr]">
        <nav class="card h-fit p-3 text-sm lg:sticky lg:top-4" aria-label="Guide topics">
            @foreach ($topics as $key => $topic)
                <a class="block rounded-lg px-3 py-1.5 text-slate-700 hover:bg-slate-100" href="#{{ $key }}">{{ $topic['title'] }}</a>
            @endforeach
            <a class="block rounded-lg px-3 py-1.5 text-slate-700 hover:bg-slate-100" href="#words">Words the app uses</a>
        </nav>
        <div class="space-y-4">
            @foreach ($topics as $key => $topic)
                <section class="card scroll-mt-4 overflow-hidden" id="{{ $key }}" data-guide-item>
                    <div class="card-header"><h2 class="card-title">{{ $topic['title'] }}</h2><a class="btn btn-secondary px-3 py-1.5 text-xs" href="{{ route($topic['link']) }}">Open the page</a></div>
                    @include('guide._topic', ['topic' => $topic])
                </section>
            @endforeach
            <section class="card scroll-mt-4 overflow-hidden" id="words">
                <div class="card-header"><h2 class="card-title">Words the app uses</h2></div>
                <dl class="divide-y divide-slate-100 text-sm">
                    @foreach ($glossary as $word => $meaning)
                        <div class="grid gap-1 px-5 py-3 sm:grid-cols-[12rem_1fr]" data-guide-item><dt class="font-semibold text-slate-900">{{ $word }}</dt><dd>{{ $meaning }}</dd></div>
                    @endforeach
                </dl>
            </section>
            <p class="hidden text-sm text-slate-500" id="guide-empty">Nothing in the guide matches that. Try a shorter word.</p>
        </div>
    </div>

    <script>
        (function () {
            var input = document.getElementById('guide-search'), items = document.querySelectorAll('[data-guide-item]'), empty = document.getElementById('guide-empty');
            input.addEventListener('input', function () {
                var q = input.value.trim().toLowerCase(), shown = 0;
                items.forEach(function (el) { var hit = q === '' || el.textContent.toLowerCase().indexOf(q) !== -1; el.style.display = hit ? '' : 'none'; if (hit) shown++; });
                empty.classList.toggle('hidden', shown > 0);
            });
        })();
    </script>
</x-layouts.app>
