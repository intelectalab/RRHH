<?php

namespace App\Modules\Careers\Http\Controllers;

use App\Modules\Careers\Application\Succession;
use App\Modules\Careers\Domain\SuccessionPlanStateMachine as M;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * CAR-4 · Posiciones críticas y sucesores · CAR-5 · Matriz de sucesión. Todo exige el permiso reservado de sucesión;
 * «Mis postulaciones como sucesor» solo muestra lo que RRHH comunicó (RN-CAR-02).
 */
final class SuccessionController extends CareersController
{
    public function __construct(private readonly Succession $succession) {}

    public function index(Request $request): JsonResponse
    {
        $rows = $this->succession->list($this->filters($request), $this->userId($request));

        return $this->many(array_map(fn (array $r): array => $this->sensitive('SuccessionPlan', $r, $request), $rows));
    }

    public function show(Request $request, string $id): JsonResponse
    {
        return $this->one($this->sensitive('SuccessionPlan', $this->succession->show($id, $this->userId($request)), $request));
    }

    public function store(Request $request): JsonResponse
    {
        return $this->one($this->sensitive('SuccessionPlan', $this->succession->create($request->all(), $this->userId($request)), $request), 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        return $this->one($this->sensitive('SuccessionPlan', $this->succession->update($id, $request->all()), $request));
    }

    public function archive(Request $request, string $id): JsonResponse
    {
        return $this->one($this->sensitive('SuccessionPlan', $this->succession->transition($id, M::ARCHIVE, $this->str($request, 'reason')), $request));
    }

    public function markReviewed(Request $request, string $id): JsonResponse
    {
        return $this->one($this->sensitive('SuccessionPlan', $this->succession->transition($id, M::MARK_REVIEWED, $this->str($request, 'comment')), $request));
    }

    public function addCandidate(Request $request, string $id): JsonResponse
    {
        return $this->one($this->sensitive('SuccessionPlan', $this->succession->addCandidate($id, $request->all(), $this->userId($request)), $request), 201);
    }

    public function updateCandidate(Request $request, string $id, string $candidateId): JsonResponse
    {
        return $this->one($this->sensitive('SuccessionPlan', $this->succession->updateCandidate($id, $candidateId, $request->all()), $request));
    }

    public function removeCandidate(Request $request, string $id, string $candidateId): JsonResponse
    {
        return $this->one($this->sensitive('SuccessionPlan', $this->succession->removeCandidate($id, $candidateId, $this->str($request, 'reason')), $request));
    }

    public function disclose(Request $request, string $id, string $candidateId): JsonResponse
    {
        return $this->one($this->sensitive('SuccessionPlan', $this->succession->disclose($id, $candidateId, $this->userId($request)), $request));
    }

    public function matrix(Request $request): JsonResponse
    {
        $unit = $request->query('org_unit_id');

        return $this->one($this->succession->matrix(is_string($unit) && $unit !== '' ? $unit : null, $this->userId($request)));
    }

    public function nominations(Request $request): JsonResponse
    {
        return $this->many($this->succession->nominations($this->userId($request)));
    }
}
