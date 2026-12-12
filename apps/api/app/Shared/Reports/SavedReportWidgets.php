<?php

namespace App\Shared\Reports;

use App\Shared\Permissions\EffectivePermissions;

/**
 * ANA-5 · Puerto para que un tablero muestre un reporte guardado sin depender del módulo de reportes: lo implementa
 * el módulo Reports y devuelve null si el usuario no puede ejecutar ese reporte (el widget se omite).
 */
interface SavedReportWidgets
{
    /**
     * Primeras filas del reporte con los permisos y el alcance de quien mira; `$limit` 0 solo verifica el acceso.
     *
     * @return array<string, mixed>|null
     */
    public function widgetData(string $userId, EffectivePermissions $permissions, string $id, int $limit = 10): ?array;
}
