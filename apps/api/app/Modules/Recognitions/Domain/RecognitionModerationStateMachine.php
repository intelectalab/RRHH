<?php

namespace App\Modules\Recognitions\Domain;

use App\Shared\StateMachine\StateMachine;

/**
 * REC-3 · RN-REC-03 · Moderación de un reconocimiento o de un comentario del muro: visible → oculto, con motivo y sin
 * borrarlo. No se vuelve a mostrar: si hizo falta ocultarlo, el autor puede publicar otro.
 */
final class RecognitionModerationStateMachine extends StateMachine
{
    public const HIDE = 'hide';

    public function transitions(): array
    {
        return [
            'visible' => [self::HIDE => 'hidden'],
            'hidden' => [],
        ];
    }
}
