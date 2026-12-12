<?php

use App\Modules\Analytics\Http\Controllers\AnalyticsController as C;
use Illuminate\Support\Facades\Route;

// ANA-1 a ANA-6 · Analítica: el permiso también exige el módulo analytics contratado (403 module_not_enabled).
Route::prefix('api/v1')->middleware(['api', 'auth:ayni'])->group(function (): void {
    Route::get('/analytics/metrics', [C::class, 'metrics'])->middleware('permission:analytics.metrics.view');
    Route::get('/analytics/executive', [C::class, 'executive'])->middleware('permission:analytics.metrics.view');
    Route::post('/analytics/query', [C::class, 'query'])->middleware('permission:analytics.metrics.view');
    Route::post('/analytics/drill-down', [C::class, 'drillDown'])->middleware('permission:analytics.metrics.drill_down');
    Route::get('/analytics/filters', [C::class, 'filters'])->middleware('permission:analytics.metrics.view');
    Route::get('/analytics/views', [C::class, 'views'])->middleware('permission:analytics.metrics.view');
    Route::post('/analytics/views', [C::class, 'storeView'])->middleware('permission:analytics.metrics.view');
    Route::delete('/analytics/views/{id}', [C::class, 'deleteView'])->middleware('permission:analytics.metrics.view');
    Route::post('/analytics/refresh', [C::class, 'refresh'])->middleware('permission:analytics.dashboards.update');
    Route::get('/analytics/load-runs', [C::class, 'loadRuns'])->middleware('permission:analytics.metrics.view');
    Route::get('/analytics/default-dashboard', [C::class, 'defaultDashboard'])->middleware('permission:analytics.dashboards.view');
    Route::get('/analytics/dashboard-templates', [C::class, 'templates'])->middleware('permission:analytics.dashboards.view');

    Route::get('/dashboards', [C::class, 'dashboards'])->middleware('permission:analytics.dashboards.view');
    Route::post('/dashboards', [C::class, 'storeDashboard'])->middleware('permission:analytics.dashboards.create');
    Route::get('/dashboards/{id}', [C::class, 'showDashboard'])->middleware('permission:analytics.dashboards.view');
    Route::patch('/dashboards/{id}', [C::class, 'updateDashboard'])->middleware('permission:analytics.dashboards.update');
    Route::delete('/dashboards/{id}', [C::class, 'deleteDashboard'])->middleware('permission:analytics.dashboards.delete');
    Route::get('/dashboards/{id}/render', [C::class, 'renderDashboard'])->middleware('permission:analytics.dashboards.view');
});
