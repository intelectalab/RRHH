<?php

namespace App\Modules\Payroll\Domain;

use App\Shared\StateMachine\StateMachine;

/**
 * LOC-1 · Contrato de servicios del locador: borrador (lo económico se edita) → activo (recibe recibos) → terminado
 * (cierra su vigencia con motivo). Renovar un activo crea otro contrato enlazado y termina el anterior el día previo
 * al inicio del nuevo (regla 2: nada se sobrescribe). Un borrador se anula sin efecto.
 */
final class ContractorEngagementStateMachine extends StateMachine
{
    public function transitions(): array
    {
        return [
            'draft' => ['activate' => 'active', 'cancel' => 'cancelled'],
            'active' => ['end' => 'ended', 'renew' => 'ended'],
            'ended' => [],
            'cancelled' => [],
        ];
    }
}
