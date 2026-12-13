<?php

namespace App\Modules\Integrations\Domain;

use App\Shared\StateMachine\StateMachine;

/**
 * INT-1 · Integración instalada: nace en borrador, se activa (sin desplegar), puede pausarse a mano o quedar con error
 * por una sincronización fallida (RN-INT-03); tras integraciones.fallos_para_pausar fallos seguidos se pausa sola
 * (RN-INT-06). Desconectar la retira (papelera) y borra sus credenciales.
 */
final class IntegrationStateMachine extends StateMachine
{
    public const ACTIVATE = 'activate';

    public const PAUSE = 'pause';

    public const DISCONNECT = 'disconnect';

    public function transitions(): array
    {
        return [
            'draft' => [self::ACTIVATE => 'active', self::DISCONNECT => 'paused'],
            'active' => [self::PAUSE => 'paused', self::DISCONNECT => 'paused'],
            'error' => [self::ACTIVATE => 'active', self::PAUSE => 'paused', self::DISCONNECT => 'paused'],
            'paused' => [self::ACTIVATE => 'active', self::DISCONNECT => 'paused'],
        ];
    }

    /** Sincronizar no cambia el estado, pero solo procede activa o con error (para reintentar). */
    public function canSync(string $status): bool
    {
        return in_array($status, ['active', 'error'], true);
    }
}
