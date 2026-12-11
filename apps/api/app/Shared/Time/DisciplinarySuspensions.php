<?php

namespace App\Shared\Time;

/**
 * DIS-3 · RN-DIS-05 · Puerto por el que el caso disciplinario crea la ausencia sin goce de una suspensión, sin importar
 * las clases del módulo de ausencias. La ausencia queda registrada por RRHH (sin flujo de aprobación) con la carta de
 * la medida como sustento; asistencia y planilla la leen como cualquier otra ausencia.
 */
interface DisciplinarySuspensions
{
    /**
     * @return string id de la ausencia creada
     */
    public function register(string $employmentId, string $startsOn, string $endsOn, string $reason, string $letterPdf, string $letterName, string $userId): string;
}
