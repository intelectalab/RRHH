<?php

namespace App\Modules\Grievances\Http\Controllers;

use App\Modules\Grievances\Application\DisciplinaryCases;
use App\Modules\Grievances\Application\GrievanceSettings;
use App\Shared\Permissions\SensitiveFields;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * DIS-1 a DIS-4 · Casos disciplinarios para quien tiene permiso disciplinario (RN-DIS-04); el jefe solo reporta y ve lo
 * que reportó, y el trabajador ve sus imputaciones notificadas y presenta descargos. La IA no participa.
 */
final class DisciplinaryCaseController extends GrievancesBaseController
{
    private const SCHEMA = 'DisciplinaryCase';

    public function __construct(private readonly DisciplinaryCases $cases, private readonly GrievanceSettings $settings, private readonly SensitiveFields $sensitive) {}

    public function index(Request $request): JsonResponse
    {
        return $this->many($this->sensitive->presentMany(self::SCHEMA, $this->cases->list($this->userId($request), $this->filters($request)), $this->permissions($request)));
    }

    public function store(Request $request): JsonResponse
    {
        return $this->present($request, $this->cases->create($this->body($request), $this->userId($request)), 201);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        return $this->present($request, $this->cases->show($id, $this->userId($request)));
    }

    public function update(Request $request, string $id): JsonResponse
    {
        return $this->present($request, $this->cases->update($id, $this->body($request), $this->userId($request)));
    }

    public function notify(Request $request, string $id): JsonResponse
    {
        return $this->present($request, $this->cases->notifyCharge($id, $this->body($request), $this->upload($request), $this->userId($request)));
    }

    public function recordStatement(Request $request, string $id): JsonResponse
    {
        return $this->present($request, $this->cases->recordStatement($id, $this->body($request), $this->upload($request), $this->userId($request)));
    }

    public function resolve(Request $request, string $id): JsonResponse
    {
        return $this->present($request, $this->cases->decide($id, $this->body($request), $this->userId($request)));
    }

    public function notifyMeasure(Request $request, string $id): JsonResponse
    {
        return $this->present($request, $this->cases->notifyMeasure($id, $this->userId($request)));
    }

    public function archive(Request $request, string $id): JsonResponse
    {
        return $this->present($request, $this->cases->archive($id, $this->body($request), $this->userId($request), $this->permissions($request)->has('discipline.cases.resolve')));
    }

    public function close(Request $request, string $id): JsonResponse
    {
        return $this->present($request, $this->cases->close($id, $this->userId($request)));
    }

    public function history(Request $request, string $employment_id): JsonResponse
    {
        return $this->one($this->cases->history($employment_id, $this->userId($request)));
    }

    public function faultTypes(Request $request): JsonResponse
    {
        return $this->many($this->settings->faultTypes($request->query('active') === '1'));
    }

    public function storeFaultType(Request $request): JsonResponse
    {
        return $this->one($this->settings->createFaultType($this->body($request)), 201);
    }

    public function updateFaultType(Request $request, string $id): JsonResponse
    {
        return $this->one($this->settings->updateFaultType($id, $this->body($request)));
    }

    public function reports(Request $request): JsonResponse
    {
        return $this->many($this->cases->myReports($this->userId($request)));
    }

    public function report(Request $request): JsonResponse
    {
        return $this->one($this->cases->report($this->body($request), $this->userId($request)), 201);
    }

    public function mine(Request $request): JsonResponse
    {
        return $this->many($this->cases->mine($this->userId($request)));
    }

    public function defense(Request $request, string $id): JsonResponse
    {
        return $this->one($this->cases->submitOwnDefense($id, $this->body($request), $this->upload($request), $this->userId($request)));
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function present(Request $request, array $data, int $status = 200): JsonResponse
    {
        return $this->one($this->sensitive->present(self::SCHEMA, $data, $this->permissions($request), 'api', null), $status);
    }
}
