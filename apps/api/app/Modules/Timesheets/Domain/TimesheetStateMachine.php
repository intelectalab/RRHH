<?php

namespace App\Modules\Timesheets\Domain;

use App\Shared\StateMachine\StateMachine;

/**
 * TSH-2 · TSH-3 · ME-18 · Hoja de tiempo: abierta → enviada → aprobada → bloqueada (cierre de planilla). El aprobador
 * la devuelve con motivo (enviada o aprobada → devuelta) y el titular la corrige y la vuelve a enviar. Una hoja
 * aprobada no se edita sin devolverla (RN-TSH-03); una bloqueada ya no cambia.
 */
final class TimesheetStateMachine extends StateMachine
{
    public const SUBMIT = 'submit';

    public const APPROVE = 'approve';

    /** «Devolver» (ME-18): el permiso y la ruta usan «reject». */
    public const REJECT = 'reject';

    /** Solo el sistema, al cerrar la planilla. */
    public const LOCK = 'lock';

    public function transitions(): array
    {
        return [
            'open' => [self::SUBMIT => 'submitted'],
            'rejected' => [self::SUBMIT => 'submitted'],
            'submitted' => [self::APPROVE => 'approved', self::REJECT => 'rejected'],
            'approved' => [self::REJECT => 'rejected', self::LOCK => 'locked'],
            'locked' => [],
        ];
    }

    /** Estados en que el titular puede cambiar sus horas. */
    public static function editable(string $status): bool
    {
        return in_array($status, ['open', 'rejected'], true);
    }
}
