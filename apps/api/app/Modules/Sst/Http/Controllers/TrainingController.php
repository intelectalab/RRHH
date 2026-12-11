<?php

namespace App\Modules\Sst\Http\Controllers;

use App\Modules\Sst\Application\Trainings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * SST-6 · Capacitaciones, simulacros y plan anual de SST. Realizar, cancelar, aprobar y cumplir son acciones (regla 3).
 */
final class TrainingController extends SstController
{
    public function __construct(private readonly Trainings $trainings) {}

    public function index(Request $request): JsonResponse
    {
        return $this->many($this->trainings->list($this->filters($request)));
    }

    public function show(Request $request, string $id): JsonResponse
    {
        return $this->one($this->trainings->show($id));
    }

    public function store(Request $request): JsonResponse
    {
        return $this->one($this->trainings->save(null, $request->all()), 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        return $this->one($this->trainings->save($id, $request->all()));
    }

    public function hold(Request $request, string $id): JsonResponse
    {
        return $this->one($this->trainings->hold($id, $request->all()));
    }

    public function cancel(Request $request, string $id): JsonResponse
    {
        return $this->one($this->trainings->cancel($id, $this->reason($request)));
    }

    public function record(Request $request): JsonResponse
    {
        return $this->many($this->trainings->workerRecord($this->filters($request) + array_filter(['year' => $request->query('year')], 'is_string')));
    }

    public function gaps(Request $request): JsonResponse
    {
        return $this->many($this->trainings->missing($this->filters($request) + array_filter(['year' => $request->query('year')], 'is_string')));
    }

    public function drills(Request $request): JsonResponse
    {
        return $this->many($this->trainings->drills($this->filters($request)));
    }

    public function storeDrill(Request $request): JsonResponse
    {
        return $this->one($this->trainings->createDrill($request->all()), 201);
    }

    public function programs(Request $request): JsonResponse
    {
        return $this->many($this->trainings->programs($this->filters($request)));
    }

    public function program(Request $request, string $id): JsonResponse
    {
        return $this->one($this->trainings->program($id));
    }

    public function storeProgram(Request $request): JsonResponse
    {
        return $this->one($this->trainings->createProgram($request->all()), 201);
    }

    public function approveProgram(Request $request, string $id): JsonResponse
    {
        return $this->one($this->trainings->approveProgram($id));
    }

    public function addActivity(Request $request, string $id): JsonResponse
    {
        return $this->one($this->trainings->addActivity($id, $request->all()), 201);
    }

    public function completeActivity(Request $request, string $id): JsonResponse
    {
        return $this->one($this->trainings->completeActivity($id, $request->all()));
    }
}
