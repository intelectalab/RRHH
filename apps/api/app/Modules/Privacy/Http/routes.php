<?php

use App\Modules\Privacy\Http\Controllers\MePrivacyController as M;
use App\Modules\Privacy\Http\Controllers\PrivacyController as P;
use App\Modules\Privacy\Http\Controllers\PublicPrivacyController;
use App\Shared\Http\Middleware\EnsureIdempotency;
use Illuminate\Support\Facades\Route;

Route::prefix('api/v1')->middleware(['api', 'auth:ayni'])->group(function (): void {
    // PRI-1 · PRI-3 · Finalidades de tratamiento y textos de consentimiento versionados.
    Route::get('/privacy/purposes', [P::class, 'purposes'])->middleware('permission:privacy.processing_register.view');
    Route::post('/privacy/purposes', [P::class, 'storePurpose'])->middleware('permission:privacy.processing_register.update');
    Route::patch('/privacy/purposes/{id}', [P::class, 'updatePurpose'])->middleware('permission:privacy.processing_register.update');
    Route::get('/privacy/consent-texts', [P::class, 'texts'])->middleware('permission:privacy.consents.view');
    Route::post('/privacy/consent-texts', [P::class, 'storeText'])->middleware('permission:privacy.consents.configure');
    Route::patch('/privacy/consent-texts/{id}', [P::class, 'updateText'])->middleware('permission:privacy.consents.configure');
    Route::post('/privacy/consent-texts/{id}/publish', [P::class, 'publishText'])->middleware('permission:privacy.consents.configure');

    // PRI-1 · Consentimientos: revocar es una acción (regla 3) y detiene el tratamiento.
    Route::get('/privacy/consents', [P::class, 'consents'])->middleware('permission:privacy.consents.view');
    Route::post('/privacy/consents', [P::class, 'storeConsent'])->middleware('permission:privacy.consents.configure');
    Route::get('/privacy/consents/{id}', [P::class, 'consent'])->middleware('permission:privacy.consents.view');
    Route::post('/privacy/consents/{id}/revoke', [P::class, 'revokeConsent'])->middleware('permission:privacy.consents.configure');

    // PRI-2 · ME-39 · Solicitudes de derechos.
    Route::get('/privacy/subject-requests', [P::class, 'requests'])->middleware('permission:privacy.subject_requests.view');
    Route::post('/privacy/subject-requests', [P::class, 'storeRequest'])->middleware('permission:privacy.subject_requests.create');
    Route::get('/privacy/subject-requests/{id}', [P::class, 'request'])->middleware('permission:privacy.subject_requests.view');
    Route::patch('/privacy/subject-requests/{id}', [P::class, 'updateRequest'])->middleware('permission:privacy.subject_requests.update');
    Route::post('/privacy/subject-requests/{id}/verify-identity', [P::class, 'verifyIdentity'])->middleware('permission:privacy.subject_requests.update');
    Route::post('/privacy/subject-requests/{id}/admit', [P::class, 'admitRequest'])->middleware('permission:privacy.subject_requests.update');
    Route::post('/privacy/subject-requests/{id}/resolve', [P::class, 'resolveRequest'])->middleware('permission:privacy.subject_requests.resolve');
    Route::post('/privacy/subject-requests/{id}/reject', [P::class, 'rejectRequest'])->middleware('permission:privacy.subject_requests.reject');
    Route::post('/privacy/subject-requests/{id}/close', [P::class, 'closeRequest'])->middleware('permission:privacy.subject_requests.update');
    Route::post('/privacy/subject-requests/{id}/export', [P::class, 'exportRequest'])->middleware('permission:privacy.subject_requests.resolve');

    // PRI-3 · Bancos de datos, encargados y transferencias, oficial de datos e inventario.
    Route::get('/privacy/data-banks', [P::class, 'banks'])->middleware('permission:privacy.processing_register.view');
    Route::post('/privacy/data-banks', [P::class, 'storeBank'])->middleware('permission:privacy.processing_register.update');
    Route::patch('/privacy/data-banks/{id}', [P::class, 'updateBank'])->middleware('permission:privacy.processing_register.update');
    Route::post('/privacy/data-banks/{id}/register', [P::class, 'registerBank'])->middleware('permission:privacy.processing_register.update');
    Route::post('/privacy/data-banks/{id}/cancel', [P::class, 'cancelBank'])->middleware('permission:privacy.processing_register.update');
    Route::get('/privacy/processors', [P::class, 'processors'])->middleware('permission:privacy.processing_register.view');
    Route::post('/privacy/processors', [P::class, 'storeProcessor'])->middleware('permission:privacy.processing_register.update');
    Route::patch('/privacy/processors/{id}', [P::class, 'updateProcessor'])->middleware('permission:privacy.processing_register.update');
    Route::post('/privacy/processors/{id}/end', [P::class, 'endProcessor'])->middleware('permission:privacy.processing_register.update');
    Route::get('/privacy/officers', [P::class, 'officers'])->middleware('permission:privacy.processing_register.view');
    Route::post('/privacy/officers', [P::class, 'storeOfficer'])->middleware('permission:privacy.processing_register.update');
    Route::post('/privacy/officers/{id}/end', [P::class, 'endOfficer'])->middleware('permission:privacy.processing_register.update');
    Route::get('/privacy/inventory', [P::class, 'inventory'])->middleware('permission:privacy.processing_register.view');

    // PRI-4 · Incidentes de seguridad de datos.
    Route::get('/privacy/incidents', [P::class, 'incidents'])->middleware('permission:privacy.incidents.view');
    Route::post('/privacy/incidents', [P::class, 'storeIncident'])->middleware('permission:privacy.incidents.create');
    Route::get('/privacy/incidents/{id}', [P::class, 'incident'])->middleware('permission:privacy.incidents.view');
    Route::patch('/privacy/incidents/{id}', [P::class, 'updateIncident'])->middleware('permission:privacy.incidents.update');
    Route::post('/privacy/incidents/{id}/contain', [P::class, 'containIncident'])->middleware('permission:privacy.incidents.contain');
    Route::post('/privacy/incidents/{id}/mark-notified', [P::class, 'notifyIncident'])->middleware('permission:privacy.incidents.mark_notified');
    Route::post('/privacy/incidents/{id}/close', [P::class, 'closeIncident'])->middleware('permission:privacy.incidents.close');
    Route::post('/privacy/incidents/{id}/receipt', [P::class, 'incidentReceipt'])->middleware('permission:privacy.incidents.mark_notified');

    // PRI-5 · Evaluaciones de impacto versionadas.
    Route::get('/privacy/impact-assessments', [P::class, 'assessments'])->middleware('permission:privacy.impact_assessments.view');
    Route::post('/privacy/impact-assessments', [P::class, 'storeAssessment'])->middleware('permission:privacy.impact_assessments.update');
    Route::get('/privacy/impact-assessments/{id}', [P::class, 'assessment'])->middleware('permission:privacy.impact_assessments.view');
    Route::patch('/privacy/impact-assessments/{id}', [P::class, 'updateAssessment'])->middleware('permission:privacy.impact_assessments.update');
    Route::post('/privacy/impact-assessments/{id}/submit', [P::class, 'submitAssessment'])->middleware('permission:privacy.impact_assessments.update');
    Route::post('/privacy/impact-assessments/{id}/approve', [P::class, 'approveAssessment'])->middleware('permission:privacy.impact_assessments.approve');
    Route::post('/privacy/impact-assessments/{id}/reject', [P::class, 'rejectAssessment'])->middleware('permission:privacy.impact_assessments.approve');
    Route::post('/privacy/impact-assessments/{id}/new-version', [P::class, 'newAssessmentVersion'])->middleware('permission:privacy.impact_assessments.update');

    // PRI-6 · Retención: políticas, simulación y aprobación, informes, retenciones por litigio y anonimización.
    Route::get('/privacy/retention-types', [P::class, 'retentionTypes'])->middleware('permission:privacy.retention_policies.view');
    Route::get('/privacy/retention-policies', [P::class, 'policies'])->middleware('permission:privacy.retention_policies.view');
    Route::post('/privacy/retention-policies', [P::class, 'storePolicy'])->middleware('permission:privacy.retention_policies.create');
    Route::get('/privacy/retention-policies/{id}', [P::class, 'policy'])->middleware('permission:privacy.retention_policies.view');
    Route::patch('/privacy/retention-policies/{id}', [P::class, 'updatePolicy'])->middleware('permission:privacy.retention_policies.update');
    Route::post('/privacy/retention-policies/{id}/retire', [P::class, 'retirePolicy'])->middleware('permission:privacy.retention_policies.update');
    Route::post('/privacy/retention-policies/{id}/simulate', [P::class, 'simulatePolicy'])->middleware('permission:privacy.retention_policies.execute');
    Route::get('/privacy/retention-runs', [P::class, 'runs'])->middleware('permission:privacy.retention_policies.view');
    Route::get('/privacy/retention-runs/{id}', [P::class, 'run'])->middleware('permission:privacy.retention_policies.view');
    Route::post('/privacy/retention-runs/{id}/approve', [P::class, 'approveRun'])->middleware('permission:privacy.retention_policies.execute');
    Route::get('/privacy/legal-holds', [P::class, 'holds'])->middleware('permission:privacy.retention_policies.view');
    Route::post('/privacy/legal-holds', [P::class, 'storeHold'])->middleware('permission:privacy.retention_policies.update');
    Route::post('/privacy/legal-holds/{id}/release', [P::class, 'releaseHold'])->middleware('permission:privacy.retention_policies.update');
    Route::post('/privacy/people/{person_id}/anonymize', [P::class, 'anonymizePerson'])->middleware('permission:privacy.people.anonymize');

    // PRI-7 · Historial de accesos a los datos de una persona.
    Route::get('/privacy/people/{person_id}/access-log', [P::class, 'accessLog'])->middleware('permission:privacy.people.view_access_log');

    // Portal: mis consentimientos, mis solicitudes y mis datos.
    Route::get('/me/privacy/consents', [M::class, 'consents'])->middleware('permission:privacy.consents.view');
    Route::post('/me/privacy/consents', [M::class, 'grant'])->middleware('permission:privacy.consents.create');
    Route::post('/me/privacy/consents/{id}/revoke', [M::class, 'revoke'])->middleware('permission:privacy.consents.revoke');
    Route::get('/me/privacy/requests', [M::class, 'requests'])->middleware('permission:privacy.subject_requests.create');
    Route::post('/me/privacy/requests', [M::class, 'storeRequest'])->middleware('permission:privacy.subject_requests.create');
    Route::get('/me/privacy/data', [M::class, 'data'])->middleware('permission:privacy.subject_requests.create');
});

// PRI-2 · Formulario público de derechos (sin sesión): límite propio por huella diaria, sin la idempotencia general.
Route::prefix('api/v1/public')->middleware(['api', 'throttle:privacy-public'])
    ->withoutMiddleware([EnsureIdempotency::class, 'throttle:ayni-api'])->group(function (): void {
        Route::post('/privacy-requests', [PublicPrivacyController::class, 'submit']);
        Route::post('/privacy-requests/track', [PublicPrivacyController::class, 'track']);
    });
