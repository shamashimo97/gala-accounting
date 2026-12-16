<?php

namespace App\Http\Middleware;

use App\Enums\AuditSource;
use App\Models\ApiToken;
use App\Support\AuditContext;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

/**
 * Bearer-token sign-in for the MCP endpoint: the token must be live, called from an allowed IP, and
 * belong to an active user who still has two-factor set up (when 2FA is required). Every request is rate limited per token.
 */
class AuthenticateMcpToken
{
    public const PER_MINUTE = 120;

    public function handle(Request $request, Closure $next): Response
    {
        // Browsers send an Origin header; only this app's own origin may call (DNS-rebinding guard).
        $origin = $request->headers->get('Origin');
        if ($origin !== null && rtrim($origin, '/') !== rtrim((string) config('app.url'), '/')) {
            return $this->refuse(403, 'Origin not allowed.');
        }

        $plain = (string) $request->bearerToken();
        $token = $plain !== '' ? ApiToken::findByPlain($plain) : null;

        if ($token === null || ! $token->isUsable()) {
            return $this->refuse(401, 'A valid API token is required.')->header('WWW-Authenticate', 'Bearer realm="gala-accounting"');
        }

        if (! $token->allowsIp($request->ip())) {
            return $this->refuse(403, 'This token cannot be used from this IP address.');
        }

        $user = $token->user;
        if (! $user || ! $user->is_active || $user->mustSetUpTwoFactor()) {
            return $this->refuse(403, 'The token\'s user is disabled or has not set up the required two-factor authentication.');
        }

        $limiter = 'mcp:'.$token->id;
        if (RateLimiter::tooManyAttempts($limiter, self::PER_MINUTE)) {
            return $this->refuse(429, 'Too many requests. Try again in '.RateLimiter::availableIn($limiter).' seconds.');
        }
        RateLimiter::hit($limiter, 60);

        Auth::setUser($user);
        $context = app(AuditContext::class);
        $context->setSource(AuditSource::Mcp);
        $context->setToken($token->id, $token->name);
        $request->attributes->set('mcp_token', $token);

        if ($token->last_used_at === null || $token->last_used_at->lt(now()->subMinute())) {
            $token->timestamps = false;
            $token->forceFill(['last_used_at' => now(), 'last_used_ip' => $request->ip()])->saveQuietly();
        }

        return $next($request);
    }

    private function refuse(int $status, string $message): Response
    {
        return response()->json(['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => -32001, 'message' => $message]], $status);
    }
}
