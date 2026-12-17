<?php

namespace App\Shared\StateMachine;

use App\Shared\Exceptions\InvalidTransitionException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * QA-9 · Transiciones seguras ante concurrencia: dentro de la transacción de la acción se bloquea la fila y se exige
 * que siga en el estado con el que se validó. Dos aprobaciones (o aprobar y rechazar) simultáneas producen un solo
 * efecto; la segunda recibe 409 invalid_transition con el estado nuevo.
 */
final class StatusLock
{
    public static function hold(Model $row, StateMachine $machine, string $column = 'status'): void
    {
        $current = (string) DB::table($row->getTable())->where($row->getKeyName(), $row->getKey())->lockForUpdate()->value($column);
        if ($current !== (string) $row->getOriginal($column)) {
            throw new InvalidTransitionException($current, $machine->allowedActions($current));
        }
    }
}
