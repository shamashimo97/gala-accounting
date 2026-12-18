@props(['title' => null])
<!DOCTYPE html>
<html lang="en" class="h-full">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>{{ $title ? $title.' · ' : '' }}Gala Guests Accounting</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="h-full bg-navy bg-[radial-gradient(ellipse_at_top,rgba(255,75,20,0.18),transparent_55%)] font-sans antialiased">
    <main class="flex min-h-full items-center justify-center px-4 py-12">
        <div class="w-full max-w-sm">
            <div class="mb-8 flex items-center justify-center gap-3">
                <span class="flex h-11 w-11 items-center justify-center rounded-xl bg-accent text-xl font-extrabold text-white">G</span>
                <div class="leading-tight">
                    <div class="text-lg font-bold text-white">Gala Guests</div>
                    <div class="text-sm font-medium text-white/60">Accounting</div>
                </div>
            </div>
            <div class="rounded-[20px] bg-white p-7 shadow-2xl">
                @if ($title)
                    <h1 class="mb-5 text-xl font-bold tracking-[-0.02em] text-slate-900">{{ $title }}</h1>
                @endif
                @if (session('status'))
                    <div class="mb-4 rounded-lg bg-emerald-50 px-3 py-2 text-sm text-emerald-800">{{ session('status') }}</div>
                @endif
                {{ $slot }}
            </div>
            <p class="mt-6 text-center text-xs text-white/45">Internal system. Access by invitation or the owner's approval.</p>
        </div>
    </main>
</body>
</html>
