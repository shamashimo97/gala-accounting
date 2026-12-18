<x-layouts.guest title="Sign in">
    <form method="POST" action="{{ route('login.store') }}" class="space-y-4">
        @csrf
        <div>
            <label class="label" for="email">Email</label>
            <input class="input" id="email" type="email" name="email" value="{{ old('email') }}" required autofocus autocomplete="username">
            @error('email')<p class="error">{{ $message }}</p>@enderror
        </div>
        <div>
            <label class="label" for="password">Password</label>
            <input class="input" id="password" type="password" name="password" required autocomplete="current-password">
        </div>
        <button class="btn btn-primary w-full">Sign in</button>
        <p class="text-center text-sm"><a class="text-brand-600 hover:underline" href="{{ route('password.request') }}">Forgot your password?</a></p>
        <p class="border-t border-slate-100 pt-4 text-center text-sm text-slate-500">New here? <a class="font-medium text-brand-600 hover:underline" href="{{ route('sign-up') }}">Request access</a></p>
    </form>
</x-layouts.guest>
