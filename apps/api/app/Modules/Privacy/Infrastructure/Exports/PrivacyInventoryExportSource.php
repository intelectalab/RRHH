<?php

namespace App\Modules\Privacy\Infrastructure\Exports;

use App\Modules\Privacy\Application\ProcessingRegister;
use App\Shared\Exports\ExportSource;
use App\Shared\Permissions\EffectivePermissions;
use Illuminate\Http\Request;

/**
 * PRI-3 · Inventario de bancos de datos personales para inscribirlos o actualizarlos ante la autoridad: una fila por
 * finalidad de cada banco, con sus encargados y transferencias. Sale por el servicio común (CSV, Excel o PDF).
 */
final class PrivacyInventoryExportSource implements ExportSource
{
    public function __construct(private readonly ProcessingRegister $register) {}

    public function resource(): string
    {
        return 'privacy_inventory';
    }

    public function permission(): string
    {
        return 'privacy.processing_register.view';
    }

    public function filters(): array
    {
        return [];
    }

    public function build(array $filters, Request $request, EffectivePermissions $permissions, int $limit): array
    {
        $rows = [];
        foreach ($this->register->inventory()['data_banks'] as $b) {
            $processors = implode('; ', array_map(fn (array $p): string => $p['name'].' ('.$p['kind'].($p['country_code'] ? ', '.$p['country_code'] : '').')', $b['processors']));
            $purposes = $b['purposes'] === [] ? [['name' => '', 'legal_basis' => '', 'data_categories' => []]] : $b['purposes'];
            foreach ($purposes as $p) {
                $rows[] = [(string) $b['legal_entity_name'], (string) $b['name'], (string) ($b['registry_code'] ?? ''), (string) $b['status'],
                    (string) $p['name'], (string) $p['legal_basis'], implode(', ', $p['data_categories'] ?: $b['data_categories']),
                    $b['contains_sensitive'] ? 'true' : 'false', (string) ($b['hosting_country'] ?? ''), $b['cross_border_transfer'] ? 'true' : 'false', $processors];
            }
        }

        return ['columns' => ['legal_entity', 'data_bank', 'registry_code', 'status', 'purpose', 'legal_basis', 'data_categories', 'contains_sensitive',
            'hosting_country', 'cross_border_transfer', 'processors'], 'rows' => array_slice($rows, 0, $limit), 'sensitive' => [], 'truncated' => count($rows) > $limit];
    }
}
