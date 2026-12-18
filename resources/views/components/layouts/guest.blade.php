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
            <div class="mb-8 text-center">
                <img src="{{ asset('brand/logo-galaguests-white.png') }}" alt="Gala Guests" class="mx-auto h-8 w-auto">
                <div class="mt-2 text-xs font-semibold tracking-[0.25em] text-white/60 uppercase">Accounting</div>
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
