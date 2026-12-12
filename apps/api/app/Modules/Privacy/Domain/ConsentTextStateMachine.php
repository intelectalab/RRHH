<?php

namespace App\Modules\Privacy\Domain;

use App\Shared\StateMachine\StateMachine;

/**
 * PRI-1 · Texto de consentimiento: borrador → publicado → retirado (al publicar otra versión de la misma finalidad).
 * Un texto publicado no cambia: la corrección es una versión nueva.
 */
final class ConsentTextStateMachine extends StateMachine
{
    public const UPDATE = 'update';

    public const PUBLISH = 'publish';

    public const RETIRE = 'retire';

    public function transitions(): array
    {
        return [
            'draft' => [self::UPDATE => 'draft', self::PUBLISH => 'published'],
            'published' => [self::RETIRE => 'retired'],
        ];
    }
}
