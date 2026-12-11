<?php

namespace App\Modules\Sst\Http\Controllers;

use App\Modules\Sst\Application\OccupationalExams;
use App\Shared\Files\FileService;
use App\Shared\Permissions\SensitiveFields;
use App\Shared\Tenancy\TenancyScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * SST-5 · Exámenes médicos ocupacionales. Los campos de salud viajan solo con su permiso y cada lectura queda en el
 * registro de accesos (reglas 6 y 7): RRHH y jefes ven la aptitud y las restricciones (con alcance); el médico
 * ocupacional ve el resultado y el detalle.
 */
final class MedicalExamController extends SstController
{
    private const VIEW = 'sst.medical_exams.view';

    private const FITNESS = 'sst.medical_exams.view_fitness';

    public function __construct(private readonly OccupationalExams $exams, private readonly FileService $files) {}

    public function index(Request $request): JsonResponse
    {
        return $this->many($this->health($this->exams->list($this->filters($request), $this->userId($request), self::VIEW), $request));
    }

    /** Aptitud y restricciones (sin resultados ni detalle clínico), con el alcance del permiso. */
    public function fitness(Request $request): JsonResponse
    {
        $rows = array_map(function (array $r): array {
            unset($r['results_file_id'], $r['clinical_notes']);

            return $r;
        }, $this->exams->list($this->filters($request), $this->userId($request), self::FITNESS));

        return $this->many($this->health($rows, $request));
    }

    public function expiring(Request $request): JsonResponse
    {
        return $this->many($this->exams->expiring($this->filters($request) + array_filter(['days' => $request->query('days')], 'is_string'), $this->userId($request), self::FITNESS));
    }

    public function show(Request $request, string $id): JsonResponse
    {
        return $this->one($this->health([$this->exams->show($id, $this->userId($request), self::VIEW)], $request)[0]);
    }

    public function store(Request $request): JsonResponse
    {
        return $this->one($this->health([$this->exams->create($request->all(), $this->userId($request))], $request)[0], 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        return $this->one($this->health([$this->exams->update($id, $request->all())], $request)[0]);
    }

    public function record(Request $request, string $id): JsonResponse
    {
        return $this->one($this->health([$this->exams->record($id, $request->all())], $request)[0]);
    }

    public function cancel(Request $request, string $id): JsonResponse
    {
        return $this->one($this->health([$this->exams->cancel($id, $this->reason($request))], $request)[0]);
    }

    public function uploadFile(Request $request, string $id): JsonResponse
    {
        $this->exams->find($id);

        return $this->one($this->health([$this->exams->setResultsFile($id, $this->upload($request))], $request)[0]);
    }

    public function downloadFile(Request $request, string $id): Response
    {
        $userId = $this->userId($request);
        $this->exams->show($id, $userId, self::VIEW);
        $file = $this->files->contentsForDownload($this->exams->resultsFileId($id, $userId), TenancyScope::requireTenant(), $userId);

        return response($file['contents'], 200, ['Content-Type' => $file['mime'], 'Content-Disposition' => 'attachment; filename="'.addslashes($file['name']).'"']);
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private function health(array $rows, Request $request): array
    {
        $persons = array_map(fn (array $r): ?string => $this->exams->personOf((string) $r['id']), $rows);

        return array_values(app(SensitiveFields::class)->presentMany('MedicalExam', $rows, $this->permissions($request), 'api', $persons));
    }
}
