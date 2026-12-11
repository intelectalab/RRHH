<?php

namespace App\Modules\Unions\Infrastructure\Exports;

use App\Modules\Unions\Application\DuesReport;
use App\Shared\Exports\ExportSource;
use App\Shared\Permissions\EffectivePermissions;
use Illuminate\Http\Request;

/**
 * SIN-2 · La relación de aportes de un periodo se exporta (CSV, Excel o PDF) con el servicio común. Es la única
 * salida que nombra afiliados y exige el permiso de afiliación (RN-SIN-03); ningún listado general la incluye.
 */
final class UnionDuesExportSource implements ExportSource
{
    public function __construct(private readonly DuesReport $report) {}

    public function resource(): string
    {
        return 'union_dues';
    }

    public function permission(): string
    {
        return 'unions.memberships.view';
    }

    public function filters(): array
    {
        return ['union_id', 'period'];
    }

    public function build(array $filters, Request $request, EffectivePermissions $permissions, int $limit): array
    {
        $user = $request->user();
        $r = $this->report->build($user === null ? '' : (string) $user->getAuthIdentifier(), (string) ($filters['union_id'] ?? ''), (string) ($filters['period'] ?? ''), $request->ip());
        $rows = array_map(fn (array $i): array => [$r['union_name'], $r['period'], (string) ($i['employee_code'] ?? ''), (string) $i['employee_name'],
            (string) $i['amount']['amount'], (string) $i['amount']['currency']], $r['items']);

        return ['columns' => ['union', 'period', 'employee_code', 'employee', 'amount', 'currency'], 'rows' => array_slice($rows, 0, $limit),
            'sensitive' => ['union_membership'], 'truncated' => count($rows) > $limit];
    }
}
