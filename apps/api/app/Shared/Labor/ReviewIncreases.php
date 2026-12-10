<?php

namespace App\Shared\Labor;

/**
 * COM-6 · Puerto para registrar un aumento aprobado en una campaña de revisión salarial.
 *
 * Core HR es dueño de la compensación con vigencia: cierra la fila vigente el día anterior a la fecha efectiva e
 * inserta otra enlazada a la propuesta (nunca UPDATE del monto). Compensación solo pide el registro por este puerto.
 */
interface ReviewIncreases
{
    /**
     * Registra el nuevo sueldo desde $effectiveOn y devuelve el id de la fila de compensación creada.
     */
    public function apply(string $employmentId, string $amount, string $currency, string $effectiveOn, string $proposalId, string $userId): string;
}
