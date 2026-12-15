<?php

use App\Http\Controllers\McpController;
use App\Http\Middleware\AuthenticateMcpToken;
use Illuminate\Support\Facades\Route;

// The MCP server. No session, no cookies, no CSRF: a bearer token per request (Settings → API tokens).
Route::middleware(AuthenticateMcpToken::class)->group(function () {
    Route::post('/mcp', [McpController::class, 'handle'])->name('mcp');
    Route::get('/mcp', [McpController::class, 'stream'])->name('mcp.stream');
});

// Signed links handed out by tools. The signature (15 or 30 minutes) is the permission.
Route::middleware(['signed', 'throttle:60,1'])->group(function () {
    Route::put('/mcp/uploads/{uuid}', [McpController::class, 'upload'])->name('mcp.uploads.put')->whereUuid('uuid');
    Route::get('/mcp/downloads/{file}', [McpController::class, 'download'])->name('mcp.downloads');
});
