<?php

namespace App\Modules\Surveys\Http\Controllers;

use App\Modules\Surveys\Application\ActionPlans;
use App\Modules\Surveys\Domain\ActionPlanStateMachine as M;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * ENC-7 · Planes de acción por dimensión con tareas del motor de tareas y tablero por unidad.
 */
final class ActionPlanController extends SurveysBaseController
{
    public function __construct(private readonly ActionPlans $plans) {}

    public function index(Request $request): JsonResponse
    {
        return $this->many($this->plans->list($this->filters($request), $this->userId($request)));
    }

    public function show(Request $request, string $id): JsonResponse
    {
        return $this->one($this->plans->show($id, $this->userId($request)));
    }

    public function store(Request $request): JsonResponse
    {
        return $this->one($this->plans->create($this->body($request), $this->userId($request)), 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        return $this->one($this->plans->update($id, $this->body($request), $this->userId($request)));
    }

    public function activate(Request $request, string $id): JsonResponse
    {
        return $this->one($this->plans->transition($id, M::ACTIVATE, $this->body($request), $this->userId($request)));
    }

    public function complete(Request $request, string $id): JsonResponse
    {
        return $this->one($this->plans->transition($id, M::COMPLETE, $this->body($request), $this->userId($request)));
    }

    public function cancel(Request $request, string $id): JsonResponse
    {
        return $this->one($this->plans->transition($id, M::CANCEL, $this->body($request), $this->userId($request)));
    }

    public function addItem(Request $request, string $id): JsonResponse
    {
        return $this->one($this->plans->addItem($id, $this->body($request), $this->userId($request)), 201);
    }

    public function updateItem(Request $request, string $id, string $itemId): JsonResponse
    {
        return $this->one($this->plans->updateItem($id, $itemId, $this->body($request), $this->userId($request)));
    }

    public function dashboard(Request $request): JsonResponse
    {
        return $this->one($this->plans->dashboard($this->userId($request)));
    }
}
