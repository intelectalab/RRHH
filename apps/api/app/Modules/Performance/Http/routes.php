<?php

use App\Modules\Performance\Http\Controllers\CompetencyController;
use App\Modules\Performance\Http\Controllers\CompetencyLevelController;
use App\Modules\Performance\Http\Controllers\GoalCycleController;
use App\Modules\Performance\Http\Controllers\ObjectiveController;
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
