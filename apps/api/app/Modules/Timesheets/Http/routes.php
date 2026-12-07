<?php

use App\Modules\Timesheets\Http\Controllers\ProjectController;
use Illuminate\Support\Facades\Route;

Route::prefix('api/v1')->middleware(['api', 'auth:ayni'])->group(function (): void {
    // TSH-1 · Proyectos imputables con tareas y miembros; activar, pausar y cerrar son acciones.
    Route::get('/projects', [ProjectController::class, 'index'])->middleware('permission:time.projects.view');
    Route::post('/projects', [ProjectController::class, 'store'])->middleware('permission:time.projects.create');
    Route::get('/projects/{id}', [ProjectController::class, 'show'])->middleware('permission:time.projects.view');
    Route::patch('/projects/{id}', [ProjectController::class, 'update'])->middleware('permission:time.projects.update');
    Route::post('/projects/{id}/activate', [ProjectController::class, 'activate'])->middleware('permission:time.projects.activate');
    Route::post('/projects/{id}/hold', [ProjectController::class, 'hold'])->middleware('permission:time.projects.hold');
    Route::post('/projects/{id}/close', [ProjectController::class, 'close'])->middleware('permission:time.projects.close');
    Route::post('/projects/{id}/tasks', [ProjectController::class, 'addTask'])->middleware('permission:time.projects.update');
    Route::patch('/projects/{id}/tasks/{task_id}', [ProjectController::class, 'updateTask'])->middleware('permission:time.projects.update');
    Route::post('/projects/{id}/members', [ProjectController::class, 'addMember'])->middleware('permission:time.projects.update');
    Route::patch('/projects/{id}/members/{member_id}', [ProjectController::class, 'updateMember'])->middleware('permission:time.projects.update');
    Route::get('/me/projects', [ProjectController::class, 'mine'])->middleware('permission:time.projects.view');
});
