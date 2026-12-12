<?php

use App\Modules\Alerts\Http\Controllers\AlertsController;
use Illuminate\Support\Facades\Route;

Route::prefix('api/v1')->middleware(['api', 'auth:ayni'])->group(function (): void {
    // ALE-1 · ALE-2 · Reglas de alerta (catálogo + propias) y evaluación a pedido.
    Route::get('/alert-rules', [AlertsController::class, 'rulesIndex'])->middleware('permission:alerts.rules.view');
    Route::post('/alert-rules', [AlertsController::class, 'rulesStore'])->middleware('permission:alerts.rules.create');
    Route::post('/alert-rules/evaluate', [AlertsController::class, 'evaluate'])->middleware('permission:alerts.rules.update');
    Route::get('/alert-rules/{id}', [AlertsController::class, 'rulesShow'])->middleware('permission:alerts.rules.view');
    Route::patch('/alert-rules/{id}', [AlertsController::class, 'rulesUpdate'])->middleware('permission:alerts.rules.update');
    Route::post('/alert-rules/{id}/pause', [AlertsController::class, 'rulesPause'])->middleware('permission:alerts.rules.pause');
    Route::post('/alert-rules/{id}/resume', [AlertsController::class, 'rulesResume'])->middleware('permission:alerts.rules.resume');
    // ALE-1 · ALE-3 · Bandeja por alcance y gestión de la alerta.
    Route::get('/alerts', [AlertsController::class, 'index'])->middleware('permission:alerts.alerts.view');
    Route::get('/alerts/{id}', [AlertsController::class, 'show'])->middleware('permission:alerts.alerts.view');
    Route::post('/alerts/{id}/assign', [AlertsController::class, 'assign'])->middleware('permission:alerts.alerts.assign');
    Route::post('/alerts/{id}/snooze', [AlertsController::class, 'snooze'])->middleware('permission:alerts.alerts.snooze');
    Route::post('/alerts/{id}/dismiss', [AlertsController::class, 'dismiss'])->middleware('permission:alerts.alerts.dismiss');
    Route::post('/alerts/{id}/resolve', [AlertsController::class, 'resolve'])->middleware('permission:alerts.alerts.resolve');
    Route::post('/alerts/{id}/feedback', [AlertsController::class, 'feedback'])->middleware('permission:alerts.alerts.view');
    // ALE-4 · Riesgo de rotación explicable (exige evaluación de impacto aprobada).
    Route::get('/analytics/turnover-risk', [AlertsController::class, 'turnoverRisk'])->middleware('permission:analytics.turnover_risk.view');
});
