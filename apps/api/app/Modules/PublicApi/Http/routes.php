<?php

use App\Modules\PublicApi\Http\Controllers\ApiCallLogController as L;
use App\Modules\PublicApi\Http\Controllers\DeveloperPortalController as P;
use App\Modules\PublicApi\Http\Controllers\WebhookController as W;
use App\Shared\Http\Middleware\EnsureIdempotency;
use Illuminate\Support\Facades\Route;

Route::prefix('api/v1')->middleware(['api', 'auth:ayni'])->group(function (): void {
    // API-3 · Registro de llamadas por token.
    Route::get('/api-request-logs', [L::class, 'index'])->middleware('permission:identity.api_tokens.view');

    // API-4 · Webhooks: suscripciones, acciones, registro de entregas con reenvío y catálogo de eventos.
    Route::get('/webhook-endpoints', [W::class, 'index'])->middleware('permission:integrations.webhooks.view');
    Route::post('/webhook-endpoints', [W::class, 'store'])->middleware('permission:integrations.webhooks.create');
    Route::get('/webhook-endpoints/{id}', [W::class, 'show'])->middleware('permission:integrations.webhooks.view');
    Route::patch('/webhook-endpoints/{id}', [W::class, 'update'])->middleware('permission:integrations.webhooks.update');
    Route::delete('/webhook-endpoints/{id}', [W::class, 'destroy'])->middleware('permission:integrations.webhooks.delete');
    Route::post('/webhook-endpoints/{id}/pause', [W::class, 'pause'])->middleware('permission:integrations.webhooks.pause');
    Route::post('/webhook-endpoints/{id}/resume', [W::class, 'resume'])->middleware('permission:integrations.webhooks.resume');
    Route::post('/webhook-endpoints/{id}/rotate-secret', [W::class, 'rotateSecret'])->middleware('permission:integrations.webhooks.rotate_secret');
    Route::post('/webhook-endpoints/{id}/test', [W::class, 'test'])->middleware('permission:integrations.webhooks.test');
    Route::get('/webhook-deliveries', [W::class, 'deliveries'])->middleware('permission:integrations.webhook_deliveries.view');
    Route::get('/webhook-deliveries/{id}', [W::class, 'delivery'])->middleware('permission:integrations.webhook_deliveries.view');
    Route::post('/webhook-deliveries/{id}/retry', [W::class, 'retry'])->middleware('permission:integrations.webhook_deliveries.retry');
    Route::get('/events', [W::class, 'events'])->middleware('permission:integrations.events.view');

});

// API-2 · Portal de desarrolladores: público y sin cuenta.
Route::prefix('api/v1/public/developer')->middleware(['api'])->withoutMiddleware([EnsureIdempotency::class])->group(function (): void {
    Route::get('/openapi', [P::class, 'openapi']);
    Route::get('/reference', [P::class, 'reference']);
    Route::get('/changelog', [P::class, 'changelog']);
    Route::get('/sandbox', [P::class, 'sandbox']);
});
