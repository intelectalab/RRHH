<?php

use App\Modules\Integrations\Http\Controllers\CalendarLinkController as Cal;
use App\Modules\Integrations\Http\Controllers\IntegrationController as I;
use Illuminate\Support\Facades\Route;

Route::prefix('api/v1')->middleware(['api', 'auth:ayni'])->group(function (): void {
    // INT-1 · Catálogo e integraciones instaladas; activar, pausar, probar, sincronizar y desconectar son acciones (regla 3).
    Route::get('/integration-connectors', [I::class, 'catalog'])->middleware('permission:integrations.connections.view');
    Route::get('/integrations/health', [I::class, 'health'])->middleware('permission:integrations.connections.view');
    Route::get('/integrations', [I::class, 'index'])->middleware('permission:integrations.connections.view');
    Route::post('/integrations', [I::class, 'store'])->middleware('permission:integrations.connections.create');
    Route::get('/integrations/{id}', [I::class, 'show'])->middleware('permission:integrations.connections.view');
    Route::patch('/integrations/{id}', [I::class, 'update'])->middleware('permission:integrations.connections.update');
    Route::post('/integrations/{id}/test', [I::class, 'test'])->middleware('permission:integrations.connections.test');
    Route::post('/integrations/{id}/activate', [I::class, 'activate'])->middleware('permission:integrations.connections.activate');
    Route::post('/integrations/{id}/pause', [I::class, 'pause'])->middleware('permission:integrations.connections.pause');
    Route::post('/integrations/{id}/sync', [I::class, 'sync'])->middleware('permission:integrations.connections.sync');
    Route::post('/integrations/{id}/disconnect', [I::class, 'disconnect'])->middleware('permission:integrations.connections.disconnect');
    Route::get('/integrations/{id}/sync-runs', [I::class, 'runs'])->middleware('permission:integrations.connections.view');
    // INT-4 · Relojes vinculados y su estado.
    Route::get('/integrations/{id}/devices', [I::class, 'devices'])->middleware('permission:integrations.connections.view');

    // INT-6 · Calendario propio (cada usuario el suyo).
    Route::get('/me/calendar-links', [Cal::class, 'index']);
    Route::post('/me/calendar-links', [Cal::class, 'store']);
    Route::post('/me/calendar-links/{id}/revoke', [Cal::class, 'revoke']);
});
