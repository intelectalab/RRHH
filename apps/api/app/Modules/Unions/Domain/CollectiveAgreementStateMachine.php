<?php

namespace App\Modules\Unions\Domain;

use App\Shared\StateMachine\StateMachine;

/**
 * SIN-4 · Convenio colectivo: en negociación → vigente (activar) → vencido (al pasar su fin, por el barrido diario).
 * La continuidad de un convenio vencido es una decisión registrada por RR.HH. (RN-SIN-06), no un cambio de estado.
 */
final class CollectiveAgreementStateMachine extends StateMachine
{
    public const ACTIVATE = 'activate';

    public const EXPIRE = 'expire';

    public const UPDATE = 'update';

    public const ADD_CLAUSE = 'add_clause';

    public const DECIDE_CONTINUITY = 'decide_continuity';

    public function transitions(): array
    {
        return [
            'negotiating' => [self::ACTIVATE => 'active', self::UPDATE => 'negotiating', self::ADD_CLAUSE => 'negotiating'],
            'active' => [self::EXPIRE => 'expired', self::ADD_CLAUSE => 'active', self::DECIDE_CONTINUITY => 'active'],
            'expired' => [self::DECIDE_CONTINUITY => 'expired'],
        ];
    }
}
