<x-layouts.app title="Users">
    <x-slot:subtitle>People join by invitation, or sign up at {{ route('sign-up') }} and wait for your approval.</x-slot:subtitle>

    @if (session('reset_link'))
        @php($link = session('reset_link'))
        <div class="card border-amber-300 p-5">
            <h2 class="card-title">One-time reset link for {{ $link['name'] }}</h2>
            <p class="mt-1 text-sm text-slate-500">Send it to them yourself (for example on WhatsApp). It works once and expires in {{ $link['minutes'] }} minutes. It is shown only now.</p>
            <div class="mt-3 flex flex-wrap items-center gap-2">
                <input class="input min-w-0 flex-1 font-mono text-xs" type="text" readonly value="{{ $link['url'] }}" id="reset-link" onclick="this.select()">
                <button type="button" class="btn btn-secondary" onclick="navigator.clipboard.writeText(document.getElementById('reset-link').value); this.textContent='Copied'">Copy</button>
            </div>
        </div>
    @endif

    <div class="card overflow-hidden" id="approvals">
        <div class="card-header">
            <h2 class="card-title">Sign-ups waiting for approval</h2>
            @if ($pending->isNotEmpty())<span class="badge bg-amber-100 text-amber-800">{{ $pending->count() }} waiting</span>@endif
        </div>
        <table class="table">
            <thead><tr><th>Name</th><th>Email</th><th>Asked for</th><th>Note</th><th>Signed up</th><th>Give role</th><th></th></tr></thead>
            <tbody>
            @forelse ($pending as $applicant)
                <tr>
                    <td class="font-medium text-slate-900">{{ $applicant->name }}</td>
                    <td>{{ $applicant->email }}</td>
                    <td>{{ \App\Enums\Role::tryFrom((string) $applicant->requested_role)?->label() ?? '-' }}</td>
                    <td class="max-w-xs text-sm text-slate-500">{{ $applicant->signup_note ?: '-' }}</td>
                    <td class="whitespace-nowrap">@dubai($applicant->created_at)</td>
                    <td>
                        <form method="POST" action="{{ route('users.approve', $applicant) }}" id="approve-{{ $applicant->id }}">@csrf</form>
                        <select class="input w-40" name="role" form="approve-{{ $applicant->id }}">
                            @foreach ($roles as $role)
                                <option value="{{ $role->value }}" @selected(($applicant->requested_role ?: 'read_only') === $role->value)>{{ $role->label() }}</option>
                            @endforeach
                        </select>
                    </td>
                    <td class="text-right whitespace-nowrap">
                        <button class="btn btn-primary" form="approve-{{ $applicant->id }}">Approve</button>
                        <form method="POST" action="{{ route('users.reject', $applicant) }}" class="inline" onsubmit="return confirm('Reject the sign-up from {{ addslashes($applicant->name) }}?')">@csrf
                            <button class="btn btn-danger">Reject</button>
                        </form>
                    </td>
                </tr>
            @empty
                <tr><td colspan="7" class="text-slate-500">Nobody is waiting. New sign-ups appear here and you get an email.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>

    <div class="card">
        <div class="card-header"><h2 class="card-title">Invite a user</h2></div>
        <form method="POST" action="{{ route('invitations.store') }}" class="flex flex-wrap items-end gap-4 p-5">
            @csrf
            <div class="min-w-64 flex-1">
                <label class="label" for="email">Email</label>
                <input class="input" id="email" type="email" name="email" value="{{ old('email') }}" required>
            </div>
            <div class="w-48">
                <label class="label" for="role">Role</label>
                <select class="input" id="role" name="role">
                    @foreach ($roles as $role)
                        <option value="{{ $role->value }}" @selected(old('role', 'read_only') === $role->value)>{{ $role->label() }}</option>
                    @endforeach
                </select>
            </div>
            <button class="btn btn-primary">Send invitation</button>
        </form>
    </div>

    <div class="card overflow-hidden">
        <div class="card-header"><h2 class="card-title">Users</h2></div>
        <table class="table">
            <thead><tr><th>Name</th><th>Email</th><th>Two-factor</th><th>Role</th><th>Status</th><th></th></tr></thead>
            <tbody>
            @foreach ($users as $user)
                <tr>
                    <td class="font-medium text-slate-900">{{ $user->name }}</td>
                    <td>{{ $user->email }}</td>
                    <td>
                        @if ($user->hasConfirmedTwoFactor())
                            <span class="badge bg-emerald-100 text-emerald-800">On</span>
                        @else
                            <span class="badge bg-slate-100 text-slate-600">Off</span>
                        @endif
                    </td>
                    <form method="POST" action="{{ route('users.update', $user) }}" id="user-{{ $user->id }}">@csrf @method('PUT')</form>
                    <td>
                        <select class="input w-40" name="role" form="user-{{ $user->id }}" @disabled($user->is(auth()->user()))>
                            @foreach ($roles as $role)
                                <option value="{{ $role->value }}" @selected($user->role === $role)>{{ $role->label() }}</option>
                            @endforeach
                        </select>
                    </td>
                    <td>
                        <select class="input w-32" name="is_active" form="user-{{ $user->id }}" @disabled($user->is(auth()->user()))>
                            <option value="1" @selected($user->is_active)>Active</option>
                            <option value="0" @selected(! $user->is_active)>{{ $user->isRejected() ? 'Rejected' : 'Disabled' }}</option>
                        </select>
                    </td>
                    <td class="text-right whitespace-nowrap">
                        @unless ($user->is(auth()->user()))
                            <button class="btn btn-secondary" form="user-{{ $user->id }}">Save</button>
                        @endunless
                        @if (\App\Support\ViewAs::canView(auth()->user(), $user))
                            <form method="POST" action="{{ route('view-as.start', $user) }}" class="inline">@csrf
                                <button class="btn btn-secondary" title="See the app exactly as {{ $user->name }} does, read-only">View as</button>
                            </form>
                        @endif
                        @if ($user->is_active && ! $user->is(auth()->user()))
                            <form method="POST" action="{{ route('users.reset-link', $user) }}" class="inline">@csrf
                                <button class="btn btn-secondary" title="Make a one-time password reset link to send them yourself">Reset link</button>
                            </form>
                        @endif
                    </td>
                </tr>
            @endforeach
            </tbody>
        </table>
    </div>

    <div class="card overflow-hidden">
        <div class="card-header"><h2 class="card-title">Invitations</h2></div>
        <table class="table">
            <thead><tr><th>Email</th><th>Role</th><th>Invited by</th><th>Expires</th><th>Status</th><th></th></tr></thead>
            <tbody>
            @forelse ($invitations as $invitation)
                <tr>
                    <td class="font-medium text-slate-900">{{ $invitation->email }}</td>
                    <td>{{ $invitation->role->label() }}</td>
                    <td>{{ $invitation->inviter?->name }}</td>
                    <td class="whitespace-nowrap">@dubai($invitation->expires_at)</td>
                    <td>
                        <span @class(['badge',
                            'bg-amber-100 text-amber-800' => $invitation->status() === 'pending',
                            'bg-emerald-100 text-emerald-800' => $invitation->status() === 'accepted',
                            'bg-slate-100 text-slate-600' => in_array($invitation->status(), ['revoked', 'expired']),
                        ])>{{ ucfirst($invitation->status()) }}</span>
                    </td>
                    <td class="text-right">
                        @if ($invitation->status() === 'pending')
                            <form method="POST" action="{{ route('invitations.destroy', $invitation) }}">@csrf @method('DELETE')
                                <button class="btn btn-danger">Revoke</button>
                            </form>
                        @endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="6" class="text-slate-500">No invitations yet.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
</x-layouts.app>
