<?php

namespace App\Modules\Payroll\Domain;

use App\Shared\StateMachine\StateMachine;

/**
 * PRV-2 · PRV-3 · Asiento contable: borrador → exportado (archivo o API, RN-PRV-01: solo si cuadra y no le falta
 * regla) → contabilizado con la referencia del ERP. Un asiento exportado no se modifica (RN-PRV-06): se revierte
 * con otro asiento. Al reabrir el periodo el borrador se anula (RN-PRV-07).
 */
final class JournalEntryStateMachine extends StateMachine
{
    public function transitions(): array
    {
        return [
            'draft' => ['export' => 'exported', 'post' => 'posted', 'void' => 'voided'],
            'approved' => ['export' => 'exported', 'post' => 'posted', 'void' => 'voided'],
            'exported' => ['export' => 'exported', 'post' => 'posted', 'reverse' => 'exported'],
            'posted' => ['reverse' => 'posted'],
            'voided' => [],
        ];
    }
}
