<?php

namespace App\Modules\Sst\Http\Controllers;

use App\Modules\Sst\Application\Inspections;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * SST-3 · Inspecciones, listas de verificación y hallazgos. Completar, cancelar y archivar son acciones (regla 3).
 */
final class InspectionController extends SstController
{
    public function __construct(private readonly Inspections $inspections) {}

    public function index(Request $request): JsonResponse
    {
        return $this->many($this->inspections->list($this->filters($request)));
    }

    public function show(Request $request, string $id): JsonResponse
    {
        return $this->one($this->inspections->show($id));
    }

    public function store(Request $request): JsonResponse
    {
        $row = $this->inspections->create($request->all(), $this->userId($request));
        $created = $row['created'];
        unset($row['created']);

        return $this->one($row, $created ? 201 : 200);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        return $this->one($this->inspections->update($id, $request->all()));
    }

    public function complete(Request $request, string $id): JsonResponse
    {
        return $this->one($this->inspections->complete($id, $request->all(), $this->userId($request)));
    }

    public function cancel(Request $request, string $id): JsonResponse
    {
        return $this->one($this->inspections->cancel($id, $this->reason($request)));
    }

    public function addFinding(Request $request, string $id): JsonResponse
    {
        return $this->one($this->inspections->addFinding($id, $request->all(), $this->userId($request)), 201);
    }

    public function findingPhoto(Request $request, string $id): JsonResponse
    {
        $this->inspections->finding($id);

        return $this->one($this->inspections->setFindingPhoto($id, $this->upload($request)));
    }

    public function findingAction(Request $request, string $id): JsonResponse
    {
        return $this->one($this->inspections->findingAction($id, $request->all(), $this->userId($request)), 201);
    }

    public function templates(Request $request): JsonResponse
    {
        return $this->many($this->inspections->templates($this->filters($request)));
    }

    public function template(Request $request, string $id): JsonResponse
    {
        return $this->one($this->inspections->template($id));
    }

    public function storeTemplate(Request $request): JsonResponse
    {
        return $this->one($this->inspections->saveTemplate(null, $request->all()), 201);
    }

    public function updateTemplate(Request $request, string $id): JsonResponse
    {
        return $this->one($this->inspections->saveTemplate($id, $request->all()));
    }

    public function archiveTemplate(Request $request, string $id): JsonResponse
    {
        return $this->one($this->inspections->archiveTemplate($id));
    }
}
