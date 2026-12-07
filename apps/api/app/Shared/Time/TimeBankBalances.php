<?php

namespace App\Shared\Time;

/**
 * BHO-4 · Puerto para que ausencias (AUS-2) valide una ausencia compensatoria contra la bolsa de horas sin importar
 * el módulo de asistencia: cuánto descanso pide y cuánto saldo queda disponible (saldo menos lo reservado por otras
 * compensaciones en trámite). Devuelve null cuando la organización no lleva bolsa de horas (módulo apagado).
 */
interface TimeBankBalances
{
    /**
     * @return array{required_minutes: int, available_minutes: int}|null
     */
    public function compensatoryCheck(string $employmentId, string $startsOn, string $endsOn, ?string $hours, ?string $ignoreAbsenceId = null): ?array;
}
