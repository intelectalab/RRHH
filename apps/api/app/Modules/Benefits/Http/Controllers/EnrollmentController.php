<?php

namespace App\Modules\Benefits\Http\Controllers;

use App\Modules\Benefits\Application\Enrollments;
use App\Modules\Benefits\Domain\BenefitEnrollmentStateMachine as M;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * BNF-3 · Inscripciones (RRHH) · BNF-4 · Mis beneficios (portal) y pestaña Beneficios de la ficha · BNF-2 ·
 * elegibilidad de una relación. Aprobar, rechazar, terminar y cancelar son acciones (regla 3).
 */
final class EnrollmentController extends BenefitsController
{
    public function __construct(private readonly Enrollments $enrollments) {}

    public function index(Request $request): JsonResponse
    {
        return $this->many($this->sensitiveMany('BenefitEnrollment', $this->enrollments->list($this->filters($request), $this->userId($request)), $request));
    }

    public function show(Request $request, string $id): JsonResponse
    {
        return $this->one($this->sensitive('BenefitEnrollment', $this->enrollments->show($id, $this->userId($request)), $request));
    }

    public function store(Request $request): JsonResponse
    {
        return $this->one($this->sensitive('BenefitEnrollment', $this->enrollments->request($request->all(), $this->userId($request), false), $request), 201);
    }

    public function approve(Request $request, string $id): JsonResponse
    {
        return $this->act($request, $id, M::APPROVE);
    }

    public function reject(Request $request, string $id): JsonResponse
    {
        return $this->act($request, $id, M::REJECT);
    }

    public function end(Request $request, string $id): JsonResponse
    {
        return $this->act($request, $id, M::END);
    }

    public function ofEmployment(Request $request, string $employmentId): JsonResponse
    {
        return $this->many($this->sensitiveMany('BenefitEnrollment', $this->enrollments->ofEmployment($employmentId, $this->userId($request)), $request));
    }

    public function eligibility(Request $request, string $employmentId): JsonResponse
    {
        return $this->many($this->enrollments->eligibilityOf($employmentId, $this->userId($request)));
    }

    public function mine(Request $request): JsonResponse
    {
        return $this->one($this->enrollments->mine($this->userId($request)));
    }

    public function requestMine(Request $request): JsonResponse
    {
        $row = $this->enrollments->request($request->all(), $this->userId($request), true);
        unset($row['cost_employer']);

        return $this->one($row, 201);
    }

    public function cancelMine(Request $request, string $id): JsonResponse
    {
        $row = $this->enrollments->transition($id, M::CANCEL, $request->all(), $this->userId($request), true);
        unset($row['cost_employer']);

        return $this->one($row);
    }

    private function act(Request $request, string $id, string $action): JsonResponse
    {
        return $this->one($this->sensitive('BenefitEnrollment', $this->enrollments->transition($id, $action, $request->all(), $this->userId($request)), $request));
    }
}
