<?php

use App\Modules\Performance\Http\Controllers\CompetencyController;
use App\Modules\Performance\Http\Controllers\CompetencyLevelController;
use App\Modules\Performance\Http\Controllers\FeedbackController;
use App\Modules\Performance\Http\Controllers\GoalCycleController;
use App\Modules\Performance\Http\Controllers\ObjectiveController;
use App\Modules\Performance\Http\Controllers\OneOnOneController;
use App\Modules\Performance\Http\Controllers\ReviewController;
use App\Modules\Performance\Http\Controllers\ReviewCycleController;
use App\Modules\Performance\Http\Controllers\ReviewFormController;
use App\Modules\Performance\Http\Controllers\SkillController;
use Illuminate\Support\Facades\Route;

Route::prefix('api/v1')->middleware(['api', 'auth:ayni'])->group(function (): void {
    // OKR-1 · Ciclos de objetivos: abrir y cerrar son acciones (regla 3).
    Route::get('/goal-cycles', [GoalCycleController::class, 'index'])->middleware('permission:performance.objectives.view');
    Route::post('/goal-cycles', [GoalCycleController::class, 'store'])->middleware('permission:performance.objectives.manage_company');
    Route::patch('/goal-cycles/{id}', [GoalCycleController::class, 'update'])->middleware('permission:performance.objectives.manage_company');
    Route::post('/goal-cycles/{id}/activate', [GoalCycleController::class, 'activate'])->middleware('permission:performance.objectives.manage_company');
    Route::post('/goal-cycles/{id}/close', [GoalCycleController::class, 'close'])->middleware('permission:performance.objectives.manage_company');

    // OKR-1 a OKR-4 · Objetivos (ME-27) y resultados clave; las transiciones son acciones.
    Route::get('/objectives-tree', [ObjectiveController::class, 'tree'])->middleware('permission:performance.objectives.view');
    Route::get('/objectives-dashboard', [ObjectiveController::class, 'dashboard'])->middleware('permission:performance.objectives.view');
    Route::get('/me/objectives', [ObjectiveController::class, 'mine'])->middleware('permission:performance.objectives.view');
    Route::get('/objectives', [ObjectiveController::class, 'index'])->middleware('permission:performance.objectives.view');
    Route::post('/objectives', [ObjectiveController::class, 'store'])->middleware('permission:performance.objectives.create');
    Route::get('/objectives/{id}', [ObjectiveController::class, 'show'])->middleware('permission:performance.objectives.view');
    Route::patch('/objectives/{id}', [ObjectiveController::class, 'update'])->middleware('permission:performance.objectives.update');
    Route::post('/objectives/{id}/submit', [ObjectiveController::class, 'submit'])->middleware('permission:performance.objectives.update');
    Route::post('/objectives/{id}/approve', [ObjectiveController::class, 'approve'])->middleware('permission:performance.objectives.activate');
    Route::post('/objectives/{id}/return', [ObjectiveController::class, 'returnToDraft'])->middleware('permission:performance.objectives.activate');
    Route::post('/objectives/{id}/mark-at-risk', [ObjectiveController::class, 'markAtRisk'])->middleware('permission:performance.objectives.check_in');
    Route::post('/objectives/{id}/change-target', [ObjectiveController::class, 'changeTarget'])->middleware('permission:performance.objectives.update');
    Route::post('/objectives/{id}/close', [ObjectiveController::class, 'close'])->middleware('permission:performance.objectives.close');
    Route::post('/objectives/{id}/cancel', [ObjectiveController::class, 'cancel'])->middleware('permission:performance.objectives.close');
    Route::post('/objectives/{id}/key-results', [ObjectiveController::class, 'addKeyResult'])->middleware('permission:performance.objectives.update');
    Route::patch('/objectives/{id}/key-results/{key_result_id}', [ObjectiveController::class, 'updateKeyResult'])->middleware('permission:performance.objectives.update');
    Route::get('/objectives/{id}/check-ins', [ObjectiveController::class, 'checkIns'])->middleware('permission:performance.objectives.view');
    Route::post('/objectives/{id}/check-ins', [ObjectiveController::class, 'checkIn'])->middleware('permission:performance.objectives.check_in');

    // CMP-1 · Catálogo de competencias; archivar en lugar de borrar (RN-CMP-01).
    Route::get('/competencies', [CompetencyController::class, 'index'])->middleware('permission:performance.competencies.view');
    Route::post('/competencies', [CompetencyController::class, 'store'])->middleware('permission:performance.competencies.create');
    Route::get('/competencies/{id}', [CompetencyController::class, 'show'])->middleware('permission:performance.competencies.view');
    Route::patch('/competencies/{id}', [CompetencyController::class, 'update'])->middleware('permission:performance.competencies.update');
    Route::post('/competencies/{id}/archive', [CompetencyController::class, 'archive'])->middleware('permission:performance.competencies.archive');
    Route::post('/competencies/{id}/restore', [CompetencyController::class, 'restore'])->middleware('permission:performance.competencies.archive');
    // CMP-2 · Perfil de competencias por puesto, versionado, y puestos sin perfil.
    Route::get('/job-profiles/{id}/competency-profile', [CompetencyController::class, 'profile'])->middleware('permission:performance.competencies.view');
    Route::put('/job-profiles/{id}/competency-profile', [CompetencyController::class, 'replaceProfile'])->middleware('permission:performance.competencies.update');
    Route::get('/job-profiles/{id}/competency-profile/versions', [CompetencyController::class, 'versions'])->middleware('permission:performance.competencies.view');
    Route::get('/competency-profile-coverage', [CompetencyController::class, 'coverage'])->middleware('permission:performance.competencies.view');

    // CMP-3 · Habilidades y certificaciones: catálogo, declaración propia, validación del jefe, matriz y alertas.
    Route::get('/skills', [SkillController::class, 'index'])->middleware('permission:performance.skills.view');
    Route::post('/skills', [SkillController::class, 'store'])->middleware('permission:performance.skills.create');
    Route::get('/skills/{id}', [SkillController::class, 'show'])->middleware('permission:performance.skills.view');
    Route::patch('/skills/{id}', [SkillController::class, 'update'])->middleware('permission:performance.skills.update');
    Route::post('/skills/{id}/archive', [SkillController::class, 'archive'])->middleware('permission:performance.skills.archive');
    Route::post('/skills/{id}/restore', [SkillController::class, 'restore'])->middleware('permission:performance.skills.archive');
    Route::get('/me/skills', [SkillController::class, 'mine'])->middleware('permission:performance.skills.view');
    Route::post('/me/skills', [SkillController::class, 'declare'])->middleware('permission:performance.skills.declare');
    Route::patch('/me/skills/{id}', [SkillController::class, 'redeclare'])->middleware('permission:performance.skills.declare');
    Route::get('/employments/{employment_id}/skills', [SkillController::class, 'ofEmployment'])->middleware('permission:performance.skills.view');
    Route::post('/employment-skills/{id}/validate', [SkillController::class, 'validateSkill'])->middleware('permission:performance.skills.validate');
    Route::post('/employment-skills/{id}/reject', [SkillController::class, 'reject'])->middleware('permission:performance.skills.validate');
    Route::get('/skill-matrix', [SkillController::class, 'matrix'])->middleware('permission:performance.skills.view');
    Route::get('/skill-alerts', [SkillController::class, 'alerts'])->middleware('permission:performance.skills.view');

    // CMP-4 · Niveles observados y brechas.
    Route::post('/employments/{employment_id}/competency-levels', [CompetencyLevelController::class, 'record'])->middleware('permission:performance.skills.validate');
    Route::get('/employments/{employment_id}/competency-gaps', [CompetencyLevelController::class, 'forEmployment'])->middleware('permission:performance.competencies.view_levels');
    Route::get('/competency-gaps', [CompetencyLevelController::class, 'aggregate'])->middleware('permission:performance.competencies.view_levels');
});

// DES-1 a DES-6 · Evaluación de desempeño.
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

    // FBK-1 · FBK-2 · Reuniones 1:1: series por pareja, reuniones con agenda, notas (privadas de su autor) y compromisos.
    Route::get('/one-on-one-series', [OneOnOneController::class, 'index'])->middleware('permission:performance.one_on_ones.view');
    Route::post('/one-on-one-series', [OneOnOneController::class, 'store'])->middleware('permission:performance.one_on_ones.create');
    Route::get('/one-on-one-series/{id}', [OneOnOneController::class, 'show'])->middleware('permission:performance.one_on_ones.view');
    Route::post('/one-on-one-series/{id}/close', [OneOnOneController::class, 'close'])->middleware('permission:performance.one_on_ones.update');
    Route::get('/one-on-ones/{id}', [OneOnOneController::class, 'meeting'])->middleware('permission:performance.one_on_ones.view');
    Route::post('/one-on-ones/{id}/items', [OneOnOneController::class, 'addItem'])->middleware('permission:performance.one_on_ones.update');
    Route::post('/one-on-ones/{id}/complete', [OneOnOneController::class, 'complete'])->middleware('permission:performance.one_on_ones.complete');
    Route::post('/one-on-ones/{id}/cancel', [OneOnOneController::class, 'cancel'])->middleware('permission:performance.one_on_ones.cancel');
    Route::post('/one-on-one-items/{id}/complete', [OneOnOneController::class, 'completeItem'])->middleware('permission:performance.one_on_ones.update');
    Route::post('/one-on-one-items/{id}/drop', [OneOnOneController::class, 'dropItem'])->middleware('permission:performance.one_on_ones.update');
    Route::get('/me/one-on-one-commitments', [OneOnOneController::class, 'myCommitments'])->middleware('permission:performance.one_on_ones.view');

    // FBK-3 · Feedback continuo y solicitudes (en Pendientes); indicadores de uso sin contenido (RN-FBK-05).
    Route::get('/feedback', [FeedbackController::class, 'index'])->middleware('permission:performance.feedback.view');
    Route::post('/feedback', [FeedbackController::class, 'store'])->middleware('permission:performance.feedback.create');
    Route::get('/feedback/{id}', [FeedbackController::class, 'show'])->middleware('permission:performance.feedback.view');
    Route::get('/feedback-requests', [FeedbackController::class, 'requests'])->middleware('permission:performance.feedback.view');
    Route::post('/feedback-requests', [FeedbackController::class, 'storeRequest'])->middleware('permission:performance.feedback.create');
    Route::post('/feedback-requests/{id}/decline', [FeedbackController::class, 'decline'])->middleware('permission:performance.feedback.create');
    Route::get('/conversation-usage', [FeedbackController::class, 'usage'])->middleware('permission:performance.feedback.view_usage');
});
