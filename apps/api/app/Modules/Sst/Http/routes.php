<?php

use App\Modules\Sst\Http\Controllers\CommitteeController as C;
use App\Modules\Sst\Http\Controllers\IncidentController as I;
use App\Modules\Sst\Http\Controllers\InspectionController as N;
use App\Modules\Sst\Http\Controllers\MedicalExamController as X;
use App\Modules\Sst\Http\Controllers\RecordController as R;
use App\Modules\Sst\Http\Controllers\RiskMatrixController as M;
use App\Modules\Sst\Http\Controllers\TrainingController as T;
use Illuminate\Support\Facades\Route;

Route::prefix('api/v1')->middleware(['api', 'auth:ayni'])->group(function (): void {
    // SST-1 · Incidentes, accidentes y enfermedades: cada paso del ciclo es una acción (regla 3, ME-35).
    Route::get('/sst/incidents', [I::class, 'index'])->middleware('permission:sst.incidents.view');
    Route::post('/sst/incidents', [I::class, 'store'])->middleware('permission:sst.incidents.create');
    Route::get('/sst/incidents/{id}', [I::class, 'show'])->middleware('permission:sst.incidents.view');
    Route::patch('/sst/incidents/{id}', [I::class, 'update'])->middleware('permission:sst.incidents.update');
    Route::delete('/sst/incidents/{id}', [I::class, 'destroy'])->middleware('permission:sst.incidents.update');
    Route::post('/sst/incidents/{id}/classify', [I::class, 'classify'])->middleware('permission:sst.incidents.update');
    Route::post('/sst/incidents/{id}/dismiss', [I::class, 'dismiss'])->middleware('permission:sst.incidents.update');
    Route::post('/sst/incidents/{id}/investigate', [I::class, 'investigate'])->middleware('permission:sst.incidents.investigate');
    Route::patch('/sst/incidents/{id}/investigation', [I::class, 'investigation'])->middleware('permission:sst.incidents.investigate');
    Route::post('/sst/incidents/{id}/define-measures', [I::class, 'defineMeasures'])->middleware('permission:sst.incidents.investigate');
    Route::post('/sst/incidents/{id}/close', [I::class, 'close'])->middleware('permission:sst.incidents.close');
    Route::post('/sst/incidents/{id}/authority-notification', [I::class, 'authorityNotification'])->middleware('permission:sst.incidents.update');
    Route::post('/sst/incidents/{id}/files', [I::class, 'attach'])->middleware('permission:sst.incidents.update');
    // RN-SST-12 · Reporte desde el portal o el celular, también anónimo.
    Route::post('/me/sst-incidents', [I::class, 'report'])->middleware('permission:sst.incidents.create');

    // SST-4 · Medidas correctivas con responsable, plazo, evidencia y verificación (ME-36).
    Route::get('/sst/corrective-actions', [I::class, 'actions'])->middleware('permission:sst.corrective_actions.view');
    Route::post('/sst/corrective-actions', [I::class, 'storeAction'])->middleware('permission:sst.corrective_actions.create');
    Route::get('/sst/corrective-actions/{id}', [I::class, 'action'])->middleware('permission:sst.corrective_actions.view');
    Route::patch('/sst/corrective-actions/{id}', [I::class, 'updateAction'])->middleware('permission:sst.corrective_actions.update');
    Route::post('/sst/corrective-actions/{id}/start', [I::class, 'start'])->middleware('permission:sst.corrective_actions.complete');
    Route::post('/sst/corrective-actions/{id}/execute', [I::class, 'execute'])->middleware('permission:sst.corrective_actions.complete');
    Route::post('/sst/corrective-actions/{id}/evidence', [I::class, 'evidence'])->middleware('permission:sst.corrective_actions.complete');
    Route::post('/sst/corrective-actions/{id}/verify', [I::class, 'verify'])->middleware('permission:sst.corrective_actions.verify');
    Route::post('/sst/corrective-actions/{id}/reject-verification', [I::class, 'rejectVerification'])->middleware('permission:sst.corrective_actions.verify');
    Route::post('/sst/corrective-actions/{id}/discard', [I::class, 'discard'])->middleware('permission:sst.corrective_actions.update');

    // SST-2 · Matriz IPERC con versiones.
    Route::get('/sst/iperc-methodology', [M::class, 'methodology'])->middleware('permission:sst.risks.view');
    Route::get('/sst/risk-matrices', [M::class, 'index'])->middleware('permission:sst.risks.view');
    Route::post('/sst/risk-matrices', [M::class, 'store'])->middleware('permission:sst.risks.create');
    Route::get('/sst/risk-matrices/{id}', [M::class, 'show'])->middleware('permission:sst.risks.view');
    Route::patch('/sst/risk-matrices/{id}', [M::class, 'update'])->middleware('permission:sst.risks.update');
    Route::get('/sst/risk-matrices/{id}/versions', [M::class, 'versions'])->middleware('permission:sst.risks.view');
    Route::post('/sst/risk-matrices/{id}/approve', [M::class, 'approve'])->middleware('permission:sst.risks.update');
    Route::post('/sst/risk-matrices/{id}/new-version', [M::class, 'newVersion'])->middleware('permission:sst.risks.create');

    // SST-3 · Inspecciones, listas de verificación y hallazgos.
    Route::get('/sst/checklist-templates', [N::class, 'templates'])->middleware('permission:sst.inspections.view');
    Route::post('/sst/checklist-templates', [N::class, 'storeTemplate'])->middleware('permission:sst.inspections.create');
    Route::get('/sst/checklist-templates/{id}', [N::class, 'template'])->middleware('permission:sst.inspections.view');
    Route::patch('/sst/checklist-templates/{id}', [N::class, 'updateTemplate'])->middleware('permission:sst.inspections.update');
    Route::post('/sst/checklist-templates/{id}/archive', [N::class, 'archiveTemplate'])->middleware('permission:sst.inspections.update');
    Route::get('/sst/inspections', [N::class, 'index'])->middleware('permission:sst.inspections.view');
    Route::post('/sst/inspections', [N::class, 'store'])->middleware('permission:sst.inspections.create');
    Route::get('/sst/inspections/{id}', [N::class, 'show'])->middleware('permission:sst.inspections.view');
    Route::patch('/sst/inspections/{id}', [N::class, 'update'])->middleware('permission:sst.inspections.update');
    Route::post('/sst/inspections/{id}/complete', [N::class, 'complete'])->middleware('permission:sst.inspections.close');
    Route::post('/sst/inspections/{id}/cancel', [N::class, 'cancel'])->middleware('permission:sst.inspections.update');
    Route::post('/sst/inspections/{id}/findings', [N::class, 'addFinding'])->middleware('permission:sst.inspections.update');
    Route::post('/sst/inspection-findings/{id}/photo', [N::class, 'findingPhoto'])->middleware('permission:sst.inspections.update');
    Route::post('/sst/inspection-findings/{id}/corrective-action', [N::class, 'findingAction'])->middleware('permission:sst.corrective_actions.create');

    // SST-5 · Exámenes médicos ocupacionales (salud: permiso por campo y registro de accesos).
    Route::get('/sst/medical-exams', [X::class, 'index'])->middleware('permission:sst.medical_exams.view');
    Route::post('/sst/medical-exams', [X::class, 'store'])->middleware('permission:sst.medical_exams.create');
    Route::get('/sst/medical-exams/{id}', [X::class, 'show'])->middleware('permission:sst.medical_exams.view');
    Route::patch('/sst/medical-exams/{id}', [X::class, 'update'])->middleware('permission:sst.medical_exams.update');
    Route::post('/sst/medical-exams/{id}/record', [X::class, 'record'])->middleware('permission:sst.medical_exams.update');
    Route::post('/sst/medical-exams/{id}/cancel', [X::class, 'cancel'])->middleware('permission:sst.medical_exams.update');
    Route::post('/sst/medical-exams/{id}/file', [X::class, 'uploadFile'])->middleware('permission:sst.medical_exams.update');
    Route::get('/sst/medical-exams/{id}/file', [X::class, 'downloadFile'])->middleware('permission:sst.medical_exams.view');
    Route::get('/sst/medical-fitness', [X::class, 'fitness'])->middleware('permission:sst.medical_exams.view_fitness');
    Route::get('/sst/medical-fitness/expiring', [X::class, 'expiring'])->middleware('permission:sst.medical_exams.view_fitness');

    // SST-6 · Capacitaciones, simulacros y plan anual (las capacitaciones y simulacros usan los permisos de
    // inspecciones; el plan anual, los del comité que lo aprueba).
    Route::get('/sst/trainings', [T::class, 'index'])->middleware('permission:sst.inspections.view');
    Route::post('/sst/trainings', [T::class, 'store'])->middleware('permission:sst.inspections.create');
    Route::get('/sst/trainings/{id}', [T::class, 'show'])->middleware('permission:sst.inspections.view');
    Route::patch('/sst/trainings/{id}', [T::class, 'update'])->middleware('permission:sst.inspections.update');
    Route::post('/sst/trainings/{id}/hold', [T::class, 'hold'])->middleware('permission:sst.inspections.update');
    Route::post('/sst/trainings/{id}/cancel', [T::class, 'cancel'])->middleware('permission:sst.inspections.update');
    Route::get('/sst/training-record', [T::class, 'record'])->middleware('permission:sst.inspections.view');
    Route::get('/sst/training-gaps', [T::class, 'gaps'])->middleware('permission:sst.inspections.view');
    Route::get('/sst/drills', [T::class, 'drills'])->middleware('permission:sst.inspections.view');
    Route::post('/sst/drills', [T::class, 'storeDrill'])->middleware('permission:sst.inspections.create');
    Route::get('/sst/programs', [T::class, 'programs'])->middleware('permission:sst.committees.view');
    Route::post('/sst/programs', [T::class, 'storeProgram'])->middleware('permission:sst.committees.create');
    Route::get('/sst/programs/{id}', [T::class, 'program'])->middleware('permission:sst.committees.view');
    Route::post('/sst/programs/{id}/approve', [T::class, 'approveProgram'])->middleware('permission:sst.committees.update');
    Route::post('/sst/programs/{id}/activities', [T::class, 'addActivity'])->middleware('permission:sst.committees.update');
    Route::post('/sst/program-activities/{id}/complete', [T::class, 'completeActivity'])->middleware('permission:sst.committees.update');

    // SST-7 · Comité o supervisor.
    Route::get('/sst/committee-requirement', [C::class, 'requirement'])->middleware('permission:sst.committees.view');
    Route::get('/sst/committees', [C::class, 'index'])->middleware('permission:sst.committees.view');
    Route::post('/sst/committees', [C::class, 'store'])->middleware('permission:sst.committees.create');
    Route::get('/sst/committees/{id}', [C::class, 'show'])->middleware('permission:sst.committees.view');
    Route::patch('/sst/committees/{id}', [C::class, 'update'])->middleware('permission:sst.committees.update');
    Route::post('/sst/committees/{id}/members', [C::class, 'addMember'])->middleware('permission:sst.committees.update');
    Route::post('/sst/committee-members/{id}/declare-vacancy', [C::class, 'declareVacancy'])->middleware('permission:sst.committees.update');

    // SST-11 · Sesiones, quórum y libro de actas (ME-47).
    Route::get('/sst/committee-meetings', [C::class, 'meetings'])->middleware('permission:sst.committee_meetings.view');
    Route::post('/sst/committee-meetings', [C::class, 'storeMeeting'])->middleware('permission:sst.committee_meetings.create');
    Route::get('/sst/committee-meetings/{id}', [C::class, 'meeting'])->middleware('permission:sst.committee_meetings.view');
    Route::patch('/sst/committee-meetings/{id}', [C::class, 'updateMeeting'])->middleware('permission:sst.committee_meetings.update');
    Route::post('/sst/committee-meetings/{id}/call', [C::class, 'callMeeting'])->middleware('permission:sst.committee_meetings.call');
    Route::post('/sst/committee-meetings/{id}/record-session', [C::class, 'recordSession'])->middleware('permission:sst.committee_meetings.record_session');
    Route::post('/sst/committee-meetings/{id}/record-no-quorum', [C::class, 'recordNoQuorum'])->middleware('permission:sst.committee_meetings.record_no_quorum');
    Route::post('/sst/committee-meetings/{id}/draft-minutes', [C::class, 'draftMinutes'])->middleware('permission:sst.committee_meetings.draft_minutes');
    Route::post('/sst/committee-meetings/{id}/sign-minutes', [C::class, 'signMinutes'])->middleware('permission:sst.committee_meetings.sign_minutes');
    Route::post('/sst/committee-meetings/{id}/cancel', [C::class, 'cancelMeeting'])->middleware('permission:sst.committee_meetings.cancel');

    // SST-10 · Proceso electoral (ME-46): cada etapa es una acción y deja asiento en el libro inalterable.
    Route::get('/sst/elections', [C::class, 'elections'])->middleware('permission:sst.elections.view');
    Route::post('/sst/elections', [C::class, 'storeElection'])->middleware('permission:sst.elections.create');
    Route::get('/sst/elections/{id}', [C::class, 'election'])->middleware('permission:sst.elections.view');
    Route::post('/sst/elections/{id}/communicate', [C::class, 'communicate'])->middleware('permission:sst.elections.communicate');
    Route::post('/sst/elections/{id}/call', [C::class, 'call'])->middleware('permission:sst.elections.call');
    Route::post('/sst/elections/{id}/form-board', [C::class, 'formBoard'])->middleware('permission:sst.elections.form_board');
    Route::post('/sst/elections/{id}/open-nominations', [C::class, 'openNominations'])->middleware('permission:sst.elections.open_nominations');
    Route::post('/sst/elections/{id}/candidates', [C::class, 'registerCandidate'])->middleware('permission:sst.elections.open_nominations');
    Route::post('/sst/elections/{id}/publish-candidates', [C::class, 'publishCandidates'])->middleware('permission:sst.elections.publish_candidates');
    Route::post('/sst/elections/{id}/open-voting', [C::class, 'openVoting'])->middleware('permission:sst.elections.open_voting');
    Route::post('/sst/elections/{id}/votes', [C::class, 'vote'])->middleware('permission:sst.elections.vote');
    Route::post('/sst/elections/{id}/count', [C::class, 'count'])->middleware('permission:sst.elections.count');
    Route::post('/sst/elections/{id}/proclaim', [C::class, 'proclaim'])->middleware('permission:sst.elections.proclaim');
    Route::post('/sst/elections/{id}/install', [C::class, 'install'])->middleware('permission:sst.elections.install');
    Route::post('/sst/elections/{id}/annul', [C::class, 'annul'])->middleware('permission:sst.elections.annul');
    Route::get('/me/sst-elections', [C::class, 'myElections'])->middleware('permission:sst.elections.vote');

    // SST-8 · Registros obligatorios y sus fuentes · SST-9 · tablero.
    Route::get('/sst/records', [R::class, 'catalog'])->middleware('permission:sst.records.export');
    Route::get('/sst/records/download', [R::class, 'download'])->middleware('permission:sst.records.export');
    Route::get('/sst/agent-monitorings', [R::class, 'monitorings'])->middleware('permission:sst.inspections.view');
    Route::post('/sst/agent-monitorings', [R::class, 'storeMonitoring'])->middleware('permission:sst.inspections.create');
    Route::get('/sst/audits', [R::class, 'audits'])->middleware('permission:sst.inspections.view');
    Route::post('/sst/audits', [R::class, 'storeAudit'])->middleware('permission:sst.inspections.create');
    Route::get('/sst/safety-equipment', [R::class, 'equipment'])->middleware('permission:sst.inspections.view');
    Route::post('/sst/safety-equipment', [R::class, 'storeEquipment'])->middleware('permission:sst.inspections.create');
    Route::get('/sst/dashboard', [R::class, 'dashboard'])->middleware('permission:sst.incidents.view');
});
