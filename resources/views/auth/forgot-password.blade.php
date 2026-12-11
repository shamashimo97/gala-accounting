<x-layouts.guest title="Reset your password">
    <form method="POST" action="{{ route('password.email') }}" class="space-y-4">
        @csrf
        <div>
            <label class="label" for="email">Email</label>
            <input class="input" id="email" type="email" name="email" value="{{ old('email') }}" required autofocus>
            @error('email')<p class="error">{{ $message }}</p>@enderror
        </div>
        <button class="btn btn-primary w-full">Email me a reset link</button>
        <p class="text-center text-sm"><a class="text-brand-600 hover:underline" href="{{ route('login') }}">Back to sign in</a></p>
    </form>
</x-layouts.guest>
