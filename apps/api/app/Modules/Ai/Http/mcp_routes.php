<?php

use App\Modules\Ai\Http\Controllers\McpController as M;
use App\Shared\Http\Middleware\EnsureIdempotency;
use Illuminate\Support\Facades\Route;

// API-5 · Servidor MCP (JSON-RPC) y autorizaciones de asistentes del propio usuario. Sin clave de idempotencia en
// /mcp: las herramientas son de consulta.
Route::prefix('api/v1')->middleware(['api', 'auth:ayni'])->group(function (): void {
    Route::post('/mcp', [M::class, 'handle'])->middleware('permission:ai.mcp.use')->withoutMiddleware([EnsureIdempotency::class]);
    Route::get('/mcp/authorizations', [M::class, 'index'])->middleware('permission:ai.mcp.use');
    Route::post('/mcp/authorizations', [M::class, 'store'])->middleware('permission:ai.mcp.use');
    Route::post('/mcp/authorizations/{id}/revoke', [M::class, 'revoke'])->middleware('permission:ai.mcp.use');
});
