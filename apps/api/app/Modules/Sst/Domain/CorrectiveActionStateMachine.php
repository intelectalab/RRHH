<?php

namespace App\Modules\Sst\Domain;

use App\Shared\StateMachine\StateMachine;

/**
 * ME-36 · Medida correctiva: Pendiente (open) → En curso → Ejecutada (done) → Verificada; vence por plazo (sistema),
 * se descarta con motivo y la verificación puede rechazarse (vuelve a En curso).
 */
final class CorrectiveActionStateMachine extends StateMachine
{
    public const START = 'start';

    public const EXECUTE = 'execute';

    public const VERIFY = 'verify';

    public const REJECT = 'reject_verification';

    public const EXPIRE = 'expire';

    public const DISCARD = 'discard';

    public function transitions(): array
    {
        return [
            'open' => [self::START => 'in_progress', self::EXECUTE => 'done', self::EXPIRE => 'overdue', self::DISCARD => 'cancelled'],
            'in_progress' => [self::EXECUTE => 'done', self::EXPIRE => 'overdue', self::DISCARD => 'cancelled'],
            'overdue' => [self::EXECUTE => 'done', self::DISCARD => 'cancelled'],
            'done' => [self::VERIFY => 'verified', self::REJECT => 'in_progress'],
        ];
    }
}
