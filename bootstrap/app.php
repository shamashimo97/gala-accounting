<?php

use App\Exceptions\PeriodLockedException;
use App\Http\Middleware\ApplyViewAs;
use App\Http\Middleware\EnsureTwoFactorEnabled;
use App\Http\Middleware\EnsureUserIsActive;
use App\Http\Middleware\RefuseBearerTokens;
use App\Http\Middleware\SetUiAuditSource;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function () {
            Route::middleware('api')->group(base_path('routes/mcp.php'));
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->web(prepend: [RefuseBearerTokens::class], append: [SetUiAuditSource::class]);
        $middleware->alias([
            'active' => EnsureUserIsActive::class,
            '2fa.enforced' => EnsureTwoFactorEnabled::class,
            'view-as' => ApplyViewAs::class,
        ]);
        $middleware->redirectUsersTo('/');
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // A posting into a locked period goes back to the form with the reason, not to an error page.
        $exceptions->render(fn (PeriodLockedException $e, Request $request) => $request->expectsJson()
            ? response()->json(['message' => $e->getMessage()], 422)
            : back()->withInput()->withErrors(['period' => $e->getMessage()]));

        // Forgot password while mail is down: say so on the form instead of a server error page.
        $exceptions->render(fn (TransportExceptionInterface $e, Request $request) => $request->routeIs('password.email') && ! $request->expectsJson()
            ? back()->withInput()->withErrors(['email' => 'The reset email could not be sent right now. Ask the owner for a reset link from the Users page.'])
            : null);

        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
