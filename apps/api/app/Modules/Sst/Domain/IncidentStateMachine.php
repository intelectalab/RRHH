<?php

namespace App\Modules\Sst\Domain;

use App\Shared\StateMachine\StateMachine;

/**
 * ME-35 · Incidente o accidente de SST: Reportado → Clasificado → En investigación → Con medidas en curso → Cerrado;
 * Reportado → Descartado. Una investigación que concluye sin medidas, con fundamento, también se cierra.
 */
final class IncidentStateMachine extends StateMachine
{
    public const UPDATE = 'update';

    public const CLASSIFY = 'classify';

    public const DISMISS = 'dismiss';

    public const INVESTIGATE = 'investigate';

    public const DEFINE_MEASURES = 'define_measures';

    public const CLOSE = 'close';

    public function transitions(): array
    {
        return [
            'reported' => [self::UPDATE => 'reported', self::CLASSIFY => 'classified', self::DISMISS => 'dismissed'],
            'classified' => [self::UPDATE => 'classified', self::INVESTIGATE => 'under_investigation'],
            'under_investigation' => [self::UPDATE => 'under_investigation', self::DEFINE_MEASURES => 'actions_in_progress', self::CLOSE => 'closed'],
            'actions_in_progress' => [self::UPDATE => 'actions_in_progress', self::CLOSE => 'closed'],
        ];
    }
}
