<?php

use App\Modules\Scheduling\Http\Controllers\ShiftAssignmentController;
use App\Modules\Scheduling\Http\Controllers\ShiftController;
use App\Modules\Scheduling\Http\Controllers\ShiftSwapController;
use App\Modules\Scheduling\Http\Controllers\TimePolicyController;
use App\Modules\Scheduling\Http\Controllers\WorkScheduleController;
use Illuminate\Support\Facades\Route;

Route::prefix('api/v1')->middleware(['api', 'auth:ayni'])->group(function (): void {
    // TUR-1 · Jornadas y horarios; asignación con vigencia por trabajador.
    Route::get('/work-schedules', [WorkScheduleController::class, 'index'])->middleware('permission:time.schedules.view');
    Route::post('/work-schedules', [WorkScheduleController::class, 'store'])->middleware('permission:time.schedules.create');
    Route::get('/work-schedules/{id}', [WorkScheduleController::class, 'show'])->middleware('permission:time.schedules.view');
    Route::patch('/work-schedules/{id}', [WorkScheduleController::class, 'update'])->middleware('permission:time.schedules.update');
    Route::post('/work-schedules/{id}/archive', [WorkScheduleController::class, 'archive'])->middleware('permission:time.schedules.archive');
    Route::post('/work-schedules/{id}/restore', [WorkScheduleController::class, 'restore'])->middleware('permission:time.schedules.archive');
    Route::get('/work-schedule-legal-limits', [WorkScheduleController::class, 'legal'])->middleware('permission:time.schedules.view');
    Route::get('/employments/{employment_id}/work-schedules', [WorkScheduleController::class, 'employmentIndex'])->middleware('permission:time.schedules.view');
    Route::post('/employments/{employment_id}/work-schedules', [WorkScheduleController::class, 'employmentAssign'])->middleware('permission:time.schedules.update');
    Route::get('/employments/{employment_id}/time-policy', [WorkScheduleController::class, 'employmentPolicy'])->middleware('permission:time.schedules.view');
    Route::get('/employments/{employment_id}/expected-days', [WorkScheduleController::class, 'expectedDays'])->middleware('permission:time.schedules.view');

    // TUR-2 · Políticas de tiempo por organización, empresa, sede o unidad, con vigencia.
    Route::get('/time-policies', [TimePolicyController::class, 'index'])->middleware('permission:time.schedules.view');
    Route::post('/time-policies', [TimePolicyController::class, 'store'])->middleware('permission:time.schedules.create');
    Route::get('/time-policies/{id}', [TimePolicyController::class, 'show'])->middleware('permission:time.schedules.view');
    Route::patch('/time-policies/{id}', [TimePolicyController::class, 'update'])->middleware('permission:time.schedules.update');
    Route::get('/time-policies/{id}/versions', [TimePolicyController::class, 'versions'])->middleware('permission:time.schedules.view');
    Route::post('/time-policies/{id}/archive', [TimePolicyController::class, 'archive'])->middleware('permission:time.schedules.archive');

    // TUR-3 · Catálogo de turnos; TUR-5 · patrones rotativos.
    Route::get('/shifts', [ShiftController::class, 'index'])->middleware('permission:time.shifts.view');
    Route::post('/shifts', [ShiftController::class, 'store'])->middleware('permission:time.shifts.create');
    Route::get('/shifts/{id}', [ShiftController::class, 'show'])->middleware('permission:time.shifts.view');
    Route::patch('/shifts/{id}', [ShiftController::class, 'update'])->middleware('permission:time.shifts.update');
    Route::post('/shifts/{id}/archive', [ShiftController::class, 'archive'])->middleware('permission:time.shifts.archive');
    Route::post('/shifts/{id}/restore', [ShiftController::class, 'restore'])->middleware('permission:time.shifts.archive');
    Route::get('/shift-patterns', [ShiftController::class, 'patterns'])->middleware('permission:time.shifts.view');
    Route::post('/shift-patterns', [ShiftController::class, 'storePattern'])->middleware('permission:time.shifts.create');
    Route::get('/shift-patterns/{id}', [ShiftController::class, 'showPattern'])->middleware('permission:time.shifts.view');
    Route::patch('/shift-patterns/{id}', [ShiftController::class, 'updatePattern'])->middleware('permission:time.shifts.update');
    Route::post('/shift-patterns/{id}/archive', [ShiftController::class, 'archivePattern'])->middleware('permission:time.shifts.archive');
    Route::post('/shift-patterns/{id}/restore', [ShiftController::class, 'restorePattern'])->middleware('permission:time.shifts.archive');
    Route::post('/shift-patterns/{id}/apply', [ShiftController::class, 'applyPattern'])->middleware('permission:time.shift_assignments.create');

    // TUR-4 · TUR-5 · TUR-6 · Planificación, publicación y cambios.
    Route::get('/shift-planner', [ShiftAssignmentController::class, 'board'])->middleware('permission:time.shift_assignments.view');
    Route::get('/shift-assignments', [ShiftAssignmentController::class, 'index'])->middleware('permission:time.shift_assignments.view');
    Route::post('/shift-assignments', [ShiftAssignmentController::class, 'store'])->middleware('permission:time.shift_assignments.create');
    Route::post('/shift-assignments/bulk', [ShiftAssignmentController::class, 'bulk'])->middleware('permission:time.shift_assignments.create');
    Route::post('/shift-assignments/copy', [ShiftAssignmentController::class, 'copy'])->middleware('permission:time.shift_assignments.create');
    Route::post('/shift-assignments/publish', [ShiftAssignmentController::class, 'publishRange'])->middleware('permission:time.shift_assignments.publish');
    Route::get('/shift-assignments/{id}', [ShiftAssignmentController::class, 'show'])->middleware('permission:time.shift_assignments.view');
    Route::patch('/shift-assignments/{id}', [ShiftAssignmentController::class, 'update'])->middleware('permission:time.shift_assignments.update');
    Route::delete('/shift-assignments/{id}', [ShiftAssignmentController::class, 'destroy'])->middleware('permission:time.shift_assignments.delete');
    Route::post('/shift-assignments/{id}/publish', [ShiftAssignmentController::class, 'publish'])->middleware('permission:time.shift_assignments.publish');

    // TUR-6 · Mi horario e intercambios entre compañeros (aprobar o rechazar: centro de aprobaciones).
    Route::get('/me/schedule', [ShiftSwapController::class, 'mySchedule'])->middleware('permission:time.shift_assignments.view');
    Route::get('/me/schedule/swap-candidates', [ShiftSwapController::class, 'candidates'])->middleware('permission:time.shift_assignments.swap');
    Route::get('/shift-swap-requests', [ShiftSwapController::class, 'index'])->middleware('permission:time.shift_assignments.view');
    Route::post('/shift-swap-requests', [ShiftSwapController::class, 'store'])->middleware('permission:time.shift_assignments.swap');
    Route::get('/shift-swap-requests/{id}', [ShiftSwapController::class, 'show'])->middleware('permission:time.shift_assignments.view');
    Route::post('/shift-swap-requests/{id}/accept', [ShiftSwapController::class, 'accept'])->middleware('permission:time.shift_assignments.swap');
    Route::post('/shift-swap-requests/{id}/decline', [ShiftSwapController::class, 'decline'])->middleware('permission:time.shift_assignments.swap');
    Route::post('/shift-swap-requests/{id}/cancel', [ShiftSwapController::class, 'cancel'])->middleware('permission:time.shift_assignments.swap');
});
