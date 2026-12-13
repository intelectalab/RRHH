<?php

namespace App\Shared\Time;

use App\Shared\Exceptions\AyniException;

/**
 * WHA-4 · Contrato público para pedir vacaciones desde un canal distinto del portal (WhatsApp). Lo implementa el
 * módulo Vacations con el mismo servicio que el portal: mismas reglas (saldo, anticipación, fraccionamiento, solapes,
 * periodo cerrado), el mismo flujo de aprobación y la misma auditoría; solo cambia el origen (RN-WHA-04).
 */
interface VacationRequestChannel
{
    /**
     * Revisa las fechas sin escribir nada, como la simulación del portal con el rol de colaborador.
     *
     * @return array{days: string, available: string, blocking: list<string>, warnings: list<string>}
     */
    public function evaluate(string $employmentId, string $startsOn, string $endsOn): array;

    /**
     * Crea la solicitud y la envía a aprobación como lo haría el titular en el portal.
     *
     * @return array{id: string, status: string, days: string, approval_request_id: string|null}
     *
     * @throws AyniException si una regla lo impide (el mismo error que en el portal)
     */
    public function requestAndSubmit(string $employmentId, string $startsOn, string $endsOn, string $userId, string $channel): array;
}
