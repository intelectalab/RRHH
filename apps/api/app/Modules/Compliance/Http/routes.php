<?php

use App\Modules\Compliance\Http\Controllers\ComplianceController as C;
use Illuminate\Support\Facades\Route;

Route::prefix('api/v1')->middleware(['api', 'auth:ayni'])->group(function (): void {
    // CUM-1 · CUM-2 · CUM-3 · Catálogo de obligaciones, tablero con semáforo, responsables y evidencias.
    Route::get('/compliance/obligation-templates', [C::class, 'templates'])->middleware('permission:compliance.obligations.view');
    Route::get('/compliance/board', [C::class, 'board'])->middleware('permission:compliance.obligations.view');
    Route::post('/compliance/evaluations', [C::class, 'evaluate'])->middleware('permission:compliance.obligations.reevaluate');
    Route::get('/compliance/obligations', [C::class, 'obligations'])->middleware('permission:compliance.obligations.view');
    Route::get('/compliance/obligations/{id}', [C::class, 'obligation'])->middleware('permission:compliance.obligations.view');
    Route::patch('/compliance/obligations/{id}', [C::class, 'updateObligation'])->middleware('permission:compliance.obligations.update');
    Route::post('/compliance/obligations/{id}/attach-evidence', [C::class, 'attachEvidence'])->middleware('permission:compliance.obligations.attach_evidence');
    Route::post('/compliance/obligations/{id}/reevaluate', [C::class, 'reevaluate'])->middleware('permission:compliance.obligations.reevaluate');
    // CUM-4 · CUM-5 · Pólizas Vida Ley y SCTR; cuota de discapacidad y lactario.
    Route::get('/compliance/indicators', [C::class, 'indicators'])->middleware('permission:compliance.obligations.view');
    Route::get('/legal-entities/{id}/insurance-gaps', [C::class, 'insuranceGaps'])->middleware('permission:compliance.obligations.view');

    // CUM-6 · Expediente de inspección.
    Route::get('/compliance/inspection-files', [C::class, 'inspectionFiles'])->middleware('permission:compliance.inspection_files.view');
    Route::post('/compliance/inspection-files', [C::class, 'storeInspectionFile'])->middleware('permission:compliance.inspection_files.create');
    Route::get('/compliance/inspection-files/{id}', [C::class, 'inspectionFile'])->middleware('permission:compliance.inspection_files.view');
    Route::get('/compliance/inspection-files/{id}/download-link', [C::class, 'inspectionFileLink'])->middleware('permission:compliance.inspection_files.view');

    // CUM-7 · Casilla electrónica (ME-45), revisión diaria y plazos legales.
    Route::get('/compliance/sunafil-notices', [C::class, 'notices'])->middleware('permission:compliance.notices.view');
    Route::post('/compliance/sunafil-notices', [C::class, 'storeNotice'])->middleware('permission:compliance.notices.create');
    Route::get('/compliance/sunafil-notices/{id}', [C::class, 'notice'])->middleware('permission:compliance.notices.view');
    Route::patch('/compliance/sunafil-notices/{id}', [C::class, 'updateNotice'])->middleware('permission:compliance.notices.update');
    Route::post('/compliance/sunafil-notices/{id}/assign', [C::class, 'assignNotice'])->middleware('permission:compliance.notices.assign');
    Route::post('/compliance/sunafil-notices/{id}/prepare', [C::class, 'prepareNotice'])->middleware('permission:compliance.notices.update');
    Route::post('/compliance/sunafil-notices/{id}/answer', [C::class, 'answerNotice'])->middleware('permission:compliance.notices.answer');
    Route::post('/compliance/sunafil-notices/{id}/close', [C::class, 'closeNotice'])->middleware('permission:compliance.notices.close');
    Route::get('/compliance/mailbox-checks', [C::class, 'mailboxChecks'])->middleware('permission:compliance.notices.view');
    Route::post('/compliance/mailbox-checks', [C::class, 'storeMailboxCheck'])->middleware('permission:compliance.notices.update');
    Route::get('/compliance/deadlines', [C::class, 'deadlinesIndex'])->middleware('permission:compliance.deadlines.view');
    Route::get('/compliance/deadlines/{id}', [C::class, 'deadline'])->middleware('permission:compliance.deadlines.view');

    // CUM-8 · Libro inalterable, verificación, ancla y exportación de evidencia.
    Route::get('/compliance/ledger-entries', [C::class, 'ledgerEntries'])->middleware('permission:compliance.ledger.view');
    Route::get('/compliance/ledger-entries/{id}', [C::class, 'ledgerEntry'])->middleware('permission:compliance.ledger.view');
    Route::post('/compliance/ledger/verify', [C::class, 'verifyLedger'])->middleware('permission:compliance.ledger.verify');
    Route::post('/compliance/ledger/anchors', [C::class, 'anchorLedger'])->middleware('permission:compliance.ledger.verify');
    Route::get('/compliance/evidence-exports', [C::class, 'evidenceExports'])->middleware('permission:compliance.evidence_exports.view');
    Route::post('/compliance/evidence-exports', [C::class, 'storeEvidenceExport'])->middleware('permission:compliance.evidence_exports.create');
    Route::get('/compliance/evidence-exports/{id}', [C::class, 'evidenceExport'])->middleware('permission:compliance.evidence_exports.view');
    Route::get('/compliance/evidence-exports/{id}/download-link', [C::class, 'evidenceExportLink'])->middleware('permission:compliance.evidence_exports.view');
});
