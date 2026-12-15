<?php

namespace App\Http\Controllers;

use App\Models\ApiToken;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Settings → API tokens: bearer tokens for the MCP server. Owner only. Deliberately not exposed through
 * the MCP itself (an AI must not be able to mint or widen its own access).
 */
class ApiTokenController extends Controller
{
    public function index(): View
    {
        return view('api-tokens.index', [
            'tokens' => ApiToken::with(['user', 'createdBy'])->latest('id')->get(),
            'users' => User::orderBy('name')->get(['id', 'name', 'role']),
            'scopes' => ApiToken::SCOPES,
            'endpoint' => url('/mcp'),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'user_id' => ['required', 'integer', Rule::exists('users', 'id')],
            'scopes' => ['required', 'array', 'min:1'],
            'scopes.*' => [Rule::in(array_keys(ApiToken::SCOPES))],
            'ip_allowlist' => ['nullable', 'string', 'max:1000'],
            'expires_on' => ['nullable', 'date_format:Y-m-d', 'after:today'],
        ]);

        $ips = array_values(array_filter(array_map('trim', preg_split('/[\s,]+/', (string) ($data['ip_allowlist'] ?? '')))));
        foreach ($ips as $ip) {
            [$address] = explode('/', $ip, 2);
            if (filter_var($address, FILTER_VALIDATE_IP) === false) {
                return back()->withInput()->withErrors(['ip_allowlist' => "\"{$ip}\" is not an IP address or CIDR range."]);
            }
        }

        $expires = isset($data['expires_on'])
            ? CarbonImmutable::parse($data['expires_on'], config('gala.timezone'))->endOfDay()->utc()
            : null;

        [$token, $plain] = ApiToken::issue(User::findOrFail($data['user_id']), $data['name'], $data['scopes'], $ips, $expires, $request->user());

        return redirect()->route('api-tokens.index')
            ->with('status', "Token \"{$token->name}\" created. Copy it now: it will not be shown again.")
            ->with('new_token', $plain);
    }

    public function revoke(Request $request, ApiToken $apiToken): RedirectResponse
    {
        if ($apiToken->revoked_at === null) {
            // Auditable records the change (revoked_at, revoked_by).
            $apiToken->update(['revoked_at' => now(), 'revoked_by' => $request->user()->id]);
        }

        return back()->with('status', "Token \"{$apiToken->name}\" revoked.");
    }
}
