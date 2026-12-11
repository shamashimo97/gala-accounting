<x-layouts.guest title="Confirm your password">
    <p class="mb-4 text-sm text-slate-600">Please confirm your password before changing security settings.</p>
    <form method="POST" action="{{ route('password.confirm.store') }}" class="space-y-4">
        @csrf
        <div>
            <label class="label" for="password">Password</label>
            <input class="input" id="password" type="password" name="password" required autofocus autocomplete="current-password">
            @error('password')<p class="error">{{ $message }}</p>@enderror
        </div>
        <button class="btn btn-primary w-full">Confirm</button>
    </form>
</x-layouts.guest>
