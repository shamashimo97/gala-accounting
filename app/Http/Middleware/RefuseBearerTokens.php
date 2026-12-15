<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The screens are for people signed in with a password and 2FA. A request to any screen route that
 * carries a bearer token (an MCP token) is refused outright, so a token can never reach an action the
 * MCP does not offer, such as unlocking a period.
 */
class RefuseBearerTokens
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->bearerToken() !== null) {
            abort(403, 'API tokens work only on the MCP endpoint.');
        }

        return $next($request);
    }
}
