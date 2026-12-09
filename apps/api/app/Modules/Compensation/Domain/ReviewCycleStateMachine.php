<?php

namespace App\Modules\Compensation\Domain;

use App\Shared\StateMachine\StateMachine;

/**
 * COM-4 · ME-29 · Campaña de revisión salarial: borrador → propuestas de jefes → revisión de RRHH → aprobación de
 * finanzas → aprobación de dirección → aprobada → aplicada. Cada etapa de aprobación puede devolver a propuestas;
 * se cancela con motivo mientras no esté aplicada. Una etapa no empieza sin aprobar la anterior (RN-COM-04) y una
 * campaña aplicada no cambia (RN-COM-05).
 */
final class ReviewCycleStateMachine extends StateMachine
{
    public const LAUNCH = 'launch';

    public const CLOSE_PROPOSALS = 'close_proposals';

    public const SEND_TO_FINANCE = 'send_to_finance';

    public const APPROVE = 'approve';

    public const RETURN = 'return';

    public const APPLY = 'apply';

    public const CANCEL = 'cancel';

    public function transitions(): array
    {
        return [
            'draft' => [self::LAUNCH => 'open', self::CANCEL => 'cancelled'],
            'open' => [self::CLOSE_PROPOSALS => 'hr_review', self::CANCEL => 'cancelled'],
            'hr_review' => [self::SEND_TO_FINANCE => 'finance_review', self::RETURN => 'open', self::CANCEL => 'cancelled'],
            'finance_review' => [self::APPROVE => 'executive_review', self::RETURN => 'open', self::CANCEL => 'cancelled'],
            'executive_review' => [self::APPROVE => 'approved', self::RETURN => 'open', self::CANCEL => 'cancelled'],
            'approved' => [self::APPLY => 'applied', self::CANCEL => 'cancelled'],
            'applied' => [],
            'cancelled' => [],
        ];
    }
}
