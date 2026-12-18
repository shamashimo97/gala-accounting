<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Support\ViewAs;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/** Applies "View as" (see App\Support\ViewAs): read-only, page by page, never written to the auth session. */
class ApplyViewAs
{
    public function handle(Request $request, Closure $next): Response
    {
        $real = $request->user();
        $targetId = $request->session()->get(ViewAs::SESSION_KEY);

        if ($real === null || $targetId === null || $request->routeIs('view-as.exit')) {
            return $next($request);
        }

        $target = User::find($targetId);

        if ($target === null || ! ViewAs::canView($real, $target)) {
            $request->session()->forget(ViewAs::SESSION_KEY);

            return $next($request);
        }

        if (! in_array($request->method(), ['GET', 'HEAD'], true)) {
            return back()->with('warning', "You are viewing as {$target->name}, which is read-only. Exit View as to make changes.");
        }

        // Their two-factor setup page would show their secrets: never show it.
        if ($request->routeIs('security')) {
            return redirect()->route('dashboard')->with('warning', "The Security page is not shown while viewing as {$target->name}.");
        }

        $request->attributes->set(ViewAs::REAL_USER, $real);
        Auth::guard('web')->setUser($target);
        $request->setUserResolver(fn () => $target);

        try {
            return $next($request);
        } finally {
            // Hand the guard back to the real user so nothing after this request sees the target.
            Auth::guard('web')->setUser($real);
        }
    }
}
