<?php

namespace App\Modules\Careers\Http\Controllers;

use App\Modules\Careers\Application\DevelopmentPlans;
use App\Modules\Careers\Domain\DevelopmentPlanStateMachine as M;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * CAR-1 · Planes de desarrollo individual (jefe y RRHH) y «Mis planes» del colaborador.
 */
final class DevelopmentPlanController extends CareersController
{
    public function __construct(private readonly DevelopmentPlans $plans) {}

    public function index(Request $request): JsonResponse
    {
        return $this->many($this->plans->list($this->userId($request), $this->filters($request)));
    }

    public function show(Request $request, string $id): JsonResponse
    {
        return $this->one($this->plans->show($id, $this->userId($request)));
    }

    public function store(Request $request): JsonResponse
    {
        return $this->one($this->plans->create($request->all(), $this->userId($request)), 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        return $this->one($this->plans->update($id, $request->all(), $this->userId($request)));
    }

    public function activate(Request $request, string $id): JsonResponse
    {
        return $this->one($this->plans->transition($id, M::ACTIVATE, $this->userId($request)));
    }

    public function complete(Request $request, string $id): JsonResponse
    {
        return $this->one($this->plans->transition($id, M::COMPLETE, $this->userId($request), null, $this->str($request, 'closing_notes') ?? $this->str($request, 'comment')));
    }

    public function cancel(Request $request, string $id): JsonResponse
    {
        return $this->one($this->plans->transition($id, M::CANCEL, $this->userId($request), $this->str($request, 'reason')));
    }

    public function addAction(Request $request, string $id): JsonResponse
    {
        return $this->one($this->plans->addAction($id, $request->all(), $this->userId($request)), 201);
    }

    public function updateAction(Request $request, string $id, string $actionId): JsonResponse
    {
        return $this->one($this->plans->updateAction($id, $actionId, $request->all(), $this->userId($request)));
    }

    public function progress(Request $request, string $id, string $actionId): JsonResponse
    {
        return $this->one($this->plans->progress($actionId, $request->input('progress_pct'), $this->str($request, 'follow_up_notes'), $this->userId($request), false, $id));
    }

    public function drop(Request $request, string $id, string $actionId): JsonResponse
    {
        return $this->one($this->plans->drop($id, $actionId, $this->str($request, 'reason'), $this->userId($request)));
    }

    public function gaps(Request $request, string $employmentId): JsonResponse
    {
        return $this->many($this->plans->gaps($employmentId, $this->userId($request)));
    }

    public function mine(Request $request): JsonResponse
    {
        return $this->many($this->plans->mine($this->userId($request)));
    }

    public function agree(Request $request, string $id): JsonResponse
    {
        return $this->one($this->plans->agree($id, $this->userId($request), $this->str($request, 'comment')));
    }

    public function myProgress(Request $request, string $id): JsonResponse
    {
        return $this->one($this->plans->progress($id, $request->input('progress_pct'), $this->str($request, 'follow_up_notes'), $this->userId($request), true));
    }
}
