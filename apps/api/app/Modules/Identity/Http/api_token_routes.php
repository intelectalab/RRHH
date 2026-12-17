<?php

use App\Modules\Identity\Http\Controllers\ApiTokenController as T;
use Illuminate\Support\Facades\Route;

// API-1 · Tokens de API: se crean con alcances y vencimiento, el secreto se ve una vez y revocar es una acción.
Route::prefix('api/v1')->middleware(['api', 'auth:ayni'])->group(function (): void {
    Route::get('/api-tokens', [T::class, 'index'])->middleware('permission:identity.api_tokens.view');
    Route::post('/api-tokens', [T::class, 'store'])->middleware('permission:identity.api_tokens.create');
    Route::get('/api-tokens/{id}', [T::class, 'show'])->middleware('permission:identity.api_tokens.view');
    Route::post('/api-tokens/{id}/revoke', [T::class, 'revoke'])->middleware('permission:identity.api_tokens.revoke');
    Route::get('/api-scopes', [T::class, 'scopes'])->middleware('permission:identity.api_tokens.create');
});
