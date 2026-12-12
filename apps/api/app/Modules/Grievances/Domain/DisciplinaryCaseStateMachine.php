<?php

namespace App\Modules\Grievances\Domain;

use App\Shared\StateMachine\StateMachine;

/**
 * ME-38 · Caso disciplinario: abierto → imputación notificada → en descargos → en evaluación → decidido → medida
 * notificada → cerrado, o archivado sin medida. Los descargos se abren con la constancia de notificación y se dan por
 * recibidos con el escrito del trabajador o al vencer el plazo sin él (RN-DIS-01).
 */
final class DisciplinaryCaseStateMachine extends StateMachine
{
    public const NOTIFY_CHARGE = 'notify_charge';

    public const OPEN_DEFENSE = 'open_defense';

    public const RECEIVE_DEFENSE = 'receive_defense';

    public const DECIDE = 'decide';

    public const ARCHIVE = 'archive';

    public const NOTIFY_MEASURE = 'notify_measure';

    public const CLOSE = 'close';

    public function transitions(): array
    {
        return [
            'open' => [self::NOTIFY_CHARGE => 'charges_notified', self::ARCHIVE => 'dismissed'],
            'charges_notified' => [self::OPEN_DEFENSE => 'awaiting_defense'],
            'awaiting_defense' => [self::RECEIVE_DEFENSE => 'under_review'],
            'under_review' => [self::DECIDE => 'decided', self::ARCHIVE => 'dismissed'],
            'decided' => [self::NOTIFY_MEASURE => 'sanctioned'],
            'sanctioned' => [self::CLOSE => 'closed'],
            'closed' => [],
            'dismissed' => [],
        ];
    }
}
