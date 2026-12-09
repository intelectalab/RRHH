<?php

use App\Modules\Learning\Http\Controllers\CertificateController;
use App\Modules\Learning\Http\Controllers\CourseController;
use App\Modules\Learning\Http\Controllers\EnrollmentController;
use App\Modules\Learning\Http\Controllers\MyLearningController;
use App\Modules\Learning\Http\Controllers\TrainingPlanController;
use Illuminate\Support\Facades\Route;

Route::prefix('api/v1')->middleware(['api', 'auth:ayni'])->group(function (): void {
    // LMS-1 · Catálogo: categorías, proveedores y cursos (publicar y archivar son acciones).
    Route::get('/course-categories', [CourseController::class, 'categories'])->middleware('permission:learning.courses.view');
    Route::post('/course-categories', [CourseController::class, 'storeCategory'])->middleware('permission:learning.courses.create');
    Route::get('/training-providers', [CourseController::class, 'providers'])->middleware('permission:learning.courses.view');
    Route::post('/training-providers', [CourseController::class, 'storeProvider'])->middleware('permission:learning.courses.create');
    Route::get('/courses', [CourseController::class, 'index'])->middleware('permission:learning.courses.view');
    Route::post('/courses', [CourseController::class, 'store'])->middleware('permission:learning.courses.create');
    Route::get('/courses/{id}', [CourseController::class, 'show'])->middleware('permission:learning.courses.view');
    Route::patch('/courses/{id}', [CourseController::class, 'update'])->middleware('permission:learning.courses.update');
    Route::post('/courses/{id}/publish', [CourseController::class, 'publish'])->middleware('permission:learning.courses.publish');
    Route::post('/courses/{id}/archive', [CourseController::class, 'archive'])->middleware('permission:learning.courses.archive');
    // LMS-1 a LMS-3 · Lecciones (orden por arrastre) y evaluación.
    Route::post('/courses/{id}/lessons', [CourseController::class, 'addLesson'])->middleware('permission:learning.courses.update');
    Route::post('/courses/{id}/lessons/reorder', [CourseController::class, 'reorder'])->middleware('permission:learning.courses.update');
    Route::patch('/courses/{id}/lessons/{lesson_id}', [CourseController::class, 'updateLesson'])->middleware('permission:learning.courses.update');
    Route::delete('/courses/{id}/lessons/{lesson_id}', [CourseController::class, 'removeLesson'])->middleware('permission:learning.courses.update');
    Route::post('/courses/{id}/lessons/{lesson_id}/file', [CourseController::class, 'lessonFile'])->middleware('permission:learning.courses.update');
    Route::put('/courses/{id}/assessment', [CourseController::class, 'assessment'])->middleware('permission:learning.courses.update');
    // LMS-5 · Asignación y recordatorios.
    Route::post('/courses/{id}/assign', [EnrollmentController::class, 'assign'])->middleware('permission:learning.enrollments.create');
    Route::post('/courses/{id}/remind', [EnrollmentController::class, 'remind'])->middleware('permission:learning.enrollments.update');
    Route::get('/enrollments', [EnrollmentController::class, 'index'])->middleware('permission:learning.enrollments.view');
    Route::get('/enrollments/{id}', [EnrollmentController::class, 'show'])->middleware('permission:learning.enrollments.view');
    Route::post('/enrollments/{id}/reset', [EnrollmentController::class, 'reset'])->middleware('permission:learning.enrollments.reset');
    Route::post('/enrollments/{id}/cancel', [EnrollmentController::class, 'cancel'])->middleware('permission:learning.enrollments.update');
    Route::get('/course-assignment-rules', [EnrollmentController::class, 'rules'])->middleware('permission:learning.enrollments.view');
    Route::post('/course-assignment-rules', [EnrollmentController::class, 'storeRule'])->middleware('permission:learning.enrollments.create');
    Route::get('/course-assignment-rules/{id}', [EnrollmentController::class, 'showRule'])->middleware('permission:learning.enrollments.view');
    Route::post('/course-assignment-rules/{id}/apply', [EnrollmentController::class, 'apply'])->middleware('permission:learning.enrollments.create');
    Route::post('/course-assignment-rules/{id}/deactivate', [EnrollmentController::class, 'deactivate'])->middleware('permission:learning.enrollments.update');
    // LMS-6 · Seguimiento y capacitaciones de la ficha.
    Route::get('/learning-dashboard', [EnrollmentController::class, 'dashboard'])->middleware('permission:learning.enrollments.view');
    Route::get('/employments/{employment_id}/learning', [EnrollmentController::class, 'employment'])->middleware('permission:learning.enrollments.view');
    // LMS-4 · Certificados.
    Route::get('/certificates', [CertificateController::class, 'index'])->middleware('permission:learning.enrollments.view');
    Route::post('/certificates', [CertificateController::class, 'store'])->middleware('permission:learning.certificates.issue');
    Route::post('/certificates/{id}/revoke', [CertificateController::class, 'revoke'])->middleware('permission:learning.certificates.issue');
    Route::get('/certificates/{id}/file', [CertificateController::class, 'file'])->middleware('permission:learning.enrollments.view');
    // LMS-7 · LMS-8 · Plan anual y sesiones.
    Route::get('/training-plans', [TrainingPlanController::class, 'index'])->middleware('permission:learning.training_plans.view');
    Route::post('/training-plans', [TrainingPlanController::class, 'store'])->middleware('permission:learning.training_plans.create');
    Route::get('/training-plans/{id}', [TrainingPlanController::class, 'show'])->middleware('permission:learning.training_plans.view');
    Route::patch('/training-plans/{id}', [TrainingPlanController::class, 'update'])->middleware('permission:learning.training_plans.update');
    Route::post('/training-plans/{id}/approve', [TrainingPlanController::class, 'approve'])->middleware('permission:learning.training_plans.approve');
    Route::post('/training-plans/{id}/close', [TrainingPlanController::class, 'close'])->middleware('permission:learning.training_plans.close');
    Route::post('/training-plans/{id}/items', [TrainingPlanController::class, 'addItem'])->middleware('permission:learning.training_plans.update');
    Route::patch('/training-plans/{id}/items/{item_id}', [TrainingPlanController::class, 'updateItem'])->middleware('permission:learning.training_plans.update');
    Route::post('/training-plans/{id}/items/{item_id}/cancel', [TrainingPlanController::class, 'cancelItem'])->middleware('permission:learning.training_plans.update');
    Route::get('/training-plans/{id}/suggestions', [TrainingPlanController::class, 'suggestions'])->middleware('permission:learning.training_plans.view');
    Route::get('/training-plans/{id}/comparison', [TrainingPlanController::class, 'comparison'])->middleware('permission:learning.training_plans.view');
    Route::get('/training-sessions', [TrainingPlanController::class, 'sessions'])->middleware('permission:learning.enrollments.view');
    Route::post('/training-sessions', [TrainingPlanController::class, 'storeSession'])->middleware('permission:learning.enrollments.create');
    Route::get('/training-sessions/{id}', [TrainingPlanController::class, 'showSession'])->middleware('permission:learning.enrollments.view');
    Route::post('/training-sessions/{id}/attendance', [TrainingPlanController::class, 'attendance'])->middleware('permission:learning.enrollments.update');
    Route::post('/training-sessions/{id}/evidence', [TrainingPlanController::class, 'evidence'])->middleware('permission:learning.enrollments.update');
    Route::post('/training-sessions/{id}/hold', [TrainingPlanController::class, 'hold'])->middleware('permission:learning.enrollments.update');
    Route::post('/training-sessions/{id}/cancel', [TrainingPlanController::class, 'cancelSession'])->middleware('permission:learning.enrollments.update');
    // LMS-2 · LMS-3 · LMS-4 · LMS-6 · Portal del colaborador.
    Route::get('/me/courses', [MyLearningController::class, 'courses'])->middleware('permission:learning.courses.view');
    Route::post('/me/courses/{course_id}/enroll', [MyLearningController::class, 'enroll'])->middleware('permission:learning.enrollments.complete');
    Route::get('/me/enrollments/{id}', [MyLearningController::class, 'show'])->middleware('permission:learning.enrollments.view');
    Route::post('/me/enrollments/{id}/start', [MyLearningController::class, 'start'])->middleware('permission:learning.enrollments.complete');
    Route::post('/me/enrollments/{id}/lessons/{lesson_id}/progress', [MyLearningController::class, 'progress'])->middleware('permission:learning.enrollments.complete');
    Route::get('/me/enrollments/{id}/lessons/{lesson_id}/content', [MyLearningController::class, 'content'])->middleware('permission:learning.enrollments.view');
    Route::post('/me/enrollments/{id}/attempts', [MyLearningController::class, 'attempt'])->middleware('permission:learning.enrollments.complete');
    Route::post('/me/enrollments/{id}/attempts/{attempt_id}/submit', [MyLearningController::class, 'submit'])->middleware('permission:learning.enrollments.complete');
    Route::get('/me/certificates', [CertificateController::class, 'mine'])->middleware('permission:learning.enrollments.view');
    Route::get('/me/certificates/{id}/file', [CertificateController::class, 'myFile'])->middleware('permission:learning.enrollments.view');
});

// LMS-4 · RN-LMS-09 · Verificación pública de un certificado por su código (sin sesión; la organización sale del host).
Route::prefix('api/v1/public')->middleware(['api', 'throttle:60,1'])->group(function (): void {
    Route::get('/certificates/{code}', [CertificateController::class, 'verify']);
});
