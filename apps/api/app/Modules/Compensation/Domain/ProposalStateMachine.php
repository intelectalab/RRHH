<?php

namespace App\Modules\Compensation\Domain;

use App\Shared\StateMachine\StateMachine;

/**
 * COM-4 · Propuesta de incremento: el jefe la arma (borrador) y la envía; RRHH la aprueba o la rechaza; finanzas y
 * dirección la aprueban al aprobar su etapa de la campaña; al aplicar la campaña queda aplicada. Una devolución de la
 * campaña la reabre a borrador (salvo las rechazadas).
 */
final class ProposalStateMachine extends StateMachine
{
    public const SUBMIT = 'submit';

    public const APPROVE = 'approve';

    public const REJECT = 'reject';

    public const FINANCE_APPROVE = 'finance_approve';

    public const EXECUTIVE_APPROVE = 'executive_approve';

    public const REOPEN = 'reopen';

    public const APPLY = 'apply';

    public function transitions(): array
    {
        return [
            'draft' => [self::SUBMIT => 'submitted', self::REJECT => 'rejected'],
            'submitted' => [self::APPROVE => 'hr_approved', self::REJECT => 'rejected', self::REOPEN => 'draft'],
            'hr_approved' => [self::FINANCE_APPROVE => 'finance_approved', self::REJECT => 'rejected', self::REOPEN => 'draft'],
            'finance_approved' => [self::EXECUTIVE_APPROVE => 'approved', self::REOPEN => 'draft'],
            'approved' => [self::APPLY => 'applied'],
            'rejected' => [],
            'applied' => [],
        ];
    }
}
