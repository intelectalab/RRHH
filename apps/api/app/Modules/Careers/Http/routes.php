<?php

use App\Modules\Careers\Http\Controllers\CareerPathController;
use App\Modules\Careers\Http\Controllers\DevelopmentPlanController;
use App\Modules\Careers\Http\Controllers\SuccessionController;
use App\Modules\Careers\Http\Controllers\TalentReviewController;
use Illuminate\Support\Facades\Route;

Route::prefix('api/v1')->middleware(['api', 'auth:ayni'])->group(function (): void {
    // CAR-1 · Planes de desarrollo: activar y completar son acciones (regla 3); el colaborador da su conformidad desde /me.
    Route::get('/development-plans', [DevelopmentPlanController::class, 'index'])->middleware('permission:careers.development_plans.view');
    Route::post('/development-plans', [DevelopmentPlanController::class, 'store'])->middleware('permission:careers.development_plans.create');
    Route::get('/development-plans/{id}', [DevelopmentPlanController::class, 'show'])->middleware('permission:careers.development_plans.view');
    Route::patch('/development-plans/{id}', [DevelopmentPlanController::class, 'update'])->middleware('permission:careers.development_plans.update');
    Route::post('/development-plans/{id}/activate', [DevelopmentPlanController::class, 'activate'])->middleware('permission:careers.development_plans.activate');
    Route::post('/development-plans/{id}/complete', [DevelopmentPlanController::class, 'complete'])->middleware('permission:careers.development_plans.complete');
    Route::post('/development-plans/{id}/cancel', [DevelopmentPlanController::class, 'cancel'])->middleware('permission:careers.development_plans.update');
    Route::post('/development-plans/{id}/actions', [DevelopmentPlanController::class, 'addAction'])->middleware('permission:careers.development_plans.update');
    Route::patch('/development-plans/{id}/actions/{action_id}', [DevelopmentPlanController::class, 'updateAction'])->middleware('permission:careers.development_plans.update');
    Route::post('/development-plans/{id}/actions/{action_id}/progress', [DevelopmentPlanController::class, 'progress'])->middleware('permission:careers.development_plans.update');
    Route::post('/development-plans/{id}/actions/{action_id}/drop', [DevelopmentPlanController::class, 'drop'])->middleware('permission:careers.development_plans.update');
    Route::get('/employments/{employment_id}/development-gaps', [DevelopmentPlanController::class, 'gaps'])->middleware('permission:careers.development_plans.view');
    Route::get('/me/development-plans', [DevelopmentPlanController::class, 'mine'])->middleware('permission:careers.development_plans.view');
    Route::post('/me/development-plans/{id}/agree', [DevelopmentPlanController::class, 'agree'])->middleware('permission:careers.development_plans.view');
    Route::post('/me/development-plan-actions/{id}/progress', [DevelopmentPlanController::class, 'myProgress'])->middleware('permission:careers.development_plans.view');

    // CAR-2 · CAR-3 · Rutas de carrera y brechas frente al siguiente paso.
    Route::get('/career-paths', [CareerPathController::class, 'index'])->middleware('permission:careers.paths.view');
    Route::post('/career-paths', [CareerPathController::class, 'store'])->middleware('permission:careers.paths.create');
    Route::get('/career-paths/{id}', [CareerPathController::class, 'show'])->middleware('permission:careers.paths.view');
    Route::patch('/career-paths/{id}', [CareerPathController::class, 'update'])->middleware('permission:careers.paths.update');
    Route::post('/career-paths/{id}/archive', [CareerPathController::class, 'archive'])->middleware('permission:careers.paths.archive');
    Route::post('/career-paths/{id}/restore', [CareerPathController::class, 'restore'])->middleware('permission:careers.paths.archive');
    Route::get('/me/career-paths', [CareerPathController::class, 'mine'])->middleware('permission:careers.paths.view');
    Route::get('/employments/{employment_id}/career-gaps', [CareerPathController::class, 'gaps'])->middleware('permission:careers.paths.view');

    // CAR-4 · CAR-5 · Sucesión (permiso reservado) y matriz de sucesión.
    Route::get('/succession-matrix', [SuccessionController::class, 'matrix'])->middleware('permission:careers.succession_plans.view');
    Route::get('/succession-plans', [SuccessionController::class, 'index'])->middleware('permission:careers.succession_plans.view');
    Route::post('/succession-plans', [SuccessionController::class, 'store'])->middleware('permission:careers.succession_plans.create');
    Route::get('/succession-plans/{id}', [SuccessionController::class, 'show'])->middleware('permission:careers.succession_plans.view');
    Route::patch('/succession-plans/{id}', [SuccessionController::class, 'update'])->middleware('permission:careers.succession_plans.update');
    Route::post('/succession-plans/{id}/archive', [SuccessionController::class, 'archive'])->middleware('permission:careers.succession_plans.archive');
    Route::post('/succession-plans/{id}/mark-reviewed', [SuccessionController::class, 'markReviewed'])->middleware('permission:careers.succession_plans.update');
    Route::post('/succession-plans/{id}/candidates', [SuccessionController::class, 'addCandidate'])->middleware('permission:careers.succession_plans.update');
    Route::patch('/succession-plans/{id}/candidates/{candidate_id}', [SuccessionController::class, 'updateCandidate'])->middleware('permission:careers.succession_plans.update');
    Route::post('/succession-plans/{id}/candidates/{candidate_id}/remove', [SuccessionController::class, 'removeCandidate'])->middleware('permission:careers.succession_plans.update');
    Route::post('/succession-plans/{id}/candidates/{candidate_id}/disclose', [SuccessionController::class, 'disclose'])->middleware('permission:careers.succession_plans.update');
    Route::get('/me/succession-nominations', [SuccessionController::class, 'nominations'])->middleware('permission:careers.development_plans.view');

    // CAR-6 · CAR-7 · Cuestionarios de potencial, sesiones de revisión de talento y matriz 9-box.
    Route::get('/potential-questionnaires', [TalentReviewController::class, 'questionnaires'])->middleware('permission:careers.talent_reviews.view');
    Route::post('/potential-questionnaires', [TalentReviewController::class, 'storeQuestionnaire'])->middleware('permission:careers.talent_reviews.create');
    Route::patch('/potential-questionnaires/{id}', [TalentReviewController::class, 'updateQuestionnaire'])->middleware('permission:careers.talent_reviews.update');
    Route::post('/potential-questionnaires/{id}/archive', [TalentReviewController::class, 'archiveQuestionnaire'])->middleware('permission:careers.talent_reviews.update');
    Route::get('/talent-reviews', [TalentReviewController::class, 'index'])->middleware('permission:careers.talent_reviews.view');
    Route::post('/talent-reviews', [TalentReviewController::class, 'store'])->middleware('permission:careers.talent_reviews.create');
    Route::get('/talent-reviews/{id}', [TalentReviewController::class, 'show'])->middleware('permission:careers.talent_reviews.view');
    Route::patch('/talent-reviews/{id}', [TalentReviewController::class, 'update'])->middleware('permission:careers.talent_reviews.update');
    Route::post('/talent-reviews/{id}/start', [TalentReviewController::class, 'start'])->middleware('permission:careers.talent_reviews.update');
    Route::post('/talent-reviews/{id}/close', [TalentReviewController::class, 'close'])->middleware('permission:careers.talent_reviews.close');
    Route::get('/talent-reviews/{id}/nine-box', [TalentReviewController::class, 'nineBox'])->middleware('permission:careers.talent_reviews.view');
    Route::post('/talent-reviews/{id}/placements', [TalentReviewController::class, 'place'])->middleware('permission:careers.talent_reviews.update');
    Route::get('/talent-reviews/{id}/placements/{employment_id}/history', [TalentReviewController::class, 'history'])->middleware('permission:careers.talent_reviews.view');
    Route::post('/talent-reviews/{id}/agreements', [TalentReviewController::class, 'addAgreement'])->middleware('permission:careers.talent_reviews.update');
});
