<?php

namespace App\Modules\Sst\Domain;

use App\Shared\StateMachine\StateMachine;

/**
 * SST-2 · Matriz IPERC versionada: borrador (editable) → aprobada → reemplazada por la versión siguiente al aprobarse
 * esta. Las versiones anteriores se conservan.
 */
final class RiskMatrixStateMachine extends StateMachine
{
    public const UPDATE = 'update';

    public const APPROVE = 'approve';

    public const SUPERSEDE = 'supersede';

    public function transitions(): array
    {
        return [
            'draft' => [self::UPDATE => 'draft', self::APPROVE => 'approved'],
            'approved' => [self::SUPERSEDE => 'superseded'],
        ];
    }
}
