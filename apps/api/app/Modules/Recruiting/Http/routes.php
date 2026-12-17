<?php

use App\Modules\Recruiting\Http\Controllers\ExternalAssessmentController;
use App\Modules\Recruiting\Http\Controllers\JobRequisitionController;
use App\Modules\Recruiting\Http\Controllers\MyRecruitingController;
use App\Modules\Recruiting\Http\Controllers\PublicCareersController;
use App\Modules\Recruiting\Http\Controllers\RecruitingController;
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

    // ATS-5 · Plantillas de proceso, tablero y acciones sobre la postulación (ME-06).
    Route::get('/recruitment-pipelines', [RecruitingController::class, 'pipelines'])->middleware('permission:recruiting.requisitions.view');
    Route::post('/recruitment-pipelines', [RecruitingController::class, 'storePipeline'])->middleware('permission:recruiting.requisitions.create');
    Route::get('/recruitment-pipelines/{id}', [RecruitingController::class, 'showPipeline'])->middleware('permission:recruiting.requisitions.view');
    Route::patch('/recruitment-pipelines/{id}', [RecruitingController::class, 'updatePipeline'])->middleware('permission:recruiting.requisitions.update');
    Route::get('/job-requisitions/{id}/board', [RecruitingController::class, 'board'])->middleware('permission:recruiting.applications.view');
    Route::get('/recruiting-rejection-reasons', [RecruitingController::class, 'rejectionReasons'])->middleware('permission:recruiting.applications.view');
    Route::get('/applications', [RecruitingController::class, 'applications'])->middleware('permission:recruiting.applications.view');
    Route::post('/applications', [RecruitingController::class, 'storeApplication'])->middleware('permission:recruiting.applications.create');
    Route::get('/applications/{id}', [RecruitingController::class, 'showApplication'])->middleware('permission:recruiting.applications.view');
    Route::post('/applications/{id}/start-review', [RecruitingController::class, 'startReview'])->middleware('permission:recruiting.applications.move_stage');
    Route::post('/applications/{id}/move-stage', [RecruitingController::class, 'moveStage'])->middleware('permission:recruiting.applications.move_stage');
    Route::post('/applications/{id}/reject', [RecruitingController::class, 'reject'])->middleware('permission:recruiting.applications.reject');
    Route::post('/applications/{id}/withdraw', [RecruitingController::class, 'withdraw'])->middleware('permission:recruiting.applications.withdraw');

    // ATS-6 · Ficha del candidato.
    Route::get('/candidates', [RecruitingController::class, 'candidates'])->middleware('permission:recruiting.candidates.view');
    Route::post('/candidates', [RecruitingController::class, 'storeCandidate'])->middleware('permission:recruiting.candidates.create');
    Route::get('/candidates/{id}', [RecruitingController::class, 'showCandidate'])->middleware('permission:recruiting.candidates.view');
    Route::patch('/candidates/{id}', [RecruitingController::class, 'updateCandidate'])->middleware('permission:recruiting.candidates.update');
    Route::post('/candidates/{id}/notes', [RecruitingController::class, 'addNote'])->middleware('permission:recruiting.candidates.view');
    // INT-7 · Evaluaciones externas y verificaciones de antecedentes (proveedor por conector, resultado en la ficha).
    Route::get('/candidates/{id}/external-assessments', [ExternalAssessmentController::class, 'index'])->middleware('permission:integrations.assessments.view');
    Route::post('/candidates/{id}/external-assessments', [ExternalAssessmentController::class, 'store'])->middleware('permission:integrations.assessments.request');
    Route::post('/candidates/{id}/anonymize', [RecruitingController::class, 'anonymize'])->middleware('permission:recruiting.candidates.anonymize');

    // ATS-7 · Base de talento.
    Route::get('/talent-search', [RecruitingController::class, 'talentSearch'])->middleware('permission:recruiting.talent_pools.view');
    Route::get('/talent-pools', [RecruitingController::class, 'pools'])->middleware('permission:recruiting.talent_pools.view');
    Route::post('/talent-pools', [RecruitingController::class, 'storePool'])->middleware('permission:recruiting.talent_pools.create');
    Route::get('/talent-pools/{id}', [RecruitingController::class, 'showPool'])->middleware('permission:recruiting.talent_pools.view');
    Route::patch('/talent-pools/{id}', [RecruitingController::class, 'updatePool'])->middleware('permission:recruiting.talent_pools.update');
    Route::delete('/talent-pools/{id}', [RecruitingController::class, 'deletePool'])->middleware('permission:recruiting.talent_pools.delete');
    Route::post('/talent-pools/{id}/members', [RecruitingController::class, 'addPoolMembers'])->middleware('permission:recruiting.talent_pools.update');
    Route::delete('/talent-pools/{id}/members/{candidate_id}', [RecruitingController::class, 'removePoolMember'])->middleware('permission:recruiting.talent_pools.update');

    // ATS-9 · Costos e indicadores.
    Route::get('/job-requisitions/{id}/costs', [RecruitingController::class, 'costs'])->middleware('permission:recruiting.requisitions.view');
    Route::post('/job-requisitions/{id}/costs', [RecruitingController::class, 'addCost'])->middleware('permission:recruiting.requisitions.update');
    Route::get('/recruiting-metrics', [RecruitingController::class, 'metrics'])->middleware('permission:recruiting.requisitions.view');

    // ATS-8 · Vacantes internas y referidos desde el portal del colaborador.
    Route::get('/me/internal-jobs', [MyRecruitingController::class, 'jobs'])->middleware('permission:recruiting.referrals.create');
    Route::post('/me/internal-jobs/{requisition_id}/apply', [MyRecruitingController::class, 'apply'])->middleware('permission:recruiting.referrals.create');
    Route::get('/me/referrals', [MyRecruitingController::class, 'referrals'])->middleware('permission:recruiting.referrals.create');
    Route::post('/me/referrals', [MyRecruitingController::class, 'refer'])->middleware('permission:recruiting.referrals.create');
});

// ATS-3 · ATS-4 · Portal público de empleos, postulación y seguimiento (sin sesión): la organización sale del host.
Route::prefix('api/v1/public')->middleware(['api', 'throttle:120,1'])->group(function (): void {
    Route::get('/careers', [PublicCareersController::class, 'index']);
    Route::get('/careers/jobs/{slug}', [PublicCareersController::class, 'show']);
    Route::get('/careers/applications/{token}', [PublicCareersController::class, 'tracking']);
});
// Protección contra envíos automáticos: límite estricto por IP en lo que escribe.
Route::prefix('api/v1/public')->middleware(['api', 'throttle:20,1'])->group(function (): void {
    Route::post('/careers/jobs/{slug}/applications', [PublicCareersController::class, 'apply']);
    Route::post('/careers/applications/{token}/withdraw', [PublicCareersController::class, 'withdraw']);
});
