<?php

use App\Modules\Assets\Http\Controllers\AssetController;
use App\Modules\Assets\Http\Controllers\PpeController;
use Illuminate\Support\Facades\Route;

Route::prefix('api/v1')->middleware(['api', 'auth:ayni'])->group(function (): void {
    // ACT-1 · Categorías e inventario de activos.
    Route::get('/asset-categories', [AssetController::class, 'categories'])->middleware('permission:assets.assets.view');
    Route::post('/asset-categories', [AssetController::class, 'storeCategory'])->middleware('permission:assets.assets.create');
    Route::get('/asset-categories/{id}', [AssetController::class, 'showCategory'])->middleware('permission:assets.assets.view');
    Route::patch('/asset-categories/{id}', [AssetController::class, 'updateCategory'])->middleware('permission:assets.assets.update');
    Route::get('/assets', [AssetController::class, 'index'])->middleware('permission:assets.assets.view');
    Route::post('/assets', [AssetController::class, 'store'])->middleware('permission:assets.assets.create');
    Route::get('/assets/{id}', [AssetController::class, 'show'])->middleware('permission:assets.assets.view');
    Route::patch('/assets/{id}', [AssetController::class, 'update'])->middleware('permission:assets.assets.update');
    Route::get('/assets/{id}/history', [AssetController::class, 'history'])->middleware('permission:assets.assets.view');

    // ACT-2 · ME-34 · Acciones del activo (regla 3).
    Route::post('/assets/{id}/assign', [AssetController::class, 'assign'])->middleware('permission:assets.assets.assign');
    Route::post('/assets/{id}/return', [AssetController::class, 'giveBack'])->middleware('permission:assets.assets.return');
    Route::post('/assets/{id}/send-to-maintenance', [AssetController::class, 'sendToMaintenance'])->middleware('permission:assets.assets.send_to_maintenance');
    Route::post('/assets/{id}/release', [AssetController::class, 'release'])->middleware('permission:assets.assets.update');
    Route::post('/assets/{id}/report-lost', [AssetController::class, 'reportLost'])->middleware('permission:assets.assets.report_lost');
    Route::post('/assets/{id}/recover', [AssetController::class, 'recover'])->middleware('permission:assets.assets.update');
    Route::post('/assets/{id}/retire', [AssetController::class, 'retire'])->middleware('permission:assets.assets.retire');

    // ACT-2 · ACT-3 · Pestaña Activos de la ficha y Mis activos con la firma del acta.
    Route::get('/employments/{employment_id}/assets', [AssetController::class, 'ofEmployment'])->middleware('permission:assets.assets.view');
    Route::get('/me/assets', [AssetController::class, 'mine'])->middleware('permission:assets.ppe_deliveries.sign');
    Route::post('/me/asset-assignments/{id}/sign', [AssetController::class, 'sign'])->middleware('permission:assets.ppe_deliveries.sign');

    // ACT-4 · Catálogo de EPP y uniformes y kit por puesto.
    Route::get('/ppe-items', [PpeController::class, 'items'])->middleware('permission:assets.ppe_deliveries.view');
    Route::post('/ppe-items', [PpeController::class, 'storeItem'])->middleware('permission:assets.assets.create');
    Route::get('/ppe-items/{id}', [PpeController::class, 'showItem'])->middleware('permission:assets.ppe_deliveries.view');
    Route::patch('/ppe-items/{id}', [PpeController::class, 'updateItem'])->middleware('permission:assets.assets.update');
    Route::get('/ppe-requirements', [PpeController::class, 'requirements'])->middleware('permission:assets.ppe_deliveries.view');
    Route::post('/ppe-requirements', [PpeController::class, 'storeRequirement'])->middleware('permission:assets.assets.create');
    Route::patch('/ppe-requirements/{id}', [PpeController::class, 'updateRequirement'])->middleware('permission:assets.assets.update');
    Route::delete('/ppe-requirements/{id}', [PpeController::class, 'deleteRequirement'])->middleware('permission:assets.assets.update');

    // ACT-5 · Entregas firmadas y vencimientos.
    Route::get('/ppe-deliveries', [PpeController::class, 'deliveries'])->middleware('permission:assets.ppe_deliveries.view');
    Route::post('/ppe-deliveries', [PpeController::class, 'deliver'])->middleware('permission:assets.ppe_deliveries.create');
    Route::get('/ppe-deliveries/{id}', [PpeController::class, 'delivery'])->middleware('permission:assets.ppe_deliveries.view');
    Route::post('/ppe-deliveries/{id}/sign', [PpeController::class, 'sign'])->middleware('permission:assets.ppe_deliveries.sign');
    Route::get('/ppe-expiring', [PpeController::class, 'expiring'])->middleware('permission:assets.ppe_deliveries.view');
    Route::get('/me/ppe-deliveries', [PpeController::class, 'myDeliveries'])->middleware('permission:assets.ppe_deliveries.sign');

    // ACT-6 · Tallas y pedido de uniformes.
    Route::get('/uniform-orders', [PpeController::class, 'uniformOrder'])->middleware('permission:assets.ppe_deliveries.create');
    Route::get('/employments/{employment_id}/sizes', [PpeController::class, 'sizesOf'])->middleware('permission:assets.ppe_deliveries.view');
    Route::get('/me/sizes', [PpeController::class, 'mySizes'])->middleware('permission:assets.ppe_deliveries.sign');
    Route::put('/me/sizes', [PpeController::class, 'saveMySizes'])->middleware('permission:assets.ppe_deliveries.sign');
});
