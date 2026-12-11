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
<body class="h-full bg-brand-950 font-sans antialiased">
    <main class="flex min-h-full items-center justify-center px-4 py-12">
        <div class="w-full max-w-sm">
            <div class="mb-8 text-center">
                <div class="text-xs font-semibold tracking-[0.25em] text-brand-100/70 uppercase">Gala Guests</div>
                <div class="mt-1 text-xl font-semibold text-white">Accounting</div>
            </div>
            <div class="rounded-2xl bg-white p-7 shadow-xl">
                @if ($title)
                    <h1 class="mb-5 text-lg font-semibold text-slate-900">{{ $title }}</h1>
                @endif
                @if (session('status'))
                    <div class="mb-4 rounded-lg bg-emerald-50 px-3 py-2 text-sm text-emerald-800">{{ session('status') }}</div>
                @endif
                {{ $slot }}
            </div>
            <p class="mt-6 text-center text-xs text-brand-100/50">Internal system. Access by invitation only.</p>
        </div>
    </main>
</body>
</html>
