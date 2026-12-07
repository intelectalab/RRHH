<?php

namespace App\Modules\Onboarding\Domain;

use App\Shared\StateMachine\StateMachine;

/**
 * ME-08 · Tarea del proceso: pendiente → completada u omitida (con motivo). Las de un proceso cancelado se anulan
 * (omitidas por el sistema).
 */
final class OnboardingTaskStateMachine extends StateMachine
{
    public const COMPLETE = 'complete';

    public const SKIP = 'skip';

    public function transitions(): array
    {
        return [
            'pending' => [self::COMPLETE => 'done', self::SKIP => 'skipped'],
            'in_progress' => [self::COMPLETE => 'done', self::SKIP => 'skipped'],
            'blocked' => [self::SKIP => 'skipped'],
            'done' => [],
            'skipped' => [],
        ];
    }
}
