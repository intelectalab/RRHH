<?php

namespace App\Modules\Compensation\Infrastructure\Exports;

use App\Modules\Compensation\Application\PayEquity;
use App\Shared\Exports\ExportSource;
use App\Shared\Permissions\EffectivePermissions;
use Illuminate\Http\Request;

/**
 * COM-7 · Cuadro de categorías y funciones exportable con el servicio común (UI-11) para el expediente de inspección:
 * una fila por puesto con su categoría, funciones, responsabilidad y requisitos; los puestos sin categoría salen al
 * final marcados como incumplimiento (RN-COM-07).
 */
final class CategoryChartExportSource implements ExportSource
{
    public function __construct(private readonly PayEquity $equity) {}

    public function resource(): string
    {
        return 'pay_equity_category_chart';
    }

    public function permission(): string
    {
        return 'compensation.pay_equity.view';
    }

    public function filters(): array
    {
        return [];
    }

    public function build(array $filters, Request $request, EffectivePermissions $permissions, int $limit): array
    {
        $chart = $this->equity->categoryChart();
        $rows = [];
        foreach ($chart['categories'] as $c) {
            $profiles = $c['job_profiles'] === [] ? [['code' => '', 'name' => '']] : $c['job_profiles'];
            foreach ($profiles as $p) {
                $rows[] = [(string) $c['code'], (string) $c['name'], (string) $p['code'], (string) $p['name'], (string) $c['functions'], (string) $c['responsibility_level'], (string) $c['requirements'], ''];
            }
        }
        foreach ($chart['profiles_without_category'] as $p) {
            $rows[] = ['', '', (string) $p['code'], (string) $p['name'], '', '', '', (string) trans('compensation.equity.without_category')];
        }

        return [
            'columns' => ['category_code', 'category_name', 'job_profile_code', 'job_profile_name', 'functions', 'responsibility_level', 'requirements', 'observation'],
            'rows' => array_slice($rows, 0, $limit),
            'sensitive' => [],
            'truncated' => count($rows) > $limit,
        ];
    }
}
