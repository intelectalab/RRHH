<?php

namespace App\Modules\Expenses\Domain;

use App\Shared\StateMachine\StateMachine;

/**
 * ME-33 · Anticipo de viático y rendición: solicitado → aprobado → entregado → por rendir → rendido → cerrado, con
 * rechazo y vencimiento sin rendir. Iniciar el plazo y vencer los hace el sistema; rendir, el titular.
 */
final class TravelAdvanceStateMachine extends StateMachine
{
    public const APPROVE = 'approve';

    public const REJECT = 'reject';

    public const DELIVER = 'deliver';

    public const START_SETTLEMENT = 'start_settlement';

    public const EXPIRE = 'expire';

    public const SETTLE = 'settle';

    public const CLOSE = 'close';

    public function transitions(): array
    {
        return [
            'requested' => [self::APPROVE => 'approved', self::REJECT => 'rejected'],
            'approved' => [self::DELIVER => 'paid'],
            'paid' => [self::START_SETTLEMENT => 'pending_settlement', self::SETTLE => 'settled'],
            'pending_settlement' => [self::SETTLE => 'settled', self::EXPIRE => 'overdue'],
            'overdue' => [self::SETTLE => 'settled'],
            'settled' => [self::CLOSE => 'closed'],
            'closed' => [],
            'rejected' => [],
        ];
    }
}
