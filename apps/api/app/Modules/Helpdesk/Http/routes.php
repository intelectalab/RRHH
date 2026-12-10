<?php

use App\Modules\Helpdesk\Http\Controllers\HelpdeskController;
use App\Modules\Helpdesk\Http\Controllers\TicketController;
use Illuminate\Support\Facades\Route;

Route::prefix('api/v1')->middleware(['api', 'auth:ayni'])->group(function (): void {
    // ESS-5 · HSD-1 · Tipos de solicitud a RRHH (configurables; con la mesa de ayuda, cola, SLA y formulario).
    Route::get('/ticket-categories', [TicketController::class, 'categories'])->middleware('permission:helpdesk.tickets.create');
    Route::post('/ticket-categories', [TicketController::class, 'storeCategory'])->middleware('permission:helpdesk.settings.update');
    Route::patch('/ticket-categories/{id}', [TicketController::class, 'updateCategory'])->middleware('permission:helpdesk.settings.update');

    // ESS-5 · HSD-2 · Solicitudes a RRHH (ME-31): los estados cambian solo por acciones.
    Route::get('/tickets', [TicketController::class, 'index'])->middleware('permission:helpdesk.tickets.view');
    Route::post('/tickets', [TicketController::class, 'store'])->middleware('permission:helpdesk.tickets.create');
    Route::get('/tickets/{id}', [TicketController::class, 'show'])->middleware('permission:helpdesk.tickets.view');
    Route::patch('/tickets/{id}', [TicketController::class, 'update'])->middleware('permission:helpdesk.tickets.update');
    Route::post('/tickets/{id}/assign', [TicketController::class, 'assign'])->middleware('permission:helpdesk.tickets.assign');
    Route::post('/tickets/{id}/request-info', [TicketController::class, 'requestInfo'])->middleware('permission:helpdesk.tickets.request_info');
    Route::post('/tickets/{id}/resolve', [TicketController::class, 'resolve'])->middleware('permission:helpdesk.tickets.resolve');
    Route::post('/tickets/{id}/close', [TicketController::class, 'close'])->middleware('permission:helpdesk.tickets.close');
    Route::post('/tickets/{id}/reopen', [TicketController::class, 'reopen'])->middleware('permission:helpdesk.tickets.reopen');
    Route::post('/tickets/{id}/messages', [TicketController::class, 'message'])->middleware('permission:helpdesk.tickets.create');
    Route::get('/tickets/{id}/messages/{message_id}/file', [TicketController::class, 'file'])->middleware('permission:helpdesk.tickets.view');

    // HSD-4 · Colas, cambio de cola, respuestas predefinidas y carga por agente.
    Route::get('/ticket-queues', [HelpdeskController::class, 'queues'])->middleware('permission:helpdesk.tickets.update');
    Route::post('/ticket-queues', [HelpdeskController::class, 'storeQueue'])->middleware('permission:helpdesk.settings.update');
    Route::patch('/ticket-queues/{id}', [HelpdeskController::class, 'updateQueue'])->middleware('permission:helpdesk.settings.update');
    Route::post('/tickets/{id}/move', [HelpdeskController::class, 'move'])->middleware('permission:helpdesk.tickets.assign');
    Route::get('/ticket-response-templates', [HelpdeskController::class, 'templates'])->middleware('permission:helpdesk.tickets.update');
    Route::post('/ticket-response-templates', [HelpdeskController::class, 'storeTemplate'])->middleware('permission:helpdesk.settings.update');
    Route::patch('/ticket-response-templates/{id}', [HelpdeskController::class, 'updateTemplate'])->middleware('permission:helpdesk.settings.update');
    Route::get('/helpdesk/workload', [HelpdeskController::class, 'workload'])->middleware('permission:helpdesk.tickets.assign');

    // HSD-3 · Políticas de SLA por prioridad.
    Route::get('/sla-policies', [HelpdeskController::class, 'policies'])->middleware('permission:helpdesk.settings.update');
    Route::post('/sla-policies', [HelpdeskController::class, 'storePolicy'])->middleware('permission:helpdesk.settings.update');
    Route::patch('/sla-policies/{id}', [HelpdeskController::class, 'updatePolicy'])->middleware('permission:helpdesk.settings.update');

    // HSD-6 · Buscador y artículos sugeridos o usados en una solicitud.
    Route::get('/helpdesk/knowledge', [HelpdeskController::class, 'knowledgeSearch'])->middleware('permission:helpdesk.tickets.create');
    Route::get('/helpdesk/suggestions', [HelpdeskController::class, 'suggestions'])->middleware('permission:helpdesk.tickets.create');
    Route::post('/tickets/{id}/articles', [HelpdeskController::class, 'linkArticles'])->middleware('permission:helpdesk.tickets.update');

    // HSD-7 · Valoración y reportes.
    Route::post('/tickets/{id}/rate', [HelpdeskController::class, 'rate'])->middleware('permission:helpdesk.tickets.create');
    Route::get('/helpdesk/report', [HelpdeskController::class, 'report'])->middleware('permission:helpdesk.tickets.view');
});
