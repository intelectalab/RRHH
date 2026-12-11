<?php

namespace App\Modules\Sst\Domain;

use App\Shared\StateMachine\StateMachine;

/**
 * SST-3 · Inspección: programada → realizada (con su lista de verificación y hallazgos) o cancelada con motivo.
 */
final class InspectionStateMachine extends StateMachine
{
    public const UPDATE = 'update';

    public const COMPLETE = 'complete';

    public const CANCEL = 'cancel';

    public function transitions(): array
    {
        return [
            'scheduled' => [self::UPDATE => 'scheduled', self::COMPLETE => 'done', self::CANCEL => 'cancelled'],
        ];
    }
}
