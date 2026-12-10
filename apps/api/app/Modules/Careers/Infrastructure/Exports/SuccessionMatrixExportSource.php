<?php

namespace App\Modules\Careers\Infrastructure\Exports;

use App\Modules\Careers\Application\Succession;
use App\Shared\Exports\ExportSource;
use App\Shared\Permissions\EffectivePermissions;
use Illuminate\Http\Request;

/**
 * CAR-5 · La matriz de sucesión se exporta para el comité de talento con el servicio común (UI-11). Exige el permiso
 * reservado de sucesión; los nombres de los sucesores salen como dato sensible (registro de accesos, canal «export»).
 */
final class SuccessionMatrixExportSource implements ExportSource
{
    public function __construct(private readonly Succession $succession) {}

    public function resource(): string
    {
        return 'succession_matrix';
    }

    public function permission(): string
    {
        return Succession::VIEW;
    }

    public function filters(): array
    {
        return ['org_unit_id'];
    }

    public function build(array $filters, Request $request, EffectivePermissions $permissions, int $limit): array
    {
        $user = $request->user();
        $matrix = $this->succession->matrix(isset($filters['org_unit_id']) && $filters['org_unit_id'] !== '' ? $filters['org_unit_id'] : null,
            $user === null ? '' : (string) $user->getAuthIdentifier());
        $names = fn (array $people): string => implode('; ', array_map(fn (array $p): string => (string) $p['name'], $people));
        $rows = array_map(fn (array $p): array => [
            (string) ($p['org_unit_name'] ?? '—'), (string) ($p['position_code'] ?? ''), (string) ($p['position_title'] ?? ''), (string) ($p['incumbent_name'] ?? '—'),
            (string) trans('careers.criticality.'.$p['criticality']), $names($p['coverage']['ready_now']), $names($p['coverage']['one_year']),
            $names($p['coverage']['two_years']), $names($p['coverage']['developing']), (string) trans($p['at_risk'] ? 'careers.matrix.at_risk' : 'careers.matrix.covered'),
        ], $matrix['positions']);

        return [
            'columns' => ['org_unit', 'position_code', 'position_title', 'incumbent', 'criticality', 'ready_now', 'one_year', 'two_years', 'developing', 'succession_risk'],
            'rows' => array_slice($rows, 0, $limit),
            'sensitive' => ['successors'],
            'truncated' => count($rows) > $limit,
        ];
    }
}
