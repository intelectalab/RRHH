<?php

namespace App\Modules\PublicApi\Domain;

use App\Shared\StateMachine\StateMachine;

/**
 * API-4 · Estados de una suscripción de webhook (estados en base: active, paused, disabled_by_failures).
 *  - El administrador pausa y reanuda; reanudar también rehabilita una suscripción que el sistema marcó con error.
 *  - RN-API-05: agotados los intentos de una entrega, el sistema la marca con error (fail) y avisa.
 */
final class WebhookEndpointStateMachine extends StateMachine
{
    public const PAUSE = 'pause';

    public const RESUME = 'resume';

    public const FAIL = 'fail';

    public function transitions(): array
    {
        return [
            'active' => [self::PAUSE => 'paused', self::FAIL => 'disabled_by_failures'],
            'paused' => [self::RESUME => 'active'],
            'disabled_by_failures' => [self::RESUME => 'active', self::PAUSE => 'paused'],
        ];
    }

    /** Estado público del contrato. */
    public static function publicStatus(string $status): string
    {
        return $status === 'disabled_by_failures' ? 'failing' : $status;
    }
}
