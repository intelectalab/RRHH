<?php

namespace App\Modules\Privacy\Http\Controllers;

use App\Modules\Privacy\Application\AccessLog;
use App\Modules\Privacy\Application\Consents;
use App\Modules\Privacy\Application\ImpactAssessments;
use App\Modules\Privacy\Application\Incidents;
use App\Modules\Privacy\Application\ProcessingRegister;
use App\Modules\Privacy\Application\Retention;
use App\Modules\Privacy\Application\SubjectRequests;
use App\Modules\Privacy\Domain\ImpactAssessmentStateMachine as IA;
use App\Modules\Privacy\Domain\PrivacyIncidentStateMachine as PI;
use App\Modules\Privacy\Domain\SubjectRequestStateMachine as SR;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * PRI-1 a PRI-7 · Gestión de privacidad: finalidades y consentimientos, solicitudes de derechos, registro de
 * tratamientos, incidentes, evaluaciones de impacto, retención y el historial de accesos a los datos de una persona.
 */
final class PrivacyController extends PrivacyBaseController
{
    public function __construct(
        private readonly Consents $consents,
        private readonly SubjectRequests $requests,
        private readonly ProcessingRegister $register,
        private readonly Incidents $incidents,
        private readonly ImpactAssessments $assessments,
        private readonly Retention $retention,
        private readonly AccessLog $accessLog,
    ) {}

    // ---- PRI-1 · Finalidades, textos y consentimientos ----

    public function purposes(): JsonResponse
    {
        return $this->many($this->consents->purposes());
    }

    public function storePurpose(Request $request): JsonResponse
    {
        return $this->one($this->consents->createPurpose($request->all()), 201);
    }

    public function updatePurpose(Request $request, string $id): JsonResponse
    {
        return $this->one($this->consents->updatePurpose($id, $request->all()));
    }

    public function texts(Request $request): JsonResponse
    {
        return $this->many($this->consents->texts($this->filters($request)));
    }

    public function storeText(Request $request): JsonResponse
    {
        return $this->one($this->consents->createText($this->userId($request), $request->all()), 201);
    }

    public function updateText(Request $request, string $id): JsonResponse
    {
        return $this->one($this->consents->updateText($id, $request->all()));
    }

    public function publishText(Request $request, string $id): JsonResponse
    {
        return $this->one($this->consents->publishText($this->userId($request), $id));
    }

    public function consents(Request $request): JsonResponse
    {
        return $this->many($this->consents->list($this->userId($request), $this->filters($request)));
    }

    public function consent(Request $request, string $id): JsonResponse
    {
        return $this->one($this->consents->show($this->userId($request), $id));
    }

    public function storeConsent(Request $request): JsonResponse
    {
        return $this->one($this->consents->record($this->userId($request), $request->all()), 201);
    }

    public function revokeConsent(Request $request, string $id): JsonResponse
    {
        return $this->one($this->consents->revoke($this->userId($request), $id, $this->reason($request)));
    }

    // ---- PRI-2 · Solicitudes de derechos ----

    public function requests(Request $request): JsonResponse
    {
        return $this->many($this->requests->list($this->userId($request), $this->filters($request)));
    }

    public function storeRequest(Request $request): JsonResponse
    {
        return $this->one($this->requests->create($this->userId($request), $request->all()), 201);
    }

    public function request(Request $request, string $id): JsonResponse
    {
        return $this->one($this->requests->show($this->userId($request), $id));
    }

    public function updateRequest(Request $request, string $id): JsonResponse
    {
        return $this->one($this->requests->update($this->userId($request), $id, $request->all()));
    }

    public function verifyIdentity(Request $request, string $id): JsonResponse
    {
        return $this->one($this->requests->act($this->userId($request), $id, SR::VERIFY_IDENTITY, $request->all()));
    }

    public function admitRequest(Request $request, string $id): JsonResponse
    {
        return $this->one($this->requests->act($this->userId($request), $id, SR::ADMIT, $request->all()));
    }

    public function resolveRequest(Request $request, string $id): JsonResponse
    {
        return $this->one($this->requests->act($this->userId($request), $id, SR::RESOLVE, $request->all()));
    }

    public function rejectRequest(Request $request, string $id): JsonResponse
    {
        return $this->one($this->requests->act($this->userId($request), $id, SR::REJECT, $request->all()));
    }

    public function closeRequest(Request $request, string $id): JsonResponse
    {
        return $this->one($this->requests->act($this->userId($request), $id, SR::CLOSE, $request->all()));
    }

    public function exportRequest(Request $request, string $id): JsonResponse
    {
        return $this->one($this->requests->exportData($this->userId($request), $id), 201);
    }

    // ---- PRI-3 · Registro de tratamientos ----

    public function banks(): JsonResponse
    {
        return $this->many($this->register->banks());
    }

    public function storeBank(Request $request): JsonResponse
    {
        return $this->one($this->register->createBank($request->all()), 201);
    }

    public function updateBank(Request $request, string $id): JsonResponse
    {
        return $this->one($this->register->updateBank($id, $request->all()));
    }

    public function registerBank(Request $request, string $id): JsonResponse
    {
        return $this->one($this->register->registerBank($id, $request->all()));
    }

    public function cancelBank(Request $request, string $id): JsonResponse
    {
        return $this->one($this->register->cancelBank($id, $this->reason($request)));
    }

    public function processors(): JsonResponse
    {
        return $this->many($this->register->processors());
    }

    public function storeProcessor(Request $request): JsonResponse
    {
        return $this->one($this->register->createProcessor($request->all()), 201);
    }

    public function updateProcessor(Request $request, string $id): JsonResponse
    {
        return $this->one($this->register->updateProcessor($id, $request->all()));
    }

    public function endProcessor(string $id): JsonResponse
    {
        return $this->one($this->register->endProcessor($id));
    }

    public function officers(): JsonResponse
    {
        return $this->many($this->register->officers());
    }

    public function storeOfficer(Request $request): JsonResponse
    {
        return $this->one($this->register->appointOfficer($request->all()), 201);
    }

    public function endOfficer(Request $request, string $id): JsonResponse
    {
        $on = $request->input('ended_on');

        return $this->one($this->register->endOfficer($id, is_string($on) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $on) ? $on : null));
    }

    public function inventory(): JsonResponse
    {
        return $this->one($this->register->inventory());
    }

    // ---- PRI-4 · Incidentes ----

    public function incidents(Request $request): JsonResponse
    {
        return $this->many($this->incidents->list($this->filters($request)));
    }

    public function storeIncident(Request $request): JsonResponse
    {
        return $this->one($this->incidents->create($this->userId($request), $request->all()), 201);
    }

    public function incident(string $id): JsonResponse
    {
        return $this->one($this->incidents->show($id));
    }

    public function updateIncident(Request $request, string $id): JsonResponse
    {
        return $this->one($this->incidents->update($id, $request->all()));
    }

    public function containIncident(Request $request, string $id): JsonResponse
    {
        return $this->one($this->incidents->act($id, PI::CONTAIN, $request->all()));
    }

    public function notifyIncident(Request $request, string $id): JsonResponse
    {
        return $this->one($this->incidents->act($id, PI::MARK_NOTIFIED, $request->all()));
    }

    public function closeIncident(Request $request, string $id): JsonResponse
    {
        return $this->one($this->incidents->act($id, PI::CLOSE, $request->all()));
    }

    public function incidentReceipt(Request $request, string $id): JsonResponse
    {
        return $this->one($this->incidents->attachReceipt($this->userId($request), $id, $request->file('file')));
    }

    // ---- PRI-5 · Evaluaciones de impacto ----

    public function assessments(Request $request): JsonResponse
    {
        return $this->many($this->assessments->list($this->filters($request)));
    }

    public function storeAssessment(Request $request): JsonResponse
    {
        return $this->one($this->assessments->create($this->userId($request), $request->all()), 201);
    }

    public function assessment(string $id): JsonResponse
    {
        return $this->one($this->assessments->show($id));
    }

    public function updateAssessment(Request $request, string $id): JsonResponse
    {
        return $this->one($this->assessments->update($id, $request->all()));
    }

    public function submitAssessment(Request $request, string $id): JsonResponse
    {
        return $this->one($this->assessments->act($this->userId($request), $id, IA::SUBMIT, $request->all()));
    }

    public function approveAssessment(Request $request, string $id): JsonResponse
    {
        return $this->one($this->assessments->act($this->userId($request), $id, IA::APPROVE, $request->all()));
    }

    public function rejectAssessment(Request $request, string $id): JsonResponse
    {
        return $this->one($this->assessments->act($this->userId($request), $id, IA::REJECT, $request->all()));
    }

    public function newAssessmentVersion(Request $request, string $id): JsonResponse
    {
        return $this->one($this->assessments->newVersion($this->userId($request), $id), 201);
    }

    // ---- PRI-6 · Retención ----

    public function retentionTypes(): JsonResponse
    {
        return $this->many($this->retention->types());
    }

    public function policies(Request $request): JsonResponse
    {
        return $this->many($this->retention->policies($this->filters($request)));
    }

    public function storePolicy(Request $request): JsonResponse
    {
        return $this->one($this->retention->createPolicy($request->all()), 201);
    }

    public function policy(string $id): JsonResponse
    {
        return $this->one($this->retention->policy($id));
    }

    public function updatePolicy(Request $request, string $id): JsonResponse
    {
        return $this->one($this->retention->updatePolicy($id, $request->all()));
    }

    public function retirePolicy(string $id): JsonResponse
    {
        return $this->one($this->retention->retire($id));
    }

    public function simulatePolicy(Request $request, string $id): JsonResponse
    {
        return $this->one($this->retention->simulate($this->userId($request), $id), 201);
    }

    public function runs(Request $request): JsonResponse
    {
        return $this->many($this->retention->runs($this->filters($request)));
    }

    public function run(string $id): JsonResponse
    {
        return $this->one($this->retention->run($id));
    }

    public function approveRun(Request $request, string $id): JsonResponse
    {
        return $this->one($this->retention->approve($this->userId($request), $id), 201);
    }

    public function holds(): JsonResponse
    {
        return $this->many($this->retention->holds());
    }

    public function storeHold(Request $request): JsonResponse
    {
        return $this->one($this->retention->createHold($this->userId($request), $request->all()), 201);
    }

    public function releaseHold(Request $request, string $id): JsonResponse
    {
        return $this->one($this->retention->releaseHold($id, $this->reason($request)));
    }

    public function anonymizePerson(Request $request, string $personId): JsonResponse
    {
        return $this->one($this->retention->anonymizePerson($personId, $this->reason($request)));
    }

    // ---- PRI-7 · Historial de accesos ----

    public function accessLog(Request $request, string $personId): JsonResponse
    {
        return $this->many($this->accessLog->forPerson($this->userId($request), $personId, $this->filters($request)));
    }
}
