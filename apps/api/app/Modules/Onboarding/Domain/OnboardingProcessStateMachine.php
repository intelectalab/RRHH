<?php

namespace App\Modules\Onboarding\Domain;

use App\Shared\StateMachine\StateMachine;

/**
 * ME-08 · Proceso de onboarding: pre-ingreso → en curso (al registrarse el alta) ⇄ pausado → completado; se cancela
 * desde pre-ingreso, en curso o pausado (ingreso anulado o cese).
 */
final class OnboardingProcessStateMachine extends StateMachine
{
    public const START = 'start';

    public const PAUSE = 'pause';

    public const RESUME = 'resume';

    public const COMPLETE = 'complete';

    public const CANCEL = 'cancel';

    public function transitions(): array
    {
        return [
            'preboarding' => [self::START => 'in_progress', self::CANCEL => 'cancelled'],
            'in_progress' => [self::PAUSE => 'paused', self::COMPLETE => 'completed', self::CANCEL => 'cancelled'],
            'paused' => [self::RESUME => 'in_progress', self::CANCEL => 'cancelled'],
            'completed' => [],
            'cancelled' => [],
        ];
    }
}
