<x-layouts.app title="API tokens">
    <x-slot:subtitle>Bearer tokens for the MCP server, used by AI assistants and scripts. A token acts as its user: it can only do what both its scopes and that user's role allow.</x-slot:subtitle>

    @if (session('new_token'))
        <div class="card border-brand-500 p-5">
            <h2 class="card-title">Your new token</h2>
            <p class="mt-1 text-sm text-slate-600">Copy it now and keep it in your MCP client's settings. Only a fingerprint is stored, so it cannot be shown again.</p>
            <input class="input mt-3 w-full font-mono" readonly value="{{ session('new_token') }}" onclick="this.select()">
        </div>
    @endif

    <div class="card p-5 text-sm text-slate-600">
        <h2 class="card-title">Connecting a client</h2>
        <p class="mt-1">Server URL <code class="font-mono text-slate-900">{{ $endpoint }}</code> (Streamable HTTP). Send the token as <code class="font-mono text-slate-900">Authorization: Bearer gga_…</code>. Financial actions are two-step: the first call returns a preview and a confirm token, the second call with that token makes the change.</p>
    </div>

    <div class="card">
        <div class="card-header"><h2 class="card-title">Create a token</h2></div>
        <form method="POST" action="{{ route('api-tokens.store') }}" class="grid gap-4 p-5 md:grid-cols-2">
            @csrf
            <div>
                <label class="label" for="name">Name</label>
                <input class="input w-full" id="name" name="name" value="{{ old('name') }}" placeholder="e.g. Claude, month-end" required maxlength="100">
                @error('name')<p class="mt-1 text-sm text-red-600">{{ $message }}</p>@enderror
            </div>
            <div>
                <label class="label" for="user_id">Acts as</label>
                <select class="input w-full" id="user_id" name="user_id">
                    @foreach ($users as $u)
                        <option value="{{ $u->id }}" @selected((int) old('user_id', auth()->id()) === $u->id)>{{ $u->name }} ({{ $u->role->label() }})</option>
                    @endforeach
                </select>
            </div>
            <fieldset class="md:col-span-2">
                <legend class="label">Scopes</legend>
                <div class="grid gap-2 md:grid-cols-2">
                    @foreach ($scopes as $scope => $description)
                        <label class="flex items-start gap-2 text-sm">
                            <input type="checkbox" name="scopes[]" value="{{ $scope }}" class="mt-1" @checked(in_array($scope, old('scopes', ['read']), true))>
                            <span><span class="font-mono font-medium text-slate-900">{{ $scope }}</span><span class="block text-slate-500">{{ $description }}</span></span>
                        </label>
                    @endforeach
                </div>
                @error('scopes')<p class="mt-1 text-sm text-red-600">{{ $message }}</p>@enderror
            </fieldset>
            <div>
                <label class="label" for="ip_allowlist">IP allowlist (optional)</label>
                <input class="input w-full font-mono" id="ip_allowlist" name="ip_allowlist" value="{{ old('ip_allowlist') }}" placeholder="203.0.113.7, 10.0.0.0/8">
                @error('ip_allowlist')<p class="mt-1 text-sm text-red-600">{{ $message }}</p>@enderror
            </div>
            <div>
                <label class="label" for="expires_on">Expires on (optional)</label>
                <input class="input" id="expires_on" type="date" name="expires_on" value="{{ old('expires_on') }}">
                @error('expires_on')<p class="mt-1 text-sm text-red-600">{{ $message }}</p>@enderror
            </div>
            <div class="md:col-span-2"><button class="btn btn-primary">Create token</button></div>
        </form>
    </div>

    <div class="card overflow-x-auto">
        <div class="card-header"><h2 class="card-title">Tokens</h2></div>
        <table class="table">
            <thead><tr><th>Name</th><th>Acts as</th><th>Scopes</th><th>IPs</th><th>Expires</th><th>Last used</th><th>Status</th><th></th></tr></thead>
            <tbody>
            @forelse ($tokens as $token)
                <tr>
                    <td class="font-medium text-slate-900">{{ $token->name }}<div class="font-mono text-xs text-slate-500">{{ $token->token_prefix }}…</div></td>
                    <td>{{ $token->user?->name }}</td>
                    <td class="font-mono text-xs">{{ implode(', ', $token->scopes ?? []) }}</td>
                    <td class="font-mono text-xs">{{ $token->ip_allowlist ? implode(', ', $token->ip_allowlist) : 'Any' }}</td>
                    <td class="whitespace-nowrap">{{ $token->expires_at ? \App\Support\Dubai::format($token->expires_at, 'd M Y') : 'Never' }}</td>
                    <td class="whitespace-nowrap">{{ $token->last_used_at ? \App\Support\Dubai::format($token->last_used_at) : 'Never' }}<div class="text-xs text-slate-500">{{ $token->last_used_ip }}</div></td>
                    <td>
                        @if ($token->revoked_at)
                            <span class="badge bg-red-50 text-red-700">Revoked</span>
                        @elseif (! $token->isUsable())
                            <span class="badge bg-slate-100 text-slate-600">Expired</span>
                        @else
                            <span class="badge bg-emerald-50 text-emerald-700">Active</span>
                        @endif
                    </td>
                    <td class="text-right">
                        @unless ($token->revoked_at)
                            <form method="POST" action="{{ route('api-tokens.revoke', $token) }}" onsubmit="return confirm('Revoke this token? Clients using it stop working immediately.')">
                                @csrf
                                <button class="btn btn-danger">Revoke</button>
                            </form>
                        @endunless
                    </td>
                </tr>
            @empty
                <tr><td colspan="8" class="text-slate-500">No tokens yet.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
</x-layouts.app>
