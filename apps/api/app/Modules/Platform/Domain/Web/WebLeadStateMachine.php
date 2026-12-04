<?php

namespace App\Modules\Platform\Domain\Web;

use App\Shared\StateMachine\StateMachine;

/**
 * WEB-13 · Lead del sitio: nuevo → contactado → calificado → convertido, y descartado desde cualquier punto abierto.
 * Asignar un responsable no cambia el estado (queda en el historial del lead). Un lead descartado se puede retomar.
 */
final class WebLeadStateMachine extends StateMachine
{
    public const CONTACT = 'contact';

    public const QUALIFY = 'qualify';

    public const CONVERT = 'convert';

    public const DISCARD = 'discard';

    public const REOPEN = 'reopen';

    public function transitions(): array
    {
        return [
            'new' => [self::CONTACT => 'contacted', self::QUALIFY => 'qualified', self::CONVERT => 'converted', self::DISCARD => 'discarded'],
            'contacted' => [self::QUALIFY => 'qualified', self::CONVERT => 'converted', self::DISCARD => 'discarded'],
            'qualified' => [self::CONVERT => 'converted', self::DISCARD => 'discarded'],
            'discarded' => [self::REOPEN => 'new'],
        ];
    }
}
