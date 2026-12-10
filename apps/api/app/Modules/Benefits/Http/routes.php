<?php

use App\Modules\Benefits\Http\Controllers\BenefitController;
use App\Modules\Benefits\Http\Controllers\EnrollmentController;
use Illuminate\Support\Facades\Route;

Route::prefix('api/v1')->middleware(['api', 'auth:ayni'])->group(function (): void {
    // BNF-1 · BNF-2 · Catálogo de beneficios con planes y reglas de elegibilidad; archivar y restaurar son acciones (regla 3).
    Route::get('/benefits', [BenefitController::class, 'index'])->middleware('permission:benefits.benefits.view');
    Route::post('/benefits', [BenefitController::class, 'store'])->middleware('permission:benefits.benefits.create');
    Route::get('/benefits/{id}', [BenefitController::class, 'show'])->middleware('permission:benefits.benefits.view');
    Route::patch('/benefits/{id}', [BenefitController::class, 'update'])->middleware('permission:benefits.benefits.update');
    Route::post('/benefits/{id}/archive', [BenefitController::class, 'archive'])->middleware('permission:benefits.benefits.archive');
    Route::post('/benefits/{id}/restore', [BenefitController::class, 'restore'])->middleware('permission:benefits.benefits.archive');

    // BNF-3 · RN-BNF-03 · Ventanas de inscripción.
    Route::get('/benefit-enrollment-windows', [BenefitController::class, 'windows'])->middleware('permission:benefits.benefits.view');
    Route::post('/benefit-enrollment-windows', [BenefitController::class, 'storeWindow'])->middleware('permission:benefits.benefits.create');
    Route::get('/benefit-enrollment-windows/{id}', [BenefitController::class, 'showWindow'])->middleware('permission:benefits.benefits.view');
    Route::patch('/benefit-enrollment-windows/{id}', [BenefitController::class, 'updateWindow'])->middleware('permission:benefits.benefits.update');
    Route::post('/benefit-enrollment-windows/{id}/archive', [BenefitController::class, 'archiveWindow'])->middleware('permission:benefits.benefits.archive');

    // BNF-5 · Costo de beneficios por unidad.
    Route::get('/benefit-costs', [BenefitController::class, 'costByUnit'])->middleware('permission:benefits.benefits.cost.view');

    // BNF-3 · Inscripciones: aprobar, rechazar y terminar son acciones (regla 3).
    Route::get('/benefit-enrollments', [EnrollmentController::class, 'index'])->middleware('permission:benefits.enrollments.view');
    Route::post('/benefit-enrollments', [EnrollmentController::class, 'store'])->middleware('permission:benefits.enrollments.create');
    Route::get('/benefit-enrollments/{id}', [EnrollmentController::class, 'show'])->middleware('permission:benefits.enrollments.view');
    Route::post('/benefit-enrollments/{id}/approve', [EnrollmentController::class, 'approve'])->middleware('permission:benefits.enrollments.approve');
    Route::post('/benefit-enrollments/{id}/reject', [EnrollmentController::class, 'reject'])->middleware('permission:benefits.enrollments.reject');
    Route::post('/benefit-enrollments/{id}/end', [EnrollmentController::class, 'end'])->middleware('permission:benefits.enrollments.end');

    // BNF-2 · BNF-4 · Elegibilidad y beneficios de un colaborador (ficha) y Mis beneficios (portal).
    Route::get('/employments/{employment_id}/benefit-eligibility', [EnrollmentController::class, 'eligibility'])->middleware('permission:benefits.benefits.view');
    Route::get('/employments/{employment_id}/benefits', [EnrollmentController::class, 'ofEmployment'])->middleware('permission:benefits.enrollments.view');
    Route::get('/me/benefits', [EnrollmentController::class, 'mine'])->middleware('permission:benefits.enrollments.view');
    Route::post('/me/benefit-enrollments', [EnrollmentController::class, 'requestMine'])->middleware('permission:benefits.enrollments.create');
    Route::post('/me/benefit-enrollments/{id}/cancel', [EnrollmentController::class, 'cancelMine'])->middleware('permission:benefits.enrollments.create');
});
