<?php

use App\Modules\Performance\Http\Controllers\ReviewController;
use App\Modules\Performance\Http\Controllers\ReviewCycleController;
use App\Modules\Performance\Http\Controllers\ReviewFormController;
use Illuminate\Support\Facades\Route;

Route::prefix('api/v1')->middleware(['api', 'auth:ayni'])->group(function (): void {
    // DES-2 · Escalas y formularios (versionados).
    Route::get('/rating-scales', [ReviewFormController::class, 'scales'])->middleware('permission:performance.cycles.view');
    Route::post('/rating-scales', [ReviewFormController::class, 'storeScale'])->middleware('permission:performance.review_templates.update');
    Route::get('/rating-scales/{id}', [ReviewFormController::class, 'scale'])->middleware('permission:performance.cycles.view');
    Route::patch('/rating-scales/{id}', [ReviewFormController::class, 'updateScale'])->middleware('permission:performance.review_templates.update');
    Route::post('/rating-scales/{id}/archive', [ReviewFormController::class, 'archiveScale'])->middleware('permission:performance.review_templates.update');
    Route::get('/review-templates', [ReviewFormController::class, 'templates'])->middleware('permission:performance.cycles.view');
    Route::post('/review-templates', [ReviewFormController::class, 'storeTemplate'])->middleware('permission:performance.review_templates.update');
    Route::get('/review-templates/{id}', [ReviewFormController::class, 'template'])->middleware('permission:performance.cycles.view');
    Route::patch('/review-templates/{id}', [ReviewFormController::class, 'updateTemplate'])->middleware('permission:performance.review_templates.update');
    Route::post('/review-templates/{id}/publish', [ReviewFormController::class, 'publishTemplate'])->middleware('permission:performance.review_templates.update');
    Route::post('/review-templates/{id}/archive', [ReviewFormController::class, 'archiveTemplate'])->middleware('permission:performance.review_templates.update');
    Route::post('/review-templates/{id}/new-version', [ReviewFormController::class, 'newVersion'])->middleware('permission:performance.review_templates.update');

    // DES-1 · Campañas (ME-25) y población.
    Route::get('/review-cycles', [ReviewCycleController::class, 'index'])->middleware('permission:performance.cycles.view');
    Route::post('/review-cycles', [ReviewCycleController::class, 'store'])->middleware('permission:performance.cycles.create');
    Route::get('/review-cycles/{id}', [ReviewCycleController::class, 'show'])->middleware('permission:performance.cycles.view');
    Route::patch('/review-cycles/{id}', [ReviewCycleController::class, 'update'])->middleware('permission:performance.cycles.update');
    Route::post('/review-cycles/{id}/clone', [ReviewCycleController::class, 'clone'])->middleware('permission:performance.cycles.create');
    Route::get('/review-cycles/{id}/participants', [ReviewCycleController::class, 'participants'])->middleware('permission:performance.cycles.view');
    Route::post('/review-cycles/{id}/participants', [ReviewCycleController::class, 'addParticipant'])->middleware('permission:performance.cycles.update');
    Route::post('/review-cycles/{id}/populate', [ReviewCycleController::class, 'populate'])->middleware('permission:performance.cycles.update');
    Route::post('/review-cycles/{id}/launch', [ReviewCycleController::class, 'launch'])->middleware('permission:performance.cycles.launch');
    Route::post('/review-cycles/{id}/start-calibration', [ReviewCycleController::class, 'startCalibration'])->middleware('permission:performance.cycles.start_calibration');
    Route::post('/review-cycles/{id}/publish', [ReviewCycleController::class, 'publish'])->middleware('permission:performance.reviews.share');
    Route::post('/review-cycles/{id}/close', [ReviewCycleController::class, 'close'])->middleware('permission:performance.cycles.close');
    Route::post('/review-cycles/{id}/cancel', [ReviewCycleController::class, 'cancel'])->middleware('permission:performance.cycles.update');
    Route::post('/review-cycles/{id}/remind', [ReviewCycleController::class, 'remind'])->middleware('permission:performance.cycles.update');
    Route::get('/review-cycles/{id}/progress', [ReviewCycleController::class, 'progress'])->middleware('permission:performance.cycles.view');
    Route::get('/review-cycle-participants/{id}', [ReviewCycleController::class, 'participant'])->middleware('permission:performance.reviews.view');
    Route::post('/review-cycle-participants/{id}/exclude', [ReviewCycleController::class, 'exclude'])->middleware('permission:performance.cycles.update');
    Route::post('/review-cycle-participants/{id}/include', [ReviewCycleController::class, 'include'])->middleware('permission:performance.cycles.update');

    // DES-3 · Red de evaluadores.
    Route::get('/review-cycle-participants/{id}/reviewers', [ReviewController::class, 'network'])->middleware('permission:performance.reviews.view');
    Route::post('/review-cycle-participants/{id}/reviewers', [ReviewController::class, 'addReviewer'])->middleware('permission:performance.reviews.update');
    Route::post('/reviews/{id}/approve-nomination', [ReviewController::class, 'approveNomination'])->middleware('permission:performance.reviews.update');
    Route::post('/reviews/{id}/reject-nomination', [ReviewController::class, 'rejectNomination'])->middleware('permission:performance.reviews.update');

    // DES-4 · Ejecución (ME-26).
    Route::get('/me/reviews', [ReviewController::class, 'mine'])->middleware('permission:performance.reviews.view');
    Route::get('/reviews', [ReviewController::class, 'index'])->middleware('permission:performance.reviews.view');
    Route::get('/reviews/{id}', [ReviewController::class, 'show'])->middleware('permission:performance.reviews.view');
    Route::patch('/reviews/{id}', [ReviewController::class, 'update'])->middleware('permission:performance.reviews.update');
    Route::post('/reviews/{id}/start', [ReviewController::class, 'start'])->middleware('permission:performance.reviews.submit');
    Route::post('/reviews/{id}/submit', [ReviewController::class, 'submit'])->middleware('permission:performance.reviews.submit');
    Route::post('/reviews/{id}/reopen', [ReviewController::class, 'reopen'])->middleware('permission:performance.reviews.reopen');
    Route::post('/reviews/{id}/cancel', [ReviewController::class, 'cancel'])->middleware('permission:performance.cycles.update');

    // DES-5 · Calibración.
    Route::get('/review-cycles/{id}/calibration-sessions', [ReviewController::class, 'sessions'])->middleware('permission:performance.reviews.calibrate');
    Route::post('/review-cycles/{id}/calibration-sessions', [ReviewController::class, 'createSession'])->middleware('permission:performance.reviews.calibrate');
    Route::get('/review-cycles/{id}/distribution', [ReviewController::class, 'distribution'])->middleware('permission:performance.reviews.results.view');
    Route::get('/calibration-sessions/{id}', [ReviewController::class, 'session'])->middleware('permission:performance.reviews.calibrate');
    Route::post('/calibration-sessions/{id}/adjustments', [ReviewController::class, 'adjust'])->middleware('permission:performance.reviews.calibrate');
    Route::post('/calibration-sessions/{id}/close', [ReviewController::class, 'closeSession'])->middleware('permission:performance.reviews.calibrate');

    // DES-6 · Resultados, devolución y acuse; pestaña de desempeño de la ficha.
    Route::get('/review-cycle-participants/{id}/results', [ReviewController::class, 'results'])->middleware('permission:performance.reviews.view');
    Route::post('/review-cycle-participants/{id}/feedback-meeting', [ReviewController::class, 'feedbackMeeting'])->middleware('permission:performance.reviews.share');
    Route::post('/review-cycle-participants/{id}/acknowledge', [ReviewController::class, 'acknowledge'])->middleware('permission:performance.reviews.update');
    Route::get('/employments/{employment_id}/performance-results', [ReviewController::class, 'employmentResults'])->middleware('permission:performance.reviews.view');
});
