<?php

namespace App\Modules\Reports\Http\Controllers;

use App\Modules\Reports\Application\ExportActor;
use App\Modules\Reports\Application\ExportService;
use App\Modules\Reports\Application\ReportEngine;
use App\Modules\Reports\Application\ReportScheduler;
use App\Modules\Reports\Application\ReportService;
use App\Modules\Reports\Application\ReportSourceRegistry;
use App\Shared\Audit\AuditLogger;
use App\Shared\Exceptions\AyniException;
use App\Shared\Permissions\EffectivePermissions;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;

/**
 * RPT-1 a RPT-5 · Centro de reportes, constructor, reportes guardados y compartidos, exportación y programación.
 */
final class ReportController
{
    public function __construct(
        private readonly ReportService $reports,
        private readonly ReportScheduler $scheduler,
        private readonly ReportSourceRegistry $sources,
        private readonly ReportEngine $engine,
        private readonly ExportService $exports,
        private readonly AuditLogger $audit,
    ) {}

    public function index(Request $request): JsonResponse
    {
        return $this->many($this->reports->list($this->userId($request), $this->filters($request)));
    }

    public function store(Request $request): JsonResponse
    {
        return $this->one($this->reports->create($this->userId($request), $this->permissions($request), $this->input($request)), 201);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        return $this->one($this->reports->show($this->userId($request), $id));
    }

    public function update(Request $request, string $id): JsonResponse
    {
        return $this->one($this->reports->update($this->userId($request), $this->permissions($request), $id, $this->input($request)));
    }

    public function destroy(Request $request, string $id): Response
    {
        $this->reports->delete($this->userId($request), $id);

        return response()->noContent();
    }

    public function run(Request $request, string $id): JsonResponse
    {
        return $this->one($this->reports->run($this->userId($request), $this->permissions($request), $id));
    }

    public function preview(Request $request): JsonResponse
    {
        return $this->one($this->reports->preview($this->userId($request), $this->permissions($request), $this->input($request)));
    }

    public function share(Request $request, string $id): JsonResponse
    {
        return $this->one($this->reports->share($this->userId($request), $id, $this->input($request)));
    }

    /** RPT-4 · Exportación de un reporte guardado con el servicio común (Excel, CSV o PDF). */
    public function export(Request $request, string $id): JsonResponse
    {
        $report = $this->reports->find($this->userId($request), $id);

        return $this->exportWith($request, ['report_id' => (string) $report->id], ['report_definition_id' => (string) $report->id, 'definition' => $this->reports->definitionOf($report)]);
    }

    public function exportPredefined(Request $request): JsonResponse
    {
        $input = $this->input($request);
        [$code, $def] = $this->reports->predefinedDefinition($this->permissions($request), $input);
        $params = (array) $def['parameters'];

        return $this->exportWith($request, ['predefined_code' => $code, 'from' => (string) $params['from'], 'to' => (string) $params['to']], ['predefined_code' => $code, 'definition' => $def]);
    }

    public function storeSchedule(Request $request, string $id): JsonResponse
    {
        return $this->one($this->scheduler->create($this->userId($request), $id, $this->input($request)), 201);
    }

    public function updateSchedule(Request $request, string $id, string $scheduleId): JsonResponse
    {
        return $this->one($this->scheduler->update($this->userId($request), $id, $scheduleId, $this->input($request)));
    }

    public function destroySchedule(Request $request, string $id, string $scheduleId): JsonResponse
    {
        $this->scheduler->delete($this->userId($request), $id, $scheduleId);

        return $this->one(['id' => $scheduleId, 'deleted' => true]);
    }

    /** RPT-2 · Fuentes y campos disponibles (módulos contratados y con permiso; campos sensibles marcados). */
    public function sources(Request $request): JsonResponse
    {
        $permissions = $this->permissions($request);
        $out = [];
        foreach ($this->sources->available($permissions) as $source) {
            $fields = [];
            $catalog = $source->fields($permissions);
            foreach ($catalog as $key => $f) {
                $fields[] = ['key' => $key, 'label' => $this->engine->label($source, $key, $catalog), 'type' => $f['type'], 'sensitive' => $f['sensitive'], 'allowed' => $f['allowed'], 'custom' => $f['custom']];
            }
            $out[] = ['key' => $source->key(), 'module_code' => $source->module(), 'name' => (string) trans('reports.sources.'.$source->key()), 'fields' => $fields];
        }

        return $this->many($out);
    }

    public function catalog(Request $request): JsonResponse
    {
        return $this->one($this->reports->catalog($this->userId($request), $this->permissions($request), $this->filters($request)));
    }

    public function runPredefined(Request $request): JsonResponse
    {
        return $this->one($this->reports->runPredefined($this->userId($request), $this->permissions($request), $this->input($request)));
    }

    public function favorite(Request $request): JsonResponse
    {
        return $this->one($this->reports->favorite($this->userId($request), $this->input($request)));
    }

    public function runs(Request $request): JsonResponse
    {
        return $this->many($this->reports->runs($this->userId($request)));
    }

    public function showRun(Request $request, string $id): JsonResponse
    {
        return $this->one($this->reports->showRun($this->userId($request), $this->permissions($request), $id));
    }

    /**
     * @param  array<string, string>  $filters
     * @param  array<string, mixed>  $definition
     */
    private function exportWith(Request $request, array $filters, array $definition): JsonResponse
    {
        $format = $request->input('format', 'xlsx');
        if (! is_string($format) || ! in_array($format, ExportService::FORMATS, true)) {
            throw ValidationException::withMessages(['format' => [(string) trans('reports.errors.format_invalid')]]);
        }
        $user = $request->user();
        if (! $user instanceof Authenticatable) {
            throw new AyniException('unauthenticated', 401);
        }
        $job = $this->exports->create(['resource' => 'reports', 'format' => $format, 'filters' => $filters], $request, ExportActor::from($user), $this->permissions($request));
        // RN-RPT-08: la exportación queda registrada con la definición usada.
        $this->audit->record('report.exported', 'export_job', (string) $job->id, null, $definition + ['format' => $format]);

        return $this->one($this->exports->present($job), 201);
    }

    /**
     * @return array<string, mixed>
     */
    private function input(Request $request): array
    {
        /** @var array<string, mixed> */
        return $request->all();
    }

    /**
     * @return array<string, string>
     */
    private function filters(Request $request): array
    {
        $out = [];
        foreach (['q', 'source', 'category'] as $k) {
            $v = $request->query($k) ?? (is_array($request->query('filter')) ? ($request->query('filter')[$k] ?? null) : null);
            if (is_string($v) && $v !== '') {
                $out[$k] = $v;
            }
        }

        return $out;
    }

    private function userId(Request $request): string
    {
        $u = $request->user();
        if ($u === null) {
            throw new AyniException('unauthenticated', 401);
        }

        return (string) $u->getAuthIdentifier();
    }

    private function permissions(Request $request): EffectivePermissions
    {
        $p = $request->attributes->get('effective_permissions');
        if (! $p instanceof EffectivePermissions) {
            throw new AyniException('forbidden', 403);
        }

        return $p;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function one(array $data, int $status = 200): JsonResponse
    {
        return response()->json(['data' => $data], $status);
    }

    /**
     * @param  array<int, mixed>  $rows
     */
    private function many(array $rows): JsonResponse
    {
        return response()->json(['data' => array_values($rows), 'meta' => ['total' => count($rows), 'page' => 1, 'per_page' => max(1, count($rows)), 'next_cursor' => null]]);
    }
}
