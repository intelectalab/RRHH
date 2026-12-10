<?php

use App\Modules\Surveys\Http\Controllers\ActionPlanController;
use App\Modules\Surveys\Http\Controllers\MySurveyController;
use App\Modules\Surveys\Http\Controllers\PublicSurveyController;
use App\Modules\Surveys\Http\Controllers\SurveyController;
use Illuminate\Support\Facades\Route;

Route::prefix('api/v1')->middleware(['api', 'auth:ayni'])->group(function (): void {
    // ENC-1 · ENC-2 · Constructor con versiones y plantillas de fábrica o propias.
    Route::get('/surveys', [SurveyController::class, 'index'])->middleware('permission:engagement.surveys.view');
    Route::post('/surveys', [SurveyController::class, 'store'])->middleware('permission:engagement.surveys.create');
    Route::get('/surveys/{id}', [SurveyController::class, 'show'])->middleware('permission:engagement.surveys.view');
    Route::patch('/surveys/{id}', [SurveyController::class, 'update'])->middleware('permission:engagement.surveys.update');
    Route::get('/surveys/{id}/preview', [SurveyController::class, 'preview'])->middleware('permission:engagement.surveys.view');
    Route::post('/surveys/{id}/new-version', [SurveyController::class, 'newVersion'])->middleware('permission:engagement.surveys.update');
    Route::get('/survey-templates', [SurveyController::class, 'templates'])->middleware('permission:engagement.surveys.view');
    Route::post('/survey-templates', [SurveyController::class, 'storeTemplate'])->middleware('permission:engagement.surveys.create');

    // ENC-3 · Ciclo de vida por acciones (regla 3), población congelada, recordatorios y códigos para enlace o kiosko.
    Route::post('/surveys/{id}/schedule', [SurveyController::class, 'schedule'])->middleware('permission:engagement.surveys.update');
    Route::post('/surveys/{id}/launch', [SurveyController::class, 'launch'])->middleware('permission:engagement.surveys.launch');
    Route::post('/surveys/{id}/close', [SurveyController::class, 'close'])->middleware('permission:engagement.surveys.close');
    Route::post('/surveys/{id}/publish', [SurveyController::class, 'publish'])->middleware('permission:engagement.surveys.update');
    Route::post('/surveys/{id}/archive', [SurveyController::class, 'archive'])->middleware('permission:engagement.surveys.update');
    Route::get('/surveys/{id}/participation', [SurveyController::class, 'participation'])->middleware('permission:engagement.surveys.view');
    Route::post('/surveys/{id}/remind', [SurveyController::class, 'remind'])->middleware('permission:engagement.surveys.launch');
    Route::get('/surveys/{id}/access-codes', [SurveyController::class, 'accessCodes'])->middleware('permission:engagement.surveys.launch');

    // ENC-4 · ENC-5 · ENC-6 · Resultados con umbral mínimo por segmento, eNPS, tendencia y mapa de calor.
    Route::get('/surveys/{id}/results', [SurveyController::class, 'results'])->middleware('permission:engagement.surveys.results');
    Route::get('/surveys/{id}/heatmap', [SurveyController::class, 'heatmap'])->middleware('permission:engagement.surveys.results');
    Route::get('/surveys/{id}/enps', [SurveyController::class, 'enps'])->middleware('permission:engagement.surveys.results');
    Route::get('/surveys/{id}/comments', [SurveyController::class, 'comments'])->middleware('permission:engagement.surveys.comments.view');
    Route::get('/enps-trend', [SurveyController::class, 'trend'])->middleware('permission:engagement.surveys.results');

    // ENC-3 · ENC-4 · Mis encuestas y respuesta única.
    Route::get('/me/surveys', [MySurveyController::class, 'index'])->middleware('permission:engagement.surveys.respond');
    Route::get('/me/surveys/{id}', [MySurveyController::class, 'show'])->middleware('permission:engagement.surveys.respond');
    Route::post('/surveys/{id}/responses', [MySurveyController::class, 'respond'])->middleware('permission:engagement.surveys.respond');

    // ENC-7 · Planes de acción con tareas y tablero por unidad.
    Route::get('/action-plans', [ActionPlanController::class, 'index'])->middleware('permission:engagement.action_plans.view');
    Route::post('/action-plans', [ActionPlanController::class, 'store'])->middleware('permission:engagement.action_plans.create');
    Route::get('/action-plans-dashboard', [ActionPlanController::class, 'dashboard'])->middleware('permission:engagement.action_plans.view');
    Route::get('/action-plans/{id}', [ActionPlanController::class, 'show'])->middleware('permission:engagement.action_plans.view');
    Route::patch('/action-plans/{id}', [ActionPlanController::class, 'update'])->middleware('permission:engagement.action_plans.update');
    Route::post('/action-plans/{id}/activate', [ActionPlanController::class, 'activate'])->middleware('permission:engagement.action_plans.update');
    Route::post('/action-plans/{id}/complete', [ActionPlanController::class, 'complete'])->middleware('permission:engagement.action_plans.complete');
    Route::post('/action-plans/{id}/cancel', [ActionPlanController::class, 'cancel'])->middleware('permission:engagement.action_plans.update');
    Route::post('/action-plans/{id}/items', [ActionPlanController::class, 'addItem'])->middleware('permission:engagement.action_plans.update');
    Route::patch('/action-plans/{id}/items/{item_id}', [ActionPlanController::class, 'updateItem'])->middleware('permission:engagement.action_plans.update');
});

// ENC-3 · Enlace y kiosko sin sesión: la organización sale del host; límite estricto por IP en lo que escribe.
Route::prefix('api/v1/public')->middleware(['api', 'throttle:60,1'])->group(function (): void {
    Route::get('/surveys/{code}', [PublicSurveyController::class, 'show']);
});
Route::prefix('api/v1/public')->middleware(['api', 'throttle:20,1'])->group(function (): void {
    Route::post('/surveys/{code}/responses', [PublicSurveyController::class, 'respond']);
});
