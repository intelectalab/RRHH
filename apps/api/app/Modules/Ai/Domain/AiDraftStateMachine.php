<?php

namespace App\Modules\Ai\Domain;

use App\Shared\StateMachine\StateMachine;

/**
 * IAR-4 · Borrador de IA: propuesto → aceptado (tal cual), editado (aceptado con cambios de la persona) o rechazado
 * (descartado o reemplazado por una regeneración). Mientras está propuesto se rotula como borrador de IA; aceptarlo no
 * publica nada: la persona lo usa en el flujo normal con su propio permiso (IAR-8).
 */
final class AiDraftStateMachine extends StateMachine
{
    public const ACCEPT = 'accept';

    public const ACCEPT_EDITED = 'accept_edited';

    public const DISCARD = 'discard';

    public const REGENERATE = 'regenerate';

    public function transitions(): array
    {
        return [
            'proposed' => [self::ACCEPT => 'accepted', self::ACCEPT_EDITED => 'edited', self::DISCARD => 'rejected', self::REGENERATE => 'rejected'],
            'accepted' => [],
            'edited' => [],
            'rejected' => [],
        ];
    }

    /**
     * @return list<string>
     */
    public function userActions(string $status): array
    {
        return array_values(array_filter($this->allowedActions($status), fn (string $a): bool => $a !== self::ACCEPT_EDITED));
    }
}
