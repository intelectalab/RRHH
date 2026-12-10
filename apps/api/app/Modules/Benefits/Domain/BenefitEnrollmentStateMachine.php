<?php

namespace App\Modules\Benefits\Domain;

use App\Shared\StateMachine\StateMachine;

/**
 * BNF-3 · Inscripción a un beneficio: solicitada → activa (aprobada) o rechazada; el colaborador puede retirar su
 * solicitud (cancelada); una activa termina (fin manual, por dejar de ser elegible o por cese · RN-BNF-04).
 */
final class BenefitEnrollmentStateMachine extends StateMachine
{
    public const APPROVE = 'approve';

    public const REJECT = 'reject';

    public const CANCEL = 'cancel';

    public const END = 'end';

    public function transitions(): array
    {
        return [
            'requested' => [self::APPROVE => 'active', self::REJECT => 'rejected', self::CANCEL => 'cancelled'],
            'active' => [self::END => 'ended'],
        ];
    }
}
