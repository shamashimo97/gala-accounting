<?php

namespace App\Http\Middleware;

use App\Enums\AuditSource;
use App\Support\AuditContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class SetUiAuditSource
{
    public function handle(Request $request, Closure $next): Response
    {
        app(AuditContext::class)->setSource(AuditSource::Ui);

        return $next($request);
    }
}
