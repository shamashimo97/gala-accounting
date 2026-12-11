<x-layouts.guest title="Accept your invitation">
    <p class="mb-4 text-sm text-slate-600">
        You are joining as <span class="font-medium text-slate-900">{{ $invitation->role->label() }}</span>
        with <span class="font-medium text-slate-900">{{ $invitation->email }}</span>.
    </p>
    <form method="POST" action="{{ route('invitations.accept.store', $token) }}" class="space-y-4">
        @csrf
        <div>
            <label class="label" for="name">Full name</label>
            <input class="input" id="name" name="name" value="{{ old('name') }}" required autofocus autocomplete="name">
            @error('name')<p class="error">{{ $message }}</p>@enderror
        </div>
        <div>
            <label class="label" for="password">Password</label>
            <input class="input" id="password" type="password" name="password" required autocomplete="new-password">
            <p class="help">At least 12 characters, with upper and lower case letters and a number.</p>
            @error('password')<p class="error">{{ $message }}</p>@enderror
        </div>
        <div>
            <label class="label" for="password_confirmation">Confirm password</label>
            <input class="input" id="password_confirmation" type="password" name="password_confirmation" required autocomplete="new-password">
        </div>
        <button class="btn btn-primary w-full">Create account</button>
    </form>
</x-layouts.guest>
