<?php

namespace App\Modules\Payroll\Domain;

use App\Shared\StateMachine\StateMachine;

/**
 * LOC-2 · LOC-3 · Recibo por honorarios: recibido → aprobado (conformidad del responsable del servicio o del flujo
 * publicado) → pagado (lote bancario confirmado o pago registrado, con la retención a la fecha de pago). Sin
 * conformidad no entra al pago (RN-LOC-03). Rechazado y anulado no vuelven; un recibo corregido se registra de nuevo.
 */
final class ContractorInvoiceStateMachine extends StateMachine
{
    public function transitions(): array
    {
        return [
            'received' => ['approve' => 'approved', 'reject' => 'rejected', 'void' => 'voided'],
            'approved' => ['mark_paid' => 'paid', 'void' => 'voided'],
            'rejected' => [],
            'paid' => [],
            'voided' => [],
        ];
    }
}
