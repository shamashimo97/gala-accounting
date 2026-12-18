<x-layouts.guest title="Request access">
    <form method="POST" action="{{ route('sign-up.store') }}" class="space-y-4">
        @csrf
        <p class="text-sm text-slate-500">Accountants and staff can ask for an account here. The owner approves each request before you can sign in.</p>
        <div>
            <label class="label" for="name">Full name</label>
            <input class="input" id="name" type="text" name="name" value="{{ old('name') }}" required autofocus autocomplete="name">
            @error('name')<p class="error">{{ $message }}</p>@enderror
        </div>
        <div>
            <label class="label" for="email">Email</label>
            <input class="input" id="email" type="email" name="email" value="{{ old('email') }}" required autocomplete="username">
            @error('email')<p class="error">{{ $message }}</p>@enderror
        </div>
        <div>
            <label class="label" for="requested_role">I am</label>
            <select class="input" id="requested_role" name="requested_role">
                @foreach ($roles as $role)
                    <option value="{{ $role->value }}" @selected(old('requested_role', 'accountant') === $role->value)>{{ $role === \App\Enums\Role::ReadOnly ? 'Someone who only needs to view' : $role->label() }}</option>
                @endforeach
            </select>
            @error('requested_role')<p class="error">{{ $message }}</p>@enderror
        </div>
        <div>
            <label class="label" for="signup_note">Note for the owner <span class="font-normal text-slate-400">(optional)</span></label>
            <input class="input" id="signup_note" type="text" name="signup_note" value="{{ old('signup_note') }}" maxlength="500" placeholder="e.g. Your firm, or who asked you to join">
            @error('signup_note')<p class="error">{{ $message }}</p>@enderror
        </div>
        <div>
            <label class="label" for="password">Password</label>
            <input class="input" id="password" type="password" name="password" required autocomplete="new-password">
            <p class="mt-1 text-xs text-slate-400">At least 12 characters, with upper and lower case and a number.</p>
            @error('password')<p class="error">{{ $message }}</p>@enderror
        </div>
        <div>
            <label class="label" for="password_confirmation">Confirm password</label>
            <input class="input" id="password_confirmation" type="password" name="password_confirmation" required autocomplete="new-password">
        </div>
        <button class="btn btn-primary w-full">Request access</button>
        <p class="text-center text-sm"><a class="text-brand-600 hover:underline" href="{{ route('login') }}">Already have an account? Sign in</a></p>
    </form>
</x-layouts.guest>
