@props(['title', 'heading' => null])
@php
    // [label, route, ability, pattern that marks it active]; null label = group heading
    $nav = [
        ['Dashboard', 'dashboard', null, 'dashboard'],
        ['What to do now', 'today', null, 'today'],
        ['Guide', 'guide', null, 'guide'],
        ['Company insights', 'insights.index', 'view-insights', 'insights.*'],
        [null, 'Master data', null, null],
        ['Landlords', 'landlords.index', null, 'landlords.*'],
        ['Properties', 'properties.index', null, 'properties.*'],
        ['Listing mapping', 'listings.index', null, 'listings.*'],
        ['Completeness', 'completeness.index', null, 'completeness.*'],
        ['Channels', 'channels.index', null, 'channels.*'],
        ['Import', 'import.show', 'manage-masterdata', 'import.*'],
        [null, 'Bookings', null, null],
        ['Reservations', 'reservations.index', null, 'reservations.*'],
        ['Discrepancies', 'discrepancies.index', null, 'discrepancies.*'],
        ['Hostaway sync', 'sync.index', null, 'sync.*'],
        [null, 'Invoicing', null, null],
        ['Documents', 'documents.index', null, 'documents.*'],
        ['Conversion calendar', 'conversions.index', null, 'conversions.*'],
        [null, 'Money', null, null],
        ['Company expenses', 'expenses.index', null, ['expenses.index', 'expenses.create', 'expenses.show', 'expenses.edit']],
        ['Expense register', 'expenses.register', null, 'expenses.register'],
        ['Recurring bills', 'expenses.recurring', null, 'expenses.recurring*'],
        ['Suppliers', 'suppliers.index', null, 'suppliers.*'],
        ['Owner statements', 'statements.index', null, 'statements.*'],
        ['Property statements', 'property-statements.index', null, 'property-statements.*'],
        ['Owner expenses', 'owner-expenses.index', null, 'owner-expenses.*'],
        ['Payouts', 'payouts.index', null, 'payouts.*'],
        [null, 'Bank', null, null],
        ['Bank cycles', 'bank.index', null, ['bank.index', 'bank.cycles.*', 'bank.accounts']],
        ['Upload statement', 'bank.upload', 'manage-bank', ['bank.upload', 'bank.imports.*']],
        ['Match review', 'bank.review', null, 'bank.review'],
        ['Missing money', 'bank.missing', null, 'bank.missing'],
        ['Expected payouts', 'bank.expected', null, 'bank.expected'],
        ['Variances', 'bank.variances', null, 'bank.variances'],
        ['Rules', 'bank.rules', null, 'bank.rules'],
        ['Bank reports', 'bank.reports', null, 'bank.reports'],
        [null, 'Control', null, null],
        ['Reconciliation', 'reconciliation.index', null, 'reconciliation.*'],
        ['Tourism Dirham', 'reconcile.tourism-dirham', null, 'reconcile.tourism-dirham*'],
        ['Owner payout cycles', 'reconcile.owner-payouts', null, 'reconcile.owner-payouts*'],
        ['Cleaning check', 'reconcile.cleaning', null, 'reconcile.cleaning*'],
        ['VAT', 'vat.index', null, 'vat.*'],
        ['E-invoicing', 'einvoicing.index', 'view-financials', 'einvoicing.*'],
        ['Audit pack', 'audit-pack.form', 'export-audit-pack', 'audit-pack.*'],
        [null, 'Ledgers', null, null],
        ['Ledgers', 'ledger.index', null, ['ledger.index', 'ledger.landlord', 'ledger.account']],
        ['Journals', 'ledger.journals', null, ['ledger.journals', 'ledger.entry', 'ledger.create']],
        ['Financial statements', 'financials.index', 'view-financials', 'financials.*'],
        ['Trial balance', 'ledger.trial-balance', null, 'ledger.trial-balance'],
        ['Period locks', 'period-locks.index', null, 'period-locks.*'],
        [null, 'System', null, null],
        ['Company profile', 'company.edit', null, 'company.*'],
        ['Settings', 'settings.index', null, 'settings.*'],
        ['Accountant questions', 'accountant-questions.index', null, 'accountant-questions.*'],
        ['Audit log', 'audit-log.index', 'view-audit-log', 'audit-log.*'],
        ['MCP activity', 'mcp-activity.index', 'view-audit-log', 'mcp-activity.*'],
        ['API tokens', 'api-tokens.index', 'manage-settings', 'api-tokens.*'],
        ['Backfill', 'backfill.index', 'manage-settings', 'backfill.*'],
        ['Users', 'users.index', 'manage-users', 'users.*'],
    ];
    $user = auth()->user();

    // Line icons (24x24, stroke) for the top items and each group, in the SwiftStay rail style.
    $icons = [
        'Dashboard' => '<path d="M3 10.5 12 3l9 7.5"/><path d="M5 9.5V21h14V9.5"/><path d="M10 21v-6h4v6"/>',
        'Company insights' => '<path d="M3 17l5-5 4 4 8-8"/><path d="M14 8h6v6"/>',
        'What to do now' => '<path d="M9 6h11M9 12h11M9 18h11"/><path d="m3.5 6 1 1 2-2M3.5 12l1 1 2-2M3.5 18l1 1 2-2"/>',
        'Guide' => '<circle cx="12" cy="12" r="9"/><path d="M9.5 9.5a2.5 2.5 0 1 1 3.5 2.3c-.6.3-1 .9-1 1.6V14"/><path d="M12 17h.01"/>',
        'Master data' => '<path d="M4 21V8l8-5 8 5v13"/><path d="M9 21v-6h6v6"/><path d="M9 11h.01M15 11h.01"/>',
        'Bookings' => '<rect x="3" y="5" width="18" height="16" rx="2"/><path d="M16 3v4M8 3v4M3 10h18"/>',
        'Invoicing' => '<path d="M14 3H7a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V8z"/><path d="M14 3v5h5M9 13h6M9 17h4"/>',
        'Money' => '<rect x="2.5" y="6" width="19" height="13" rx="2"/><path d="M2.5 10h19"/><path d="M16 15h2"/>',
        'Bank' => '<path d="M3 10h18L12 4z"/><path d="M5 10v8M9.5 10v8M14.5 10v8M19 10v8M3 21h18"/>',
        'Control' => '<path d="M12 3l8 3v6c0 4.5-3.4 8.2-8 9-4.6-.8-8-4.5-8-9V6z"/><path d="m9 12 2 2 4-4"/>',
        'Ledgers' => '<path d="M4 5a2 2 0 0 1 2-2h13v16H6a2 2 0 0 0-2 2z"/><path d="M4 19V5M8 7h7M8 11h7"/>',
        'System' => '<circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.7 1.7 0 0 0 .3 1.8l.1.1a2 2 0 1 1-2.8 2.8l-.1-.1a1.7 1.7 0 0 0-2.9 1.2V21a2 2 0 1 1-4 0v-.1A1.7 1.7 0 0 0 9 19.4a1.7 1.7 0 0 0-1.8.3l-.1.1a2 2 0 1 1-2.8-2.8l.1-.1A1.7 1.7 0 0 0 3.6 15 1.7 1.7 0 0 0 2 14H2a2 2 0 1 1 0-4h.1A1.7 1.7 0 0 0 3.6 9a1.7 1.7 0 0 0-.3-1.8l-.1-.1a2 2 0 1 1 2.8-2.8l.1.1A1.7 1.7 0 0 0 9 4.6 1.7 1.7 0 0 0 10 3V3a2 2 0 1 1 4 0v.1a1.7 1.7 0 0 0 1 1.5 1.7 1.7 0 0 0 1.8-.3l.1-.1a2 2 0 1 1 2.8 2.8l-.1.1a1.7 1.7 0 0 0-.3 1.8V9a1.7 1.7 0 0 0 1.5 1H21a2 2 0 1 1 0 4h-.1a1.7 1.7 0 0 0-1.5 1z"/>',
    ];

    // Turn the flat list into top-level links and collapsible groups (only items this user may see).
    $sections = [];
    $group = null;
    foreach ($nav as [$label, $route, $ability, $pattern]) {
        if ($label === null) {
            $sections[] = ['group' => $route, 'items' => []];
            $group = array_key_last($sections);
        } elseif (! $ability || $user->can($ability)) {
            $item = ['label' => $label, 'route' => $route, 'active' => request()->routeIs($pattern)];
            if ($group === null) {
                $sections[] = ['link' => $item];
            } else {
                $sections[$group]['items'][] = $item;
            }
        }
    }
    $sections = array_values(array_filter($sections, fn ($s) => isset($s['link']) || count($s['items']) > 0));
    $initials = collect(preg_split('/\s+/', trim($user->name)))->filter()->take(2)->map(fn ($w) => mb_strtoupper(mb_substr($w, 0, 1)))->implode('');
    $now = \App\Support\Dubai::now();
    $help = \App\Support\Guide::forRoute(request()->route()?->getName());
@endphp
<!DOCTYPE html>
<html lang="en" class="h-full">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <meta name="theme-color" content="#052338">
    <title>{{ $title }} · Gala Guests Accounting</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="h-full bg-ground font-sans text-slate-700 antialiased">
<div class="flex min-h-full">
    <aside class="sticky top-0 hidden h-screen w-[248px] shrink-0 flex-col bg-navy md:flex">
        <a href="{{ route('dashboard') }}" class="block px-5 pt-5 pb-3">
            <img src="{{ asset('brand/logo-galaguests-white.png') }}" alt="Gala Guests" class="h-[22px] w-auto">
            <span class="mt-1.5 block pl-[1px] text-[11px] font-semibold tracking-[0.18em] text-white/55 uppercase">Accounting</span>
        </a>

        <nav class="nav-scroll min-h-0 flex-1 space-y-0.5 pt-2 pr-1.5 pb-4 pl-3" data-nav>
            @foreach ($sections as $section)
                @isset($section['link'])
                    @php($item = $section['link'])
                    <a href="{{ route($item['route']) }}" @class(['nav-link', 'is-active' => $item['active']])>
                        <svg class="h-[18px] w-[18px] shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">{!! $icons[$item['label']] ?? $icons['Dashboard'] !!}</svg>
                        <span class="truncate">{{ $item['label'] }}</span>
                    </a>
                @else
                    @php($hasActive = collect($section['items'])->contains('active', true))
                    <details @class(['nav-group', 'has-active' => $hasActive]) data-group="{{ $section['group'] }}" @if ($hasActive) open @endif>
                        <summary>
                            <svg class="h-[18px] w-[18px] shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">{!! $icons[$section['group']] ?? $icons['System'] !!}</svg>
                            <span class="truncate">{{ $section['group'] }}</span>
                            <svg class="chev" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="m6 9 6 6 6-6"/></svg>
                        </summary>
                        <div class="mt-0.5 mb-1 space-y-0.5">
                            @foreach ($section['items'] as $item)
                                <a href="{{ route($item['route']) }}" @class(['nav-sub', 'is-active' => $item['active']])><span class="truncate">{{ $item['label'] }}</span></a>
                            @endforeach
                        </div>
                    </details>
                @endisset
            @endforeach
        </nav>

        <div class="border-t border-white/10 px-3 py-3">
            <div class="flex items-center gap-2.5 rounded-[10px] px-1.5 py-1">
                <span class="flex h-8 w-8 shrink-0 items-center justify-center rounded-full bg-white/15 text-xs font-bold text-white">{{ $initials }}</span>
                <div class="min-w-0 leading-tight">
                    <div class="truncate text-[13px] font-semibold text-white">{{ $user->name }}</div>
                    <div class="truncate text-[11px] text-white/55">{{ $user->role->label() }}</div>
                </div>
            </div>
            <div class="mt-2 flex items-center gap-1 text-xs">
                <a href="{{ route('security') }}" class="rounded-lg px-2 py-1 font-medium text-white/70 hover:bg-white/[0.07] hover:text-white">Security</a>
                <form method="POST" action="{{ route('logout') }}">@csrf
                    <button class="cursor-pointer rounded-lg px-2 py-1 font-medium text-white/70 hover:bg-white/[0.07] hover:text-white">Sign out</button>
                </form>
            </div>
        </div>
    </aside>

    <div class="flex min-w-0 flex-1 flex-col">
        @if ($viewer = \App\Support\ViewAs::realUser())
            <div class="sticky top-0 z-40 flex flex-wrap items-center justify-between gap-3 bg-accent px-5 py-2.5 text-sm text-white shadow-md md:px-7" role="status">
                <span class="flex items-center gap-2">
                    <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12z"/><circle cx="12" cy="12" r="3"/></svg>
                    <span><strong>Viewing as {{ $user->name }}</strong> ({{ $user->role->label() }}). This is exactly what they see. Read-only: nothing can be changed.</span>
                </span>
                <form method="POST" action="{{ route('view-as.exit') }}">@csrf
                    <button class="cursor-pointer rounded-lg bg-white px-3 py-1 text-[13px] font-bold text-accent hover:bg-white/90">Exit view as</button>
                </form>
            </div>
        @endif
        {{-- Mobile bar: the rail is hidden below md --}}
        <div class="flex items-center gap-3 overflow-x-auto bg-navy px-4 py-3 md:hidden">
            <img src="{{ asset('brand/logo-galaguests-white.png') }}" alt="Gala Guests" class="h-5 w-auto shrink-0">
            <nav class="flex gap-3 text-sm whitespace-nowrap">
                @foreach ($nav as [$label, $route, $ability])
                    @if ($label !== null && (! $ability || $user->can($ability)))<a class="text-white/80 hover:text-white" href="{{ route($route) }}">{{ $label }}</a>@endif
                @endforeach
            </nav>
        </div>

        <header class="bg-linear-to-b from-navy-tint/80 to-transparent px-5 pt-6 pb-2 md:px-7">
            <div class="flex flex-wrap items-start justify-between gap-4">
                <div class="min-w-0">
                    <h1 class="text-[26px] leading-tight font-semibold tracking-[-0.03em] text-slate-900 md:text-[30px]">{{ $heading ?? $title }}</h1>
                    @isset($subtitle)<p class="mt-1 max-w-4xl text-sm text-slate-500">{{ $subtitle }}</p>@endisset
                    <p class="mt-1.5 text-xs text-slate-400">{{ $now->format('l d.m') }} · {{ $now->format('g:i A') }} Dubai time</p>
                </div>
                @if (isset($actions) || $help)
                    <div class="flex flex-wrap items-center gap-2">
                        @if ($help)<button type="button" class="btn btn-secondary" data-help-open aria-haspopup="dialog"><span aria-hidden="true" class="mr-1 inline-flex h-5 w-5 items-center justify-center rounded-full bg-brand-600 text-xs font-bold text-white">?</span>How this page works</button>@endif
                        {{ $actions ?? '' }}
                    </div>
                @endif
            </div>
        </header>

        <main class="flex-1 space-y-6 px-5 pt-4 pb-10 md:px-7">
            @if (! \App\Support\ViewAs::active() && $user->can('manage-users') && ! request()->routeIs('users.*') && ($waiting = \App\Models\User::pendingApproval()->count()) > 0)
                <div class="flex flex-wrap items-center justify-between gap-3 rounded-2xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm font-medium text-amber-900">
                    <span>{{ $waiting }} {{ Str::plural('sign-up', $waiting) }} waiting for your approval.</span>
                    <a href="{{ route('users.index') }}#approvals" class="btn btn-secondary">Review</a>
                </div>
            @endif
            @if (session('status') && ! request()->routeIs('security'))
                <div class="rounded-2xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm font-medium text-emerald-800">{{ session('status') }}</div>
            @endif
            @if (session('warning'))
                <div class="rounded-2xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm font-medium text-amber-900">{{ session('warning') }}</div>
            @endif
            @if ($errors->any())
                <div class="rounded-2xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">
                    <ul class="list-inside list-disc space-y-0.5">
                        @foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach
                    </ul>
                </div>
            @endif
            {{ $slot }}
        </main>
        @if ($help)
            <dialog id="help-panel" class="m-0 ml-auto h-full max-h-none w-full max-w-xl overflow-y-auto bg-white p-0 shadow-2xl backdrop:bg-navy/40" aria-labelledby="help-title">
                <div class="sticky top-0 flex items-center justify-between gap-4 border-b border-slate-200 bg-white px-6 py-4">
                    <div><div class="text-xs font-semibold tracking-wide text-brand-600 uppercase">How this page works</div><h2 id="help-title" class="text-xl font-bold text-slate-900">{{ $help['title'] }}</h2></div>
                    <button type="button" class="btn btn-secondary" data-help-close>Close</button>
                </div>
                @include('guide._topic', ['topic' => $help])
                <div class="border-t border-slate-200 px-6 py-4 text-sm"><a class="font-semibold text-brand-600 hover:underline" href="{{ route('guide') }}#{{ $help['key'] }}">Open the full guide</a> · <a class="font-semibold text-brand-600 hover:underline" href="{{ route('today') }}">What to do now</a></div>
            </dialog>
        @endif
    </div>
</div>
<script>
    // "How this page works": open the help panel from the header button, or with "?" on the keyboard.
    (function () {
        var panel = document.getElementById('help-panel');
        if (! panel) return;
        document.querySelectorAll('[data-help-open]').forEach(function (b) { b.addEventListener('click', function () { panel.showModal(); }); });
        panel.querySelectorAll('[data-help-close]').forEach(function (b) { b.addEventListener('click', function () { panel.close(); }); });
        panel.addEventListener('click', function (e) { if (e.target === panel) panel.close(); });
        document.addEventListener('keydown', function (e) {
            if (e.key === '?' && ! /^(INPUT|SELECT|TEXTAREA)$/.test(e.target.tagName) && ! panel.open) { e.preventDefault(); panel.showModal(); }
        });
    })();
</script>
<script>
    // Remember which sidebar groups are open, like SwiftStay's rail. The group holding the current page always opens.
    (function () {
        var key = 'gg.nav.open';
        var saved = [];
        try { saved = JSON.parse(localStorage.getItem(key) || '[]'); } catch (e) {}
        document.querySelectorAll('[data-nav] details[data-group]').forEach(function (d) {
            if (saved.indexOf(d.dataset.group) !== -1) d.open = true;
            d.addEventListener('toggle', function () {
                var open = Array.prototype.map.call(document.querySelectorAll('[data-nav] details[data-group][open]'), function (x) { return x.dataset.group; });
                try { localStorage.setItem(key, JSON.stringify(open)); } catch (e) {}
            });
        });
        // Bring the current page into view inside the menu only; never scroll the page itself.
        var nav = document.querySelector('[data-nav]');
        var active = nav && nav.querySelector('.is-active');
        if (active) {
            var top = active.offsetTop - nav.offsetTop;
            if (top < nav.scrollTop || top + active.offsetHeight > nav.scrollTop + nav.clientHeight) nav.scrollTop = top - nav.clientHeight / 2;
        }
    })();
</script>
</body>
</html>
