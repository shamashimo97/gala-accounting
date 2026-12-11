<x-layouts.guest title="Two-factor authentication">
    <form method="POST" action="{{ route('two-factor.login.store') }}" class="space-y-4">
        @csrf
        <div>
            <label class="label" for="code">Authentication code</label>
            <input class="input tracking-widest" id="code" name="code" inputmode="numeric" autocomplete="one-time-code" autofocus>
            <p class="help">The 6-digit code from your authenticator app.</p>
            @error('code')<p class="error">{{ $message }}</p>@enderror
        </div>
        <details class="text-sm text-slate-600">
            <summary class="cursor-pointer text-brand-600">Use a recovery code instead</summary>
            <input class="input mt-2" name="recovery_code" autocomplete="off" placeholder="Recovery code">
            @error('recovery_code')<p class="error">{{ $message }}</p>@enderror
        </details>
        <button class="btn btn-primary w-full">Verify</button>
    </form>
</x-layouts.guest>
