<?php

namespace App\Modules\Recognitions\Infrastructure\Exports;

use App\Modules\Recognitions\Application\RecognitionReport;
use App\Shared\Exports\ExportSource;
use App\Shared\Permissions\EffectivePermissions;
use Illuminate\Http\Request;

/**
 * REC-4 · Reporte de reconocimiento exportable con el servicio común (UI-11): una fila por valor, por unidad (incluidas
 * las que no recibieron reconocimientos), por receptor y por emisor del periodo.
 */
final class RecognitionReportExportSource implements ExportSource
{
    public function __construct(private readonly RecognitionReport $report) {}

    public function resource(): string
    {
        return 'recognition_report';
    }

    public function permission(): string
    {
        return 'engagement.recognitions.configure';
    }

    public function filters(): array
    {
        return ['from', 'to', 'legal_entity_id', 'site_id'];
    }

    public function build(array $filters, Request $request, EffectivePermissions $permissions, int $limit): array
    {
        $r = $this->report->build($filters);
        $rows = [];
        foreach ($r['by_value'] as $v) {
            $rows[] = [(string) trans('recognitions.report.sections.value'), (string) $v['name'], (string) $v['recognitions']];
        }
        foreach ($r['by_unit'] as $u) {
            $rows[] = [(string) trans('recognitions.report.sections.unit'), (string) $u['name'], (string) $u['recognitions_received']];
        }
        foreach ($r['top_receivers'] as $x) {
            $rows[] = [(string) trans('recognitions.report.sections.receiver'), (string) $x['name'], (string) $x['recognitions']];
        }
        foreach ($r['top_givers'] as $x) {
            $rows[] = [(string) trans('recognitions.report.sections.giver'), (string) $x['name'], (string) $x['recognitions']];
        }

        return [
            'columns' => ['report_section', 'report_item', 'recognitions_count'],
            'rows' => array_slice($rows, 0, $limit),
            'sensitive' => [],
            'truncated' => count($rows) > $limit,
        ];
    }
}
