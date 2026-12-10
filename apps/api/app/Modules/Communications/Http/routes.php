<?php

use App\Modules\Communications\Http\Controllers\AnnouncementController;
use App\Modules\Communications\Http\Controllers\CelebrationController;
use App\Modules\Communications\Http\Controllers\CompanyEventController;
use Illuminate\Support\Facades\Route;

Route::prefix('api/v1')->middleware(['api', 'auth:ayni'])->group(function (): void {
    // CIN-1 · Publicaciones: borrador, revisión (RN-CIN-05), publicación o programación, archivo y versión (RN-CIN-06).
    Route::get('/announcements', [AnnouncementController::class, 'index'])->middleware('permission:engagement.announcements.view');
    Route::post('/announcements', [AnnouncementController::class, 'store'])->middleware('permission:engagement.announcements.create');
    Route::get('/announcements/{id}', [AnnouncementController::class, 'show'])->middleware('permission:engagement.announcements.view');
    Route::patch('/announcements/{id}', [AnnouncementController::class, 'update'])->middleware('permission:engagement.announcements.update');
    Route::post('/announcements/{id}/submit', [AnnouncementController::class, 'submit'])->middleware('permission:engagement.announcements.view');
    Route::post('/announcements/{id}/approve', [AnnouncementController::class, 'approve'])->middleware('permission:engagement.announcements.publish');
    Route::post('/announcements/{id}/return', [AnnouncementController::class, 'returnToAuthor'])->middleware('permission:engagement.announcements.publish');
    Route::post('/announcements/{id}/publish', [AnnouncementController::class, 'publish'])->middleware('permission:engagement.announcements.publish');
    Route::post('/announcements/{id}/archive', [AnnouncementController::class, 'archive'])->middleware('permission:engagement.announcements.archive');
    Route::post('/announcements/{id}/revise', [AnnouncementController::class, 'revise'])->middleware('permission:engagement.announcements.update');

    // CIN-2 · Segmento: tamaño antes de publicar y publicaciones de un jefe a su equipo.
    Route::post('/announcement-audience/preview', [AnnouncementController::class, 'preview'])->middleware('permission:engagement.announcements.view');
    Route::get('/team-announcements', [AnnouncementController::class, 'teamIndex'])->middleware('permission:engagement.announcements.create_for_team');
    Route::post('/team-announcements', [AnnouncementController::class, 'teamStore'])->middleware('permission:engagement.announcements.create_for_team');
    Route::patch('/team-announcements/{id}', [AnnouncementController::class, 'teamUpdate'])->middleware('permission:engagement.announcements.create_for_team');
    Route::get('/me/announcements', [AnnouncementController::class, 'feed'])->middleware('permission:engagement.announcements.view');

    // CIN-3 · Lectura y confirmación (RN-CIN-02), seguimiento, recordatorio y confirmación en kiosko o en físico.
    Route::post('/announcements/{id}/read', [AnnouncementController::class, 'read'])->middleware('permission:engagement.announcements.view');
    Route::post('/announcements/{id}/acknowledge', [AnnouncementController::class, 'acknowledge'])->middleware('permission:engagement.announcements.acknowledge');
    Route::get('/announcements/{id}/reads', [AnnouncementController::class, 'reads'])->middleware('permission:engagement.announcements.view_reads');
    Route::post('/announcements/{id}/remind', [AnnouncementController::class, 'remind'])->middleware('permission:engagement.announcements.view_reads');
    Route::post('/announcements/{id}/acknowledgements', [AnnouncementController::class, 'registerAcknowledgement'])->middleware('permission:engagement.announcements.publish');

    // CIN-4 · Celebraciones (RN-CIN-04), preferencia personal y plantillas.
    Route::get('/celebrations', [CelebrationController::class, 'index'])->middleware('permission:engagement.announcements.view');
    Route::get('/me/celebration-preferences', [CelebrationController::class, 'preferences'])->middleware('permission:engagement.announcements.view');
    Route::put('/me/celebration-preferences', [CelebrationController::class, 'setPreferences'])->middleware('permission:engagement.announcements.view');
    Route::get('/celebration-templates', [CelebrationController::class, 'templates'])->middleware('permission:engagement.announcements.view');
    Route::get('/celebration-templates/{id}', [CelebrationController::class, 'template'])->middleware('permission:engagement.announcements.view');
    Route::put('/celebration-templates/{id}', [CelebrationController::class, 'updateTemplate'])->middleware('permission:engagement.announcements.update');

    // CIN-4 · Eventos con inscripción y asistencia.
    Route::get('/company-events', [CompanyEventController::class, 'index'])->middleware('permission:engagement.announcements.view');
    Route::get('/company-events/{id}', [CompanyEventController::class, 'show'])->middleware('permission:engagement.announcements.view');
    Route::post('/company-events/{id}/register', [CompanyEventController::class, 'register'])->middleware('permission:engagement.announcements.view');
    Route::post('/company-events/{id}/cancel-registration', [CompanyEventController::class, 'cancelRegistration'])->middleware('permission:engagement.announcements.view');
    Route::get('/company-events/{id}/registrations', [CompanyEventController::class, 'registrations'])->middleware('permission:engagement.announcements.manage_events');
    Route::post('/company-events/{id}/attendance', [CompanyEventController::class, 'attendance'])->middleware('permission:engagement.announcements.manage_events');
    Route::post('/company-events/{id}/cancel', [CompanyEventController::class, 'cancel'])->middleware('permission:engagement.announcements.manage_events');
});
