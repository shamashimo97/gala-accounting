<x-layouts.app title="Security">
    <x-slot:subtitle>Two-factor authentication and password.</x-slot:subtitle>

    <div class="grid gap-6 lg:grid-cols-2">
        <div class="card">
            <div class="card-header">
                <h2 class="card-title">Two-factor authentication</h2>
                @if ($user->hasConfirmedTwoFactor())
                    <span class="badge bg-emerald-100 text-emerald-800">Enabled</span>
                @else
                    <span class="badge bg-amber-100 text-amber-800">{{ $user->role->canWrite() ? 'Required' : 'Optional' }}</span>
                @endif
            </div>
            <div class="space-y-4 p-5 text-sm text-slate-600">
                @if ($user->hasConfirmedTwoFactor())
                    <p>Your account is protected with an authenticator app.</p>
                    @if ($recoveryCodes)
                        <div class="rounded-2xl border border-amber-200 bg-amber-50 p-4">
                            <p class="font-medium text-amber-900">Save these recovery codes now. They are shown only once.</p>
                            <div class="mt-3 grid grid-cols-2 gap-1 font-mono text-xs text-slate-800">
                                @foreach ($recoveryCodes as $code)<div>{{ $code }}</div>@endforeach
                            </div>
                        </div>
                    @endif
                    <div class="flex flex-wrap gap-3">
                        <form method="POST" action="{{ route('two-factor.regenerate-recovery-codes') }}">@csrf
                            <button class="btn btn-secondary">Regenerate recovery codes</button>
                        </form>
                        <form method="POST" action="{{ route('two-factor.disable') }}">@csrf @method('DELETE')
                            <button class="btn btn-danger">Disable</button>
                        </form>
                    </div>
                    @if (config('gala.require_two_factor') && $user->role->canWrite())
                        <p class="help">Your role requires two-factor authentication. If you disable it you will have to set it up again before you can continue.</p>
                    @endif
                @elseif ($pendingSetup)
                    <p>Scan this QR code with your authenticator app, then enter the 6-digit code to confirm.</p>
                    <div class="inline-block rounded-2xl border border-slate-200 bg-white p-3">{!! $user->twoFactorQrCodeSvg() !!}</div>
                    <p class="help">Or enter this setup key manually: <span class="font-mono text-slate-800">{{ decrypt($user->two_factor_secret) }}</span></p>
                    <form method="POST" action="{{ route('two-factor.confirm') }}" class="flex items-start gap-3">
                        @csrf
                        <div>
                            <input class="input w-40 tracking-widest" name="code" inputmode="numeric" autocomplete="one-time-code" placeholder="123456" autofocus>
                            @error('code', 'confirmTwoFactorAuthentication')<p class="error">{{ $message }}</p>@enderror
                        </div>
                        <button class="btn btn-primary">Confirm</button>
                    </form>
                @else
                    <p>Add a second step at sign-in using an authenticator app (Google Authenticator, 1Password, Authy).</p>
                    <form method="POST" action="{{ route('two-factor.enable') }}">@csrf
                        <button class="btn btn-primary">Set up two-factor authentication</button>
                    </form>
                @endif
            </div>
        </div>

        <div class="card">
            <div class="card-header"><h2 class="card-title">Change password</h2></div>
            <form method="POST" action="{{ route('user-password.update') }}" class="space-y-4 p-5">
                @csrf @method('PUT')
                @if (session('status') === 'password-updated')
                    <div class="rounded-lg bg-emerald-50 px-3 py-2 text-sm text-emerald-800">Password updated.</div>
                @endif
                <div>
                    <label class="label" for="current_password">Current password</label>
                    <input class="input" id="current_password" type="password" name="current_password" required autocomplete="current-password">
                    @error('current_password', 'updatePassword')<p class="error">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label class="label" for="password">New password</label>
                    <input class="input" id="password" type="password" name="password" required autocomplete="new-password">
                    <p class="help">At least 12 characters, with upper and lower case letters and a number.</p>
                    @error('password', 'updatePassword')<p class="error">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label class="label" for="password_confirmation">Confirm new password</label>
                    <input class="input" id="password_confirmation" type="password" name="password_confirmation" required autocomplete="new-password">
                </div>
                <button class="btn btn-primary">Update password</button>
            </form>
        </div>
    </div>
</x-layouts.app>
