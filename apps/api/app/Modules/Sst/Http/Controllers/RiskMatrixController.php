<?php

namespace App\Modules\Sst\Http\Controllers;

use App\Modules\Sst\Application\RiskMatrices;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * SST-2 · Matriz IPERC con versiones. Aprobar y crear la siguiente versión son acciones (regla 3).
 */
final class RiskMatrixController extends SstController
{
    public function __construct(private readonly RiskMatrices $matrices) {}

    public function index(Request $request): JsonResponse
    {
        return $this->many($this->matrices->list($this->filters($request)));
    }

    public function show(Request $request, string $id): JsonResponse
    {
        return $this->one($this->matrices->show($id));
    }

    public function store(Request $request): JsonResponse
    {
        return $this->one($this->matrices->create($request->all(), $this->userId($request)), 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        return $this->one($this->matrices->update($id, $request->all()));
    }

    public function approve(Request $request, string $id): JsonResponse
    {
        return $this->one($this->matrices->approve($id, $this->userId($request)));
    }

    public function newVersion(Request $request, string $id): JsonResponse
    {
        return $this->one($this->matrices->newVersion($id, $this->userId($request)), 201);
    }

    public function versions(Request $request, string $id): JsonResponse
    {
        return $this->many($this->matrices->versions($id));
    }

    public function methodology(Request $request): JsonResponse
    {
        $entity = $request->query('legal_entity_id');

        return $this->one($this->matrices->methodology(is_string($entity) && $entity !== '' ? $entity : null));
    }
}
