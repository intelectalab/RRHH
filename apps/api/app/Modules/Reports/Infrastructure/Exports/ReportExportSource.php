<?php

namespace App\Modules\Reports\Infrastructure\Exports;

use App\Modules\Reports\Application\ReportEngine;
use App\Modules\Reports\Application\ReportService;
use App\Shared\Exceptions\AyniException;
use App\Shared\Exports\ExportRegistry;
use App\Shared\Exports\ExportSource;
use App\Shared\Permissions\EffectivePermissions;
use Illuminate\Http\Request;

/**
 * RPT-4 · Exportación de un reporte guardado (report_id) o predefinido (predefined_code y su periodo) por el servicio
 * común de exportación (Excel, CSV o PDF), con los permisos y el alcance de quien exporta (RN-RPT-08: la exportación
 * queda en export_jobs, la auditoría y, si incluye campos sensibles, el registro de accesos).
 */
final class ReportExportSource implements ExportSource
{
    public function __construct(private readonly ReportService $reports, private readonly ReportEngine $engine) {}

    public function resource(): string
    {
        return 'reports';
    }

    public function permission(): string
    {
        return 'reports.reports.run';
    }

    public function filters(): array
    {
        return ['report_id', 'predefined_code', 'from', 'to'];
    }

    public function build(array $filters, Request $request, EffectivePermissions $permissions, int $limit): array
    {
        $user = $request->user();
        if ($user === null) {
            throw new AyniException('unauthenticated', 401);
        }
        $userId = (string) $user->getAuthIdentifier();
        $resolved = $this->reports->resolveForExport($userId, $permissions, $filters);
        /** @var array{source: string, fields: array<int, string>, filters: array<int, array{field: string, op: string, value: mixed}>, group_by: array<int, string>, metrics: array<int, array{op: string, field: string|null}>, visualization: string} $def */
        $def = $resolved['norm']['definition'];
        $result = $this->engine->execute($def, $userId, $permissions, $limit);
        $keys = array_column($result['columns'], 'key');

        return [
            'columns' => array_column($result['columns'], 'label'),
            'rows' => array_map(fn (array $r): array => array_map(fn (string $k): string => ExportRegistry::cell($r[$k] ?? null), $keys), $result['rows']),
            'sensitive' => array_values(array_intersect((array) $resolved['norm']['sensitive'], $keys)),
            'truncated' => $result['truncated'],
        ];
    }
}
