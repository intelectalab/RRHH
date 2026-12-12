<?php

namespace App\Modules\Privacy\Domain;

use App\Shared\StateMachine\StateMachine;

/**
 * PRI-3 · Banco de datos personales: borrador → inscrito ante la autoridad. Editar un banco inscrito lo deja «por
 * actualizar» hasta que se registra la actualización; cancelar es definitivo.
 */
final class DataBankStateMachine extends StateMachine
{
    public const UPDATE = 'update';

    public const REGISTER = 'register';

    public const CANCEL = 'cancel';

    public function transitions(): array
    {
        return [
            'draft' => [self::UPDATE => 'draft', self::REGISTER => 'registered', self::CANCEL => 'cancelled'],
            'registered' => [self::UPDATE => 'updated', self::CANCEL => 'cancelled'],
            'updated' => [self::UPDATE => 'updated', self::REGISTER => 'registered', self::CANCEL => 'cancelled'],
        ];
    }
}
