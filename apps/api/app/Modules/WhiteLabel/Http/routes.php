<?php

use App\Modules\WhiteLabel\Http\Controllers\BrandingController as B;
use App\Shared\Http\Middleware\EnsureIdempotency;
use Illuminate\Support\Facades\Route;

Route::prefix('api/v1')->middleware(['api', 'auth:ayni'])->group(function (): void {
    // WLB-1 · WLB-4 · Marca de la organización (o de una empresa con ?legal_entity_id) y sus logotipos.
    Route::get('/branding', [B::class, 'show'])->middleware('permission:settings.branding.view');
    Route::put('/branding', [B::class, 'update'])->middleware('permission:settings.branding.update');
    Route::post('/branding/assets', [B::class, 'upload'])->middleware('permission:settings.branding.update');
    // WLB-2 · Dominios propios: verificar y hacer principal son acciones (regla 3).
    Route::get('/branding/domains', [B::class, 'domains'])->middleware('permission:settings.branding.view');
    Route::post('/branding/domains', [B::class, 'addDomain'])->middleware('permission:settings.branding.manage_domain');
    Route::post('/branding/domains/{id}/verify', [B::class, 'verifyDomain'])->middleware('permission:settings.branding.manage_domain');
    Route::post('/branding/domains/{id}/make-primary', [B::class, 'makePrimary'])->middleware('permission:settings.branding.manage_domain');
    Route::delete('/branding/domains/{id}', [B::class, 'removeDomain'])->middleware('permission:settings.branding.manage_domain');
});

// WLB-1 · WLB-2 · Marca pública del host (pantalla de inicio de sesión y portal), sin sesión.
Route::prefix('api/v1/public')->middleware(['api'])->withoutMiddleware([EnsureIdempotency::class])->group(function (): void {
    Route::get('/branding', [B::class, 'public']);
    Route::get('/branding/logo', [B::class, 'logo']);
});
