<?php

use App\Modules\Recruiting\Http\Controllers\InterviewController;
use App\Modules\Recruiting\Http\Controllers\JobOfferController;
use App\Modules\Recruiting\Http\Controllers\PublicCandidateLinkController;
use App\Modules\Recruiting\Http\Controllers\ScorecardTemplateController;
use Illuminate\Support\Facades\Route;

Route::prefix('api/v1')->middleware(['api', 'auth:ayni'])->group(function (): void {
    // ENT-1 · Agenda de entrevistas.
    Route::get('/interviewers', [InterviewController::class, 'interviewers'])->middleware('permission:recruiting.interviews.create');
    Route::get('/interviews', [InterviewController::class, 'index'])->middleware('permission:recruiting.interviews.view');
    Route::post('/interviews', [InterviewController::class, 'store'])->middleware('permission:recruiting.interviews.create');
    Route::get('/interviews/{id}', [InterviewController::class, 'show'])->middleware('permission:recruiting.interviews.view');
    Route::patch('/interviews/{id}', [InterviewController::class, 'update'])->middleware('permission:recruiting.interviews.update');
    Route::post('/interviews/{id}/complete', [InterviewController::class, 'complete'])->middleware('permission:recruiting.interviews.complete');
    Route::post('/interviews/{id}/no-show', [InterviewController::class, 'noShow'])->middleware('permission:recruiting.interviews.complete');
    Route::post('/interviews/{id}/cancel', [InterviewController::class, 'cancel'])->middleware('permission:recruiting.interviews.cancel');
    // ENT-3 · Evaluación y consolidación.
    Route::get('/interviews/{id}/consolidation', [InterviewController::class, 'consolidation'])->middleware('permission:recruiting.interviews.view');
    Route::get('/scorecards', [InterviewController::class, 'scorecards'])->middleware('permission:recruiting.scorecards.view');
    Route::post('/scorecards', [InterviewController::class, 'submitScorecard'])->middleware('permission:recruiting.scorecards.create');
    Route::get('/scorecards/{id}', [InterviewController::class, 'scorecard'])->middleware('permission:recruiting.scorecards.view');
    // ENT-2 · Guías y formularios de entrevista; formulario por etapa de la vacante.
    Route::get('/scorecard-templates', [ScorecardTemplateController::class, 'index'])->middleware('permission:recruiting.scorecard_templates.view');
    Route::post('/scorecard-templates', [ScorecardTemplateController::class, 'store'])->middleware('permission:recruiting.scorecard_templates.create');
    Route::get('/scorecard-templates/{id}', [ScorecardTemplateController::class, 'show'])->middleware('permission:recruiting.scorecard_templates.view');
    Route::patch('/scorecard-templates/{id}', [ScorecardTemplateController::class, 'update'])->middleware('permission:recruiting.scorecard_templates.update');
    Route::post('/scorecard-templates/{id}/publish', [ScorecardTemplateController::class, 'publish'])->middleware('permission:recruiting.scorecard_templates.update');
    Route::post('/scorecard-templates/{id}/retire', [ScorecardTemplateController::class, 'retire'])->middleware('permission:recruiting.scorecard_templates.update');
    Route::post('/scorecard-templates/{id}/new-version', [ScorecardTemplateController::class, 'newVersion'])->middleware('permission:recruiting.scorecard_templates.create');
    Route::get('/job-requisitions/{id}/scorecards', [ScorecardTemplateController::class, 'requisitionStages'])->middleware('permission:recruiting.requisitions.view');
    Route::put('/job-requisitions/{id}/scorecards', [ScorecardTemplateController::class, 'setRequisitionStages'])->middleware('permission:recruiting.requisitions.update');
    // ENT-4 · ENT-5 · ENT-6 · Ofertas (ME-07) y contratación.
    Route::get('/offer-templates', [JobOfferController::class, 'templates'])->middleware('permission:recruiting.offers.create');
    Route::get('/offers', [JobOfferController::class, 'index'])->middleware('permission:recruiting.offers.view');
    Route::post('/offers', [JobOfferController::class, 'store'])->middleware('permission:recruiting.offers.create');
    Route::get('/offers/{id}', [JobOfferController::class, 'show'])->middleware('permission:recruiting.offers.view');
    Route::patch('/offers/{id}', [JobOfferController::class, 'update'])->middleware('permission:recruiting.offers.update');
    Route::get('/offers/{id}/preview', [JobOfferController::class, 'preview'])->middleware('permission:recruiting.offers.view');
    Route::post('/offers/{id}/review', [JobOfferController::class, 'review'])->middleware('permission:recruiting.offers.create');
    Route::post('/offers/{id}/submit', [JobOfferController::class, 'submit'])->middleware('permission:recruiting.offers.submit');
    Route::post('/offers/{id}/return', [JobOfferController::class, 'return'])->middleware('permission:recruiting.offers.approve');
    Route::post('/offers/{id}/approve', [JobOfferController::class, 'approve'])->middleware('permission:recruiting.offers.approve');
    Route::post('/offers/{id}/send', [JobOfferController::class, 'send'])->middleware('permission:recruiting.offers.send');
    Route::post('/offers/{id}/withdraw', [JobOfferController::class, 'withdraw'])->middleware('permission:recruiting.offers.withdraw');
    Route::post('/offers/{id}/revise', [JobOfferController::class, 'revise'])->middleware('permission:recruiting.offers.create');
    Route::post('/offers/{id}/hire', [JobOfferController::class, 'hire'])->middleware('permission:recruiting.applications.hire');
});

// ENT-1 · ENT-5 · Enlaces del candidato (sin sesión): la organización sale del host y el enlace es de un solo uso.
Route::prefix('api/v1/public')->middleware(['api', 'throttle:30,1'])->group(function (): void {
    Route::get('/interview-invitations/{token}', [PublicCandidateLinkController::class, 'interview']);
    Route::post('/interview-invitations/{token}/confirm', [PublicCandidateLinkController::class, 'confirmInterview']);
    Route::post('/interview-invitations/{token}/reschedule-request', [PublicCandidateLinkController::class, 'requestReschedule']);
    Route::get('/offer-responses/{token}', [PublicCandidateLinkController::class, 'offer']);
    Route::post('/offer-responses/{token}/accept', [PublicCandidateLinkController::class, 'acceptOffer']);
    Route::post('/offer-responses/{token}/decline', [PublicCandidateLinkController::class, 'declineOffer']);
});
