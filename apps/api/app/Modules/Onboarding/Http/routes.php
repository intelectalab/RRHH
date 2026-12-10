<?php

use App\Modules\Onboarding\Http\Controllers\OnboardingProcessController;
use App\Modules\Onboarding\Http\Controllers\OnboardingTemplateController;
use App\Modules\Onboarding\Http\Controllers\ProbationReviewController;
use App\Modules\Onboarding\Http\Controllers\PublicPreboardingController;
use Illuminate\Support\Facades\Route;

Route::prefix('api/v1')->middleware(['api', 'auth:ayni'])->group(function (): void {
    // ONB-3 · Plantillas de onboarding versionadas; publicar, retirar y versión nueva son acciones.
    Route::get('/onboarding-templates', [OnboardingTemplateController::class, 'index'])->middleware('permission:onboarding.templates.view');
    Route::post('/onboarding-templates', [OnboardingTemplateController::class, 'store'])->middleware('permission:onboarding.templates.create');
    Route::get('/onboarding-templates/{id}', [OnboardingTemplateController::class, 'show'])->middleware('permission:onboarding.templates.view');
    Route::patch('/onboarding-templates/{id}', [OnboardingTemplateController::class, 'update'])->middleware('permission:onboarding.templates.update');
    Route::post('/onboarding-templates/{id}/publish', [OnboardingTemplateController::class, 'publish'])->middleware('permission:onboarding.templates.publish');
    Route::post('/onboarding-templates/{id}/retire', [OnboardingTemplateController::class, 'retire'])->middleware('permission:onboarding.templates.retire');
    Route::post('/onboarding-templates/{id}/new-version', [OnboardingTemplateController::class, 'newVersion'])->middleware('permission:onboarding.templates.create');
    Route::post('/onboarding-templates/{id}/preview', [OnboardingTemplateController::class, 'preview'])->middleware('permission:onboarding.templates.view');

    // ONB-1 · ONB-2 · ONB-4 · Procesos de pre-ingreso y onboarding (ME-08).
    Route::get('/onboarding-processes', [OnboardingProcessController::class, 'index'])->middleware('permission:onboarding.processes.view');
    Route::post('/onboarding-processes', [OnboardingProcessController::class, 'store'])->middleware('permission:onboarding.processes.create');
    Route::get('/onboarding-processes/{id}', [OnboardingProcessController::class, 'show'])->middleware('permission:onboarding.processes.view');
    Route::post('/onboarding-processes/{id}/pause', [OnboardingProcessController::class, 'pause'])->middleware('permission:onboarding.processes.create');
    Route::post('/onboarding-processes/{id}/resume', [OnboardingProcessController::class, 'resume'])->middleware('permission:onboarding.processes.create');
    Route::post('/onboarding-processes/{id}/complete', [OnboardingProcessController::class, 'complete'])->middleware('permission:onboarding.processes.complete');
    Route::post('/onboarding-processes/{id}/cancel', [OnboardingProcessController::class, 'cancel'])->middleware('permission:onboarding.processes.cancel');
    Route::post('/onboarding-processes/{id}/tasks/{task_id}/complete', [OnboardingProcessController::class, 'completeTask'])->middleware('permission:onboarding.processes.complete_task');
    Route::post('/onboarding-processes/{id}/tasks/{task_id}/skip', [OnboardingProcessController::class, 'skipTask'])->middleware('permission:onboarding.processes.complete');
    Route::post('/onboarding-processes/{id}/resend-invitation', [OnboardingProcessController::class, 'resendInvitation'])->middleware('permission:onboarding.processes.create');
    Route::get('/onboarding-processes/{id}/preboarding', [OnboardingProcessController::class, 'preboarding'])->middleware('permission:onboarding.processes.review_preboarding');
    Route::post('/onboarding-processes/{id}/preboarding/review', [OnboardingProcessController::class, 'review'])->middleware('permission:onboarding.processes.review_preboarding');
    Route::post('/onboarding-processes/{id}/preboarding/documents/{document_id}/review', [OnboardingProcessController::class, 'reviewDocument'])->middleware('permission:onboarding.processes.review_preboarding');
    Route::get('/onboarding-processes/{id}/preboarding/documents/{document_id}/file', [OnboardingProcessController::class, 'documentFile'])->middleware('permission:onboarding.processes.review_preboarding');
    Route::post('/onboarding-processes/{id}/confirm-hire', [OnboardingProcessController::class, 'confirmHire'])->middleware('permission:onboarding.processes.start');

    // ONB-5 · Tablero, hitos de seguimiento (30, 60 y 90 días) y el avance propio del nuevo colaborador.
    Route::get('/onboarding-dashboard', [OnboardingProcessController::class, 'dashboard'])->middleware('permission:onboarding.processes.view');
    Route::post('/onboarding-processes/{id}/checkpoints/{checkpoint_id}/hold', [OnboardingProcessController::class, 'holdCheckpoint'])->middleware('permission:onboarding.processes.complete_task');
    Route::get('/me/onboarding', [OnboardingProcessController::class, 'mine'])->middleware('permission:onboarding.processes.complete_task');

    // ONB-6 · Evaluación del periodo de prueba: el jefe evalúa y recomienda; RRHH decide (con autor) o cancela.
    Route::get('/probation-reviews', [ProbationReviewController::class, 'index'])->middleware('permission:onboarding.processes.complete_task');
    Route::get('/probation-reviews/{id}', [ProbationReviewController::class, 'show'])->middleware('permission:onboarding.processes.complete_task');
    Route::post('/probation-reviews/{id}/submit', [ProbationReviewController::class, 'submit'])->middleware('permission:onboarding.processes.complete_task');
    Route::post('/probation-reviews/{id}/decide', [ProbationReviewController::class, 'decide'])->middleware('permission:onboarding.processes.complete');
    Route::post('/probation-reviews/{id}/cancel', [ProbationReviewController::class, 'cancel'])->middleware('permission:onboarding.processes.complete');
});

// ONB-1 · Portal de pre-ingreso: sin sesión de usuario; enlace personal y organización por el host. La sesión
// temporal del expediente viaja en X-Preboarding-Session. Límite de frecuencia por dirección.
Route::prefix('api/v1')->middleware(['api', 'throttle:30,1'])->group(function (): void {
    Route::get('/preboarding/{token}', [PublicPreboardingController::class, 'show']);
    Route::post('/preboarding/{token}/verification-code', [PublicPreboardingController::class, 'requestCode']);
    Route::post('/preboarding/{token}/session', [PublicPreboardingController::class, 'openSession']);
    Route::get('/preboarding/{token}/form', [PublicPreboardingController::class, 'form']);
    Route::put('/preboarding/{token}/form', [PublicPreboardingController::class, 'save']);
    Route::post('/preboarding/{token}/documents/{code}', [PublicPreboardingController::class, 'upload']);
    Route::post('/preboarding/{token}/submit', [PublicPreboardingController::class, 'submit']);
});
