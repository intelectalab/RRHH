<?php

use App\Modules\Grievances\Http\Controllers\ComplaintChannelController;
use App\Modules\Grievances\Http\Controllers\DisciplinaryCaseController;
use App\Modules\Grievances\Http\Controllers\GrievanceController;
use App\Modules\Grievances\Http\Controllers\HarassmentCommitteeController;
use App\Modules\Grievances\Http\Controllers\PublicGrievanceController;
use App\Shared\Http\Middleware\EnsureIdempotency;
use Illuminate\Support\Facades\Route;

$uuid = '[0-9a-fA-F-]{36}';

Route::prefix('api/v1')->middleware(['api', 'auth:ayni'])->group(function () use ($uuid): void {
    // DEN-1 · RN-DEN-12 · Canales y denuncias recibidas por un tercero.
    Route::get('/complaint-channels', [ComplaintChannelController::class, 'index'])->middleware('permission:grievances.settings.update');
    Route::post('/complaint-channels', [ComplaintChannelController::class, 'store'])->middleware('permission:grievances.settings.update');
    Route::patch('/complaint-channels/{id}', [ComplaintChannelController::class, 'update'])->middleware('permission:grievances.settings.update');
    Route::post('/complaint-channels/{id}/complaints', [ComplaintChannelController::class, 'thirdParty'])->middleware('permission:grievances.cases.admit');

    // DEN-4 a DEN-8 · Casos: solo receptores e investigadores asignados no mencionados (RN-DEN-03 · RN-DEN-04).
    Route::get('/grievance-statistics', [GrievanceController::class, 'statistics'])->middleware('permission:grievances.statistics.view');
    Route::get('/grievances', [GrievanceController::class, 'index'])->middleware('permission:grievances.cases.view');
    Route::get('/grievances/{id}', [GrievanceController::class, 'show'])->middleware('permission:grievances.cases.view');
    foreach (['admit', 'dismiss', 'assign', 'add-protection-measure', 'offer-care', 'refer-to-committee', 'start-investigation', 'issue-report', 'decide', 'resolve', 'close'] as $action) {
        Route::post("/grievances/{id}/{$action}", [GrievanceController::class, 'action'])->defaults('action', $action)
            ->middleware('permission:grievances.cases.'.str_replace('-', '_', $action));
    }
    Route::post('/grievances/{id}/involved-people', [GrievanceController::class, 'involvedPeople'])->middleware('permission:grievances.cases.investigate');
    Route::post('/grievances/{id}/proceedings', [GrievanceController::class, 'proceedings'])->middleware('permission:grievances.cases.investigate');
    Route::get('/grievances/{id}/messages', [GrievanceController::class, 'messages'])->middleware('permission:grievances.cases.view');
    Route::post('/grievances/{id}/messages', [GrievanceController::class, 'sendMessage'])->middleware('permission:grievances.cases.investigate');
    Route::get('/grievances/{id}/attachments/{attachment_id}', [GrievanceController::class, 'attachment'])->middleware('permission:grievances.cases.view');
    Route::post('/grievances/{id}/protection-measures/{measure_id}/implement', [GrievanceController::class, 'implementMeasure'])->middleware('permission:grievances.cases.add_protection_measure');
    Route::get('/grievances/{id}/ledger', [GrievanceController::class, 'ledger'])->middleware('permission:grievances.cases.view');
    Route::get('/grievances/{id}/authority-communications/{communication_id}/document', [GrievanceController::class, 'communicationDocument'])->middleware('permission:grievances.cases.view');
    Route::post('/grievances/{id}/authority-communications/{communication_id}/register', [GrievanceController::class, 'registerCommunication'])->middleware('permission:grievances.cases.investigate');

    // DEN-7 · Comité o delegado y capacitación.
    Route::get('/harassment-committees/requirement', [HarassmentCommitteeController::class, 'requirement'])->middleware('permission:grievances.harassment_committees.view');
    Route::get('/harassment-prevention-training', [HarassmentCommitteeController::class, 'training'])->middleware('permission:grievances.harassment_committees.view');
    Route::get('/harassment-committees', [HarassmentCommitteeController::class, 'index'])->middleware('permission:grievances.harassment_committees.view');
    Route::post('/harassment-committees', [HarassmentCommitteeController::class, 'store'])->middleware('permission:grievances.harassment_committees.create');
    Route::get('/harassment-committees/{id}', [HarassmentCommitteeController::class, 'show'])->where('id', $uuid)->middleware('permission:grievances.harassment_committees.view');
    Route::patch('/harassment-committees/{id}', [HarassmentCommitteeController::class, 'update'])->where('id', $uuid)->middleware('permission:grievances.harassment_committees.update');

    // DIS-1 a DIS-4 · Casos disciplinarios.
    Route::get('/disciplinary-fault-types', [DisciplinaryCaseController::class, 'faultTypes'])->middleware('permission:discipline.cases.view');
    Route::post('/disciplinary-fault-types', [DisciplinaryCaseController::class, 'storeFaultType'])->middleware('permission:discipline.cases.update');
    Route::patch('/disciplinary-fault-types/{id}', [DisciplinaryCaseController::class, 'updateFaultType'])->middleware('permission:discipline.cases.update');
    Route::get('/disciplinary-cases', [DisciplinaryCaseController::class, 'index'])->middleware('permission:discipline.cases.view');
    Route::post('/disciplinary-cases', [DisciplinaryCaseController::class, 'store'])->middleware('permission:discipline.cases.create');
    Route::get('/disciplinary-cases/{id}', [DisciplinaryCaseController::class, 'show'])->middleware('permission:discipline.cases.view');
    Route::patch('/disciplinary-cases/{id}', [DisciplinaryCaseController::class, 'update'])->middleware('permission:discipline.cases.update');
    Route::post('/disciplinary-cases/{id}/notify', [DisciplinaryCaseController::class, 'notify'])->middleware('permission:discipline.cases.notify');
    Route::post('/disciplinary-cases/{id}/record-statement', [DisciplinaryCaseController::class, 'recordStatement'])->middleware('permission:discipline.cases.record_statement');
    Route::post('/disciplinary-cases/{id}/resolve', [DisciplinaryCaseController::class, 'resolve'])->middleware('permission:discipline.cases.resolve');
    Route::post('/disciplinary-cases/{id}/notify-measure', [DisciplinaryCaseController::class, 'notifyMeasure'])->middleware('permission:discipline.cases.notify');
    Route::post('/disciplinary-cases/{id}/archive', [DisciplinaryCaseController::class, 'archive'])->middleware('permission:discipline.cases.update');
    Route::post('/disciplinary-cases/{id}/close', [DisciplinaryCaseController::class, 'close'])->middleware('permission:discipline.cases.close');
    Route::get('/employments/{employment_id}/disciplinary-history', [DisciplinaryCaseController::class, 'history'])->middleware('permission:discipline.cases.view');
    Route::get('/disciplinary-reports', [DisciplinaryCaseController::class, 'reports'])->middleware('permission:discipline.cases.report');
    Route::post('/disciplinary-reports', [DisciplinaryCaseController::class, 'report'])->middleware('permission:discipline.cases.report');
    Route::get('/me/disciplinary-cases', [DisciplinaryCaseController::class, 'mine'])->middleware('permission:discipline.cases.submit_defense');
    Route::post('/me/disciplinary-cases/{id}/defense', [DisciplinaryCaseController::class, 'defense'])->middleware('permission:discipline.cases.submit_defense');
});

// DEN-1 · DEN-2 · DEN-3 · Canal público sin sesión. Sin idempotencia (guardaría la respuesta con el código) ni el límite
// general por IP: un límite propio con la huella del día (GrievancesServiceProvider).
Route::prefix('api/v1/public')->middleware(['api', 'throttle:grievances-public'])
    ->withoutMiddleware([EnsureIdempotency::class, 'throttle:ayni-api'])->group(function (): void {
        Route::get('/grievance-channels/{slug}', [PublicGrievanceController::class, 'show']);
        Route::post('/grievance-channels/{slug}/complaints', [PublicGrievanceController::class, 'submit']);
        Route::post('/grievance-channels/{slug}/track', [PublicGrievanceController::class, 'track']);
        Route::post('/grievance-channels/{slug}/messages', [PublicGrievanceController::class, 'reply']);
    });
