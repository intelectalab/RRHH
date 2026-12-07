<?php

use App\Modules\Offboarding\Http\Controllers\FormerEmployeeDocumentController;
use App\Modules\Offboarding\Http\Controllers\OffboardingProcessController;
use App\Modules\Offboarding\Http\Controllers\OffboardingTemplateController;
use Illuminate\Support\Facades\Route;

Route::prefix('api/v1')->middleware(['api', 'auth:ayni'])->group(function (): void {
    // OFF-1 a OFF-5 · Proceso de salida (ME-09): planificar, cerrar y cancelar son acciones.
    Route::get('/offboarding-processes', [OffboardingProcessController::class, 'index'])->middleware('permission:onboarding.offboardings.view');
    Route::get('/offboarding-processes/{id}', [OffboardingProcessController::class, 'show'])->middleware('permission:onboarding.offboardings.view');
    Route::patch('/offboarding-processes/{id}', [OffboardingProcessController::class, 'update'])->middleware('permission:onboarding.offboardings.update');
    Route::post('/offboarding-processes/{id}/start', [OffboardingProcessController::class, 'start'])->middleware('permission:onboarding.offboardings.start');
    Route::post('/offboarding-processes/{id}/complete', [OffboardingProcessController::class, 'complete'])->middleware('permission:onboarding.offboardings.complete');
    Route::post('/offboarding-processes/{id}/cancel', [OffboardingProcessController::class, 'cancel'])->middleware('permission:onboarding.offboardings.cancel');
    Route::post('/offboarding-processes/{id}/tasks/{task_id}/complete', [OffboardingProcessController::class, 'completeTask'])->middleware('permission:onboarding.offboardings.complete_task');
    Route::post('/offboarding-processes/{id}/tasks/{task_id}/skip', [OffboardingProcessController::class, 'skipTask'])->middleware('permission:onboarding.offboardings.update');
    Route::get('/offboarding-processes/{id}/exit-interview', [OffboardingProcessController::class, 'showInterview'])->middleware('permission:onboarding.offboardings.exit_reason.view');
    Route::put('/offboarding-processes/{id}/exit-interview', [OffboardingProcessController::class, 'saveInterview'])->middleware('permission:onboarding.offboardings.exit_reason.view');
    Route::get('/offboarding-turnover-reasons', [OffboardingProcessController::class, 'turnoverReasons'])->middleware('permission:onboarding.offboardings.view');
    Route::get('/me/offboarding-tasks', [OffboardingProcessController::class, 'myTasks'])->middleware('permission:onboarding.offboardings.complete_task');

    // OFF-2 · Plantillas de salida.
    Route::get('/offboarding-templates', [OffboardingTemplateController::class, 'index'])->middleware('permission:onboarding.templates.view');
    Route::post('/offboarding-templates', [OffboardingTemplateController::class, 'store'])->middleware('permission:onboarding.templates.create');
    Route::get('/offboarding-templates/{id}', [OffboardingTemplateController::class, 'show'])->middleware('permission:onboarding.templates.view');
    Route::patch('/offboarding-templates/{id}', [OffboardingTemplateController::class, 'update'])->middleware('permission:onboarding.templates.update');
    Route::post('/offboarding-templates/{id}/publish', [OffboardingTemplateController::class, 'publish'])->middleware('permission:onboarding.templates.publish');
    Route::post('/offboarding-templates/{id}/retire', [OffboardingTemplateController::class, 'retire'])->middleware('permission:onboarding.templates.retire');

    // OFF-4 · Portal del ex colaborador (sin permiso de rol: el ex colaborador ya no tiene roles).
    Route::get('/me/former-employee-documents', [FormerEmployeeDocumentController::class, 'index']);
    Route::get('/me/former-employee-documents/{id}/file', [FormerEmployeeDocumentController::class, 'file']);
});
