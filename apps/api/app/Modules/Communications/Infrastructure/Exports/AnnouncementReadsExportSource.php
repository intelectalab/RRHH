<?php

namespace App\Modules\Communications\Infrastructure\Exports;

use App\Modules\Communications\Application\Posts;
use App\Shared\Exports\ExportSource;
use App\Shared\Permissions\EffectivePermissions;
use Illuminate\Http\Request;

/**
 * CIN-3 · El reporte de lectura de un comunicado se exporta como evidencia con el servicio común (UI-11): quién lo
 * recibió, cuándo lo leyó, cuándo y por qué medio confirmó, y quién falta.
 */
final class AnnouncementReadsExportSource implements ExportSource
{
    public function __construct(private readonly Posts $posts) {}

    public function resource(): string
    {
        return 'announcement_reads';
    }

    public function permission(): string
    {
        return 'engagement.announcements.view_reads';
    }

    public function filters(): array
    {
        return ['post_id', 'state'];
    }

    public function build(array $filters, Request $request, EffectivePermissions $permissions, int $limit): array
    {
        $id = (string) ($filters['post_id'] ?? '');
        $post = $this->posts->find($id);
        $report = $this->posts->reads($id, isset($filters['state']) && $filters['state'] !== '' ? $filters['state'] : null);
        $rows = array_map(fn (array $i): array => [
            (string) $post->title, 'v'.$post->version, (string) ($i['employee_code'] ?? ''), (string) $i['name'],
            (string) trans('communications.reads.states.'.$i['state']), (string) ($i['read_at'] ?? ''), (string) ($i['confirmed_at'] ?? ''),
            $i['via'] === null ? '' : (string) trans('communications.reads.via.'.$i['via']),
        ], $report['items']);

        return [
            'columns' => ['announcement', 'version', 'employee_code', 'employee', 'read_state', 'read_at', 'confirmed_at', 'confirmed_via'],
            'rows' => array_slice($rows, 0, $limit),
            'sensitive' => [],
            'truncated' => count($rows) > $limit,
        ];
    }
}
