<?php

use App\Modules\Recruiting\Http\Controllers\JobRequisitionController;
use App\Modules\Recruiting\Http\Controllers\PublicCareersController;
use Illuminate\Support\Facades\Route;

Route::prefix('api/v1')->middleware(['api', 'auth:ayni'])->group(function (): void {
    // ATS-1 · ATS-2 · Vacantes ligadas a posiciones, aprobación y publicación (ME-05).
    Route::get('/job-requisitions', [JobRequisitionController::class, 'index'])->middleware('permission:recruiting.requisitions.view');
    Route::post('/job-requisitions', [JobRequisitionController::class, 'store'])->middleware('permission:recruiting.requisitions.create');
    Route::get('/job-requisitions/{id}', [JobRequisitionController::class, 'show'])->middleware('permission:recruiting.requisitions.view');
    Route::patch('/job-requisitions/{id}', [JobRequisitionController::class, 'update'])->middleware('permission:recruiting.requisitions.update');
    Route::post('/job-requisitions/{id}/submit', [JobRequisitionController::class, 'submit'])->middleware('permission:recruiting.requisitions.submit');
    Route::post('/job-requisitions/{id}/approve', [JobRequisitionController::class, 'approve'])->middleware('permission:recruiting.requisitions.approve');
    Route::post('/job-requisitions/{id}/return', [JobRequisitionController::class, 'return'])->middleware('permission:recruiting.requisitions.approve');
    Route::post('/job-requisitions/{id}/publish', [JobRequisitionController::class, 'publish'])->middleware('permission:recruiting.requisitions.publish');
    Route::post('/job-requisitions/{id}/hold', [JobRequisitionController::class, 'hold'])->middleware('permission:recruiting.requisitions.hold');
    Route::post('/job-requisitions/{id}/close', [JobRequisitionController::class, 'close'])->middleware('permission:recruiting.requisitions.close');
    Route::post('/job-requisitions/{id}/cancel', [JobRequisitionController::class, 'cancel'])->middleware('permission:recruiting.requisitions.close');
    // ATS-3 · Configuración del portal de empleos.
    Route::get('/career-site', [JobRequisitionController::class, 'careerSite'])->middleware('permission:recruiting.requisitions.view');
    Route::patch('/career-site', [JobRequisitionController::class, 'updateCareerSite'])->middleware('permission:recruiting.career_site.update');
});

// ATS-3 · Portal público de empleos (sin sesión): la organización sale del host.
Route::prefix('api/v1/public')->middleware(['api', 'throttle:120,1'])->group(function (): void {
    Route::get('/careers', [PublicCareersController::class, 'index']);
    Route::get('/careers/jobs/{slug}', [PublicCareersController::class, 'show']);
});
