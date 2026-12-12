<?php

namespace App\Modules\Sst\Http\Controllers;

use App\Modules\Sst\Application\Dashboard;
use App\Modules\Sst\Application\Records;
use App\Modules\Sst\Application\SstSupport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * SST-8 · Registros obligatorios y sus fuentes (monitoreo, auditorías, equipos) · SST-9 · tablero de SST.
 */
final class RecordController extends SstController
{
    public function __construct(private readonly Records $records, private readonly Dashboard $dashboard) {}

    public function catalog(Request $request): JsonResponse
    {
        return $this->many($this->records->catalog());
    }

    public function download(Request $request): Response
    {
        $code = $request->query('code');
        if (! is_string($code) || ! isset(Records::REGISTRIES[$code])) {
            throw SstSupport::invalid('code', (string) trans('sst.validation.enum', ['field' => 'code', 'values' => implode(', ', array_keys(Records::REGISTRIES))]));
        }
        $filters = array_filter($request->only(['from', 'to', 'legal_entity_id', 'format']), 'is_string');
        $csv = $this->records->csv($code, $filters, $this->userId($request));
        $name = 'sst-'.$code.'-'.($filters['from'] ?? '').'-'.($filters['to'] ?? '').'.csv';

        return response($csv, 200, ['Content-Type' => 'text/csv; charset=UTF-8', 'Content-Disposition' => 'attachment; filename="'.$name.'"']);
    }

    public function dashboard(Request $request): JsonResponse
    {
        return $this->one($this->dashboard->summary(array_filter($request->only(['legal_entity_id', 'site_id', 'from', 'to']), 'is_string')));
    }

    public function monitorings(Request $request): JsonResponse
    {
        return $this->many($this->records->listOf('agent_monitorings', $this->filters($request)));
    }

    public function storeMonitoring(Request $request): JsonResponse
    {
        return $this->one($this->records->createMonitoring($request->all()), 201);
    }

    public function audits(Request $request): JsonResponse
    {
        return $this->many($this->records->listOf('sst_audits', $this->filters($request)));
    }

    public function storeAudit(Request $request): JsonResponse
    {
        return $this->one($this->records->createAudit($request->all()), 201);
    }

    public function equipment(Request $request): JsonResponse
    {
        return $this->many($this->records->listOf('safety_equipment', $this->filters($request)));
    }

    public function storeEquipment(Request $request): JsonResponse
    {
        return $this->one($this->records->createEquipment($request->all()), 201);
    }
}
