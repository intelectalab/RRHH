<?php

use App\Modules\Recognitions\Http\Controllers\RecognitionController;
use Illuminate\Support\Facades\Route;

Route::prefix('api/v1')->middleware(['api', 'auth:ayni'])->group(function (): void {
    // REC-1 · Valores de la empresa e insignias; activar y desactivar son acciones (regla 3) que conservan el historial.
    Route::get('/company-values', [RecognitionController::class, 'values'])->middleware('permission:engagement.recognitions.view');
    Route::post('/company-values', [RecognitionController::class, 'storeValue'])->middleware('permission:engagement.recognitions.configure');
    Route::patch('/company-values/{id}', [RecognitionController::class, 'updateValue'])->middleware('permission:engagement.recognitions.configure');
    Route::post('/company-values/{id}/activate', [RecognitionController::class, 'activateValue'])->middleware('permission:engagement.recognitions.configure');
    Route::post('/company-values/{id}/deactivate', [RecognitionController::class, 'deactivateValue'])->middleware('permission:engagement.recognitions.configure');
    Route::get('/recognition-badges', [RecognitionController::class, 'badges'])->middleware('permission:engagement.recognitions.view');
    Route::post('/recognition-badges', [RecognitionController::class, 'storeBadge'])->middleware('permission:engagement.recognitions.configure');
    Route::patch('/recognition-badges/{id}', [RecognitionController::class, 'updateBadge'])->middleware('permission:engagement.recognitions.configure');
    Route::post('/recognition-badges/{id}/activate', [RecognitionController::class, 'activateBadge'])->middleware('permission:engagement.recognitions.configure');
    Route::post('/recognition-badges/{id}/deactivate', [RecognitionController::class, 'deactivateBadge'])->middleware('permission:engagement.recognitions.configure');

    // REC-2 · REC-3 · Reconocer, muro, reacciones, comentarios y moderación (RN-REC-01, RN-REC-03 a RN-REC-05).
    Route::get('/recognitions', [RecognitionController::class, 'index'])->middleware('permission:engagement.recognitions.view');
    Route::post('/recognitions', [RecognitionController::class, 'store'])->middleware('permission:engagement.recognitions.create');
    Route::get('/recognitions/{id}', [RecognitionController::class, 'show'])->middleware('permission:engagement.recognitions.view');
    Route::post('/recognitions/{id}/hide', [RecognitionController::class, 'hide'])->middleware('permission:engagement.recognitions.hide');
    Route::post('/recognitions/{id}/reactions', [RecognitionController::class, 'react'])->middleware('permission:engagement.recognitions.view');
    Route::delete('/recognitions/{id}/reactions/{kind}', [RecognitionController::class, 'unreact'])->middleware('permission:engagement.recognitions.view');
    Route::post('/recognitions/{id}/comments', [RecognitionController::class, 'comment'])->middleware('permission:engagement.recognitions.create');
    Route::post('/recognition-comments/{id}/hide', [RecognitionController::class, 'hideComment'])->middleware('permission:engagement.recognitions.hide');
    Route::get('/employments/{employment_id}/recognitions', [RecognitionController::class, 'ofEmployment'])->middleware('permission:engagement.recognitions.view');

    // REC-4 · Reporte por valor, unidad, emisores y receptores.
    Route::get('/recognition-report', [RecognitionController::class, 'report'])->middleware('permission:engagement.recognitions.configure');
});
