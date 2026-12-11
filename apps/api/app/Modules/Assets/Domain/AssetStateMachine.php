<?php

namespace App\Modules\Assets\Domain;

use App\Shared\StateMachine\StateMachine;

/**
 * ME-34 · Activo: disponible, asignado, mantenimiento, perdido y baja. Cada cambio es una acción (regla 3) y deja una
 * fila en el historial inalterable (asset_events). La baja es definitiva.
 */
final class AssetStateMachine extends StateMachine
{
    public const ASSIGN = 'assign';

    public const RETURN = 'return';

    public const SEND_TO_MAINTENANCE = 'send_to_maintenance';

    public const RELEASE = 'release';

    public const REPORT_LOST = 'report_lost';

    public const RECOVER = 'recover';

    public const RETIRE = 'retire';

    public function transitions(): array
    {
        return [
            'available' => [self::ASSIGN => 'assigned', self::SEND_TO_MAINTENANCE => 'maintenance', self::REPORT_LOST => 'lost', self::RETIRE => 'retired'],
            'assigned' => [self::RETURN => 'available', self::SEND_TO_MAINTENANCE => 'maintenance', self::REPORT_LOST => 'lost'],
            'maintenance' => [self::RELEASE => 'available', self::REPORT_LOST => 'lost', self::RETIRE => 'retired'],
            'lost' => [self::RECOVER => 'available', self::RETIRE => 'retired'],
            'retired' => [],
        ];
    }
}
