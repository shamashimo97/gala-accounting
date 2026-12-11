<x-layouts.app title="Users">
    <x-slot:subtitle>Accounts are created by invitation only.</x-slot:subtitle>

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
                            <option value="0" @selected(! $user->is_active)>Disabled</option>
                        </select>
                    </td>
                    <td class="text-right">
                        @unless ($user->is(auth()->user()))
                            <button class="btn btn-secondary" form="user-{{ $user->id }}">Save</button>
                        @endunless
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
