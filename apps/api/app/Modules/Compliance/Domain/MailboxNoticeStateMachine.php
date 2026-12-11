<?php

namespace App\Modules\Compliance\Domain;

use App\Shared\StateMachine\StateMachine;

/**
 * ME-45 · Requerimiento de la autoridad (casilla electrónica): registrado → asignado → en preparación → respondido →
 * cerrado. Al pasar el plazo sin respuesta queda vencido; un vencido todavía se puede responder (fuera de plazo).
 * En la tabla: new, assigned, in_preparation, answered, overdue, archived.
 */
final class MailboxNoticeStateMachine extends StateMachine
{
    public const ASSIGN = 'assign';

    public const PREPARE = 'prepare';

    public const ANSWER = 'answer';

    public const EXPIRE = 'expire';

    public const CLOSE = 'close';

    public const UPDATE = 'update';

    public function transitions(): array
    {
        return [
            'new' => [self::ASSIGN => 'assigned', self::EXPIRE => 'overdue', self::UPDATE => 'new'],
            'assigned' => [self::ASSIGN => 'assigned', self::PREPARE => 'in_preparation', self::ANSWER => 'answered', self::EXPIRE => 'overdue', self::UPDATE => 'assigned'],
            'in_preparation' => [self::ASSIGN => 'in_preparation', self::ANSWER => 'answered', self::EXPIRE => 'overdue', self::UPDATE => 'in_preparation'],
            'overdue' => [self::ASSIGN => 'overdue', self::ANSWER => 'answered', self::CLOSE => 'archived'],
            'answered' => [self::CLOSE => 'archived'],
            'archived' => [],
        ];
    }
}
