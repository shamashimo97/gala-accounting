<?php

namespace App\Http\Middleware;

use App\Support\ViewAs;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** When gala.require_two_factor is on, anyone who can write must have confirmed 2FA before using the system. */
class EnsureTwoFactorEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        // While viewing as someone, the real (super admin) user already passed this check.
        if (! ViewAs::active() && $request->user()?->mustSetUpTwoFactor()) {
            return redirect()->route('security')->with('warning', 'Two-factor authentication is required for your role. Set it up to continue.');
        }

        return $next($request);
    }
}
