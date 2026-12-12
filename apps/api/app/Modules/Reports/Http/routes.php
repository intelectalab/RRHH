<?php

use App\Modules\Reports\Http\Controllers\ExportController;
use App\Modules\Reports\Http\Controllers\GroupConsolidationController;
use App\Modules\Reports\Http\Controllers\ReportController as R;
use Illuminate\Support\Facades\Route;

// SEG-12 · Exportaciones controladas: un rol sin reports.exports.create recibe 403.
Route::prefix('api/v1')->middleware(['api', 'auth:ayni'])->group(function (): void {
    Route::get('/exports', [ExportController::class, 'index'])->middleware('permission:reports.exports.view');
    Route::post('/exports', [ExportController::class, 'store'])->middleware('permission:reports.exports.create');
    Route::get('/exports/{id}', [ExportController::class, 'show'])->middleware('permission:reports.exports.view');
    Route::get('/exports/{id}/download', [ExportController::class, 'download'])->middleware('permission:reports.exports.view');
    // PAI-4 · Consolidado del grupo con empresas en varios países, con moneda y tipos de cambio.
    Route::get('/reports/group-consolidation', [GroupConsolidationController::class, 'show'])->middleware('permission:org.legal_entities.view_consolidated');

    // RPT-1 a RPT-5 · Reportes (módulo analytics: el permiso también exige el módulo contratado).
    Route::get('/report-sources', [R::class, 'sources'])->middleware('permission:reports.reports.create');
    Route::get('/report-catalog', [R::class, 'catalog'])->middleware('permission:reports.reports.view');
    Route::post('/report-catalog/run', [R::class, 'runPredefined'])->middleware('permission:reports.reports.run');
    Route::post('/report-catalog/export', [R::class, 'exportPredefined'])->middleware('permission:reports.exports.create');
    Route::post('/report-favorites', [R::class, 'favorite'])->middleware('permission:reports.reports.view');
    Route::get('/report-runs', [R::class, 'runs'])->middleware('permission:reports.reports.view');
    Route::get('/report-runs/{id}', [R::class, 'showRun'])->middleware('permission:reports.reports.view');
    Route::post('/reports/preview', [R::class, 'preview'])->middleware('permission:reports.reports.create');
    Route::get('/reports', [R::class, 'index'])->middleware('permission:reports.reports.view');
    Route::post('/reports', [R::class, 'store'])->middleware('permission:reports.reports.create');
    Route::get('/reports/{id}', [R::class, 'show'])->middleware('permission:reports.reports.view');
    Route::patch('/reports/{id}', [R::class, 'update'])->middleware('permission:reports.reports.update');
    Route::delete('/reports/{id}', [R::class, 'destroy'])->middleware('permission:reports.reports.delete');
    Route::post('/reports/{id}/run', [R::class, 'run'])->middleware('permission:reports.reports.run');
    Route::post('/reports/{id}/export', [R::class, 'export'])->middleware('permission:reports.exports.create');
    Route::put('/reports/{id}/shares', [R::class, 'share'])->middleware('permission:reports.reports.share');
    Route::post('/reports/{id}/schedules', [R::class, 'storeSchedule'])->middleware('permission:reports.reports.schedule');
    Route::patch('/reports/{id}/schedules/{schedule_id}', [R::class, 'updateSchedule'])->middleware('permission:reports.reports.schedule');
    Route::delete('/reports/{id}/schedules/{schedule_id}', [R::class, 'destroySchedule'])->middleware('permission:reports.reports.schedule');
});
