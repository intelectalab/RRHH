<?php

namespace App\Modules\Offboarding\Domain;

use App\Shared\StateMachine\StateMachine;

/**
 * OFF-2 · Tarea de salida: pendiente (o en curso) → hecha u omitida. Solo una tarea opcional se omite.
 */
final class OffboardingTaskStateMachine extends StateMachine
{
    public const COMPLETE = 'complete';

    public const SKIP = 'skip';

    public function transitions(): array
    {
        return [
            'pending' => [self::COMPLETE => 'done', self::SKIP => 'skipped'],
            'in_progress' => [self::COMPLETE => 'done', self::SKIP => 'skipped'],
            'blocked' => [self::COMPLETE => 'done', self::SKIP => 'skipped'],
            'done' => [],
            'skipped' => [],
        ];
    }
}
