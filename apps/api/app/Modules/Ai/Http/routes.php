<?php

use App\Modules\Ai\Http\Controllers\AiController;
use Illuminate\Support\Facades\Route;

Route::prefix('api/v1')->middleware(['api', 'auth:ayni'])->group(function (): void {
    // IAR-9 · IAR-10 · Asistente de ayuda documental (solo artículos visibles, con citas).
    Route::get('/ai/help-assistant/availability', [AiController::class, 'availability']);
    Route::post('/ai/help-assistant/ask', [AiController::class, 'ask'])->middleware('permission:ai.help_assistant.use');
    Route::post('/ai/help-assistant/answers/{id}/feedback', [AiController::class, 'feedback'])->middleware('permission:ai.help_assistant.use');
    // IAR-11 · Calidad: preguntas sin respuesta y respuestas mal valoradas.
    Route::get('/ai/help-assistant/quality', [AiController::class, 'quality'])->middleware('permission:ai.usage_logs.view');
    // IAR-10 · Activación por la organización.
    Route::get('/ai/use-case-settings', [AiController::class, 'settingsIndex'])->middleware('permission:ai.use_case_settings.view');
    Route::get('/ai/use-case-settings/{id}', [AiController::class, 'settingsShow'])->middleware('permission:ai.use_case_settings.view');
    Route::patch('/ai/use-case-settings/{id}', [AiController::class, 'settingsUpdate'])->middleware('permission:ai.use_case_settings.update');
    // IAR-2 · Bitácora de uso de IA (metadatos, sin contenido).
    Route::get('/ai/usage-logs', [AiController::class, 'logsIndex'])->middleware('permission:ai.usage_logs.view');
    Route::get('/ai/usage-logs/{id}', [AiController::class, 'logsShow'])->middleware('permission:ai.usage_logs.view');
    // IAR-10 · Casos de uso disponibles para el usuario actual.
    Route::get('/ai/availability', [AiController::class, 'useCases']);
    // IAR-12 · Asistente de ayuda con los datos propios (caso de uso aparte).
    Route::post('/ai/help-assistant/my-data', [AiController::class, 'personalAsk'])->middleware('permission:ai.help_assistant.use_personal_data');
    // IAR-4 · Redacción asistida: borradores que una persona acepta, regenera o descarta.
    Route::get('/ai/drafts', [AiController::class, 'draftsIndex'])->middleware('permission:ai.drafts.create');
    Route::post('/ai/drafts', [AiController::class, 'draftsStore'])->middleware('permission:ai.drafts.create');
    Route::get('/ai/drafts/{id}', [AiController::class, 'draftsShow'])->middleware('permission:ai.drafts.create');
    Route::post('/ai/drafts/{id}/regenerate', [AiController::class, 'draftsRegenerate'])->middleware('permission:ai.drafts.create');
    Route::post('/ai/drafts/{id}/accept', [AiController::class, 'draftsAccept'])->middleware('permission:ai.drafts.create');
    Route::post('/ai/drafts/{id}/discard', [AiController::class, 'draftsDiscard'])->middleware('permission:ai.drafts.create');
    // IAR-5 · Resúmenes de CV (sin puntuar ni ordenar) y de comentarios de encuestas (con umbral de anonimato).
    Route::post('/ai/summaries/candidates/{candidate_id}', [AiController::class, 'summarizeCandidate'])->middleware('permission:ai.summaries.create');
    Route::post('/ai/summaries/surveys/{survey_id}/comments', [AiController::class, 'summarizeSurveyComments'])->middleware('permission:ai.summaries.create');
    // IAR-5 · PER-7 · Ayudante de planilla: explica los hallazgos ya detectados; no calcula ni decide.
    Route::post('/ai/summaries/payroll-periods/{period_id}', [AiController::class, 'summarizePayrollPeriod'])->middleware('permission:ai.summaries.create');
    // IAR-6 · IAR-7 · IAR-8 · Consulta en lenguaje natural con herramientas tipadas, explicación de métricas y catálogo de herramientas.
    Route::post('/ai/data-query', [AiController::class, 'dataQuery'])->middleware('permission:ai.conversations.query_data');
    Route::post('/ai/metrics/explain', [AiController::class, 'explainMetric'])->middleware('permission:ai.conversations.query_data');
    Route::get('/ai/tools', [AiController::class, 'tools'])->middleware('permission:ai.conversations.query_data');
});
