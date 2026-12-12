<?php

namespace App\Modules\Partners\Application;

use App\Modules\Partners\Infrastructure\ClientSnapshot;

/**
 * EST-4 · Tablero de obligaciones del estudio: vencimientos de cumplimiento y declaraciones pendientes de todos sus
 * clientes, leídos cliente por cliente dentro de su organización, ordenados por el vencimiento más próximo (los sin
 * fecha al final). Cada elemento lleva a la empresa y a la obligación.
 */
final class PartnerObligations
{
    public function __construct(
        private readonly PartnerFirms $firms,
        private readonly ClientWorkspace $workspace,
        private readonly ClientSnapshot $snapshot,
    ) {}

    /**
     * @return list<array<string, mixed>>
     */
    public function board(?string $tenantId = null): array
    {
        $firm = $this->firms->ensureFirm();
        $items = [];
        foreach ($this->firms->links() as $link) {
            if ($link['status'] !== 'active' || ($tenantId !== null && $tenantId !== $link['tenant_id'])) {
                continue;
            }
            $rows = $this->workspace->read($link['tenant_id'], $firm, fn (): array => $this->snapshot->deadlines()) ?? [];
            foreach ($rows as $row) {
                $items[] = ['tenant_id' => $link['tenant_id'], 'tenant_name' => $link['name'], 'tenant_slug' => $link['slug']] + $row;
            }
        }
        usort($items, fn (array $a, array $b): int => [$a['due_on'] === null, $a['due_on'] ?? '', $a['tenant_name']] <=> [$b['due_on'] === null, $b['due_on'] ?? '', $b['tenant_name']]);

        return $items;
    }
}
