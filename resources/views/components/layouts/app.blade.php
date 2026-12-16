@props(['title'])
@php
    // [label, route, ability, pattern that marks it active]; null label = group heading
    $nav = [
        ['Dashboard', 'dashboard', null, 'dashboard'],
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
@endphp
<!DOCTYPE html>
<html lang="en" class="h-full">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>{{ $title }} · Gala Guests Accounting</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="h-full bg-ground font-sans text-slate-900 antialiased">
<div class="flex min-h-full">
    <aside class="sticky top-0 hidden h-screen w-60 shrink-0 flex-col bg-brand-950 md:flex">
        <div class="px-5 py-6">
            <div class="text-[11px] font-semibold tracking-[0.25em] text-brand-100/60 uppercase">Gala Guests</div>
            <div class="text-base font-semibold text-white">Accounting</div>
        </div>
        <nav class="flex-1 space-y-0.5 overflow-y-auto px-3">
            @foreach ($nav as [$label, $route, $ability, $pattern])
                @if ($label === null)
                    <div class="px-3 pt-4 pb-1 text-[10px] font-semibold tracking-[0.18em] text-brand-100/40 uppercase">{{ $route }}</div>
                @elseif (! $ability || $user->can($ability))
                    <a href="{{ route($route) }}" @class([
                        'block rounded-lg px-3 py-1.5 text-sm font-medium transition',
                        'bg-white/10 text-white' => request()->routeIs($pattern),
                        'text-brand-100/70 hover:bg-white/5 hover:text-white' => ! request()->routeIs($pattern),
                    ])>{{ $label }}</a>
                @endif
            @endforeach
        </nav>
        <div class="border-t border-white/10 px-5 py-4">
            <div class="truncate text-sm font-medium text-white">{{ $user->name }}</div>
            <div class="text-xs text-brand-100/60">{{ $user->role->label() }}</div>
            <div class="mt-3 flex items-center gap-3 text-xs">
                <a href="{{ route('security') }}" class="text-brand-100/80 hover:text-white">Security</a>
                <form method="POST" action="{{ route('logout') }}">@csrf
                    <button class="cursor-pointer text-brand-100/80 hover:text-white">Sign out</button>
                </form>
            </div>
        </div>
    </aside>

    <div class="flex min-w-0 flex-1 flex-col">
        <header class="flex items-center justify-between border-b border-slate-200 bg-white px-6 py-4">
            <div>
                <h1 class="text-lg font-semibold text-slate-900">{{ $title }}</h1>
                @isset($subtitle)<p class="mt-0.5 text-sm text-slate-500">{{ $subtitle }}</p>@endisset
            </div>
            <div class="flex items-center gap-3">
                {{ $actions ?? '' }}
                <span class="hidden text-xs text-slate-400 sm:inline">{{ \App\Support\Dubai::now()->format('D d M Y, H:i') }} Dubai</span>
                <nav class="flex gap-3 text-sm md:hidden">
                    @foreach ($nav as [$label, $route, $ability])
                        @if ($label !== null && (! $ability || $user->can($ability)))<a class="text-brand-600" href="{{ route($route) }}">{{ $label }}</a>@endif
                    @endforeach
                </nav>
            </div>
        </header>

        <main class="flex-1 space-y-6 p-6">
            @if (session('status') && ! request()->routeIs('security'))
                <div class="rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800">{{ session('status') }}</div>
            @endif
            @if (session('warning'))
                <div class="rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900">{{ session('warning') }}</div>
            @endif
            @if ($errors->any())
                <div class="rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">
                    <ul class="list-inside list-disc space-y-0.5">
                        @foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach
                    </ul>
                </div>
            @endif
            {{ $slot }}
        </main>
    </div>
</div>
</body>
</html>
