<?php

namespace App\Modules\Privacy\Domain;

use App\Shared\StateMachine\StateMachine;

/**
 * PRI-5 · Evaluación de impacto: borrador → en revisión → aprobada o rechazada. Una aprobada o rechazada no se edita:
 * se abre una versión nueva; al aprobar la nueva, la anterior aprobada queda desactualizada.
 */
final class ImpactAssessmentStateMachine extends StateMachine
{
    public const UPDATE = 'update';

    public const SUBMIT = 'submit';

    public const APPROVE = 'approve';

    public const REJECT = 'reject';

    public const NEW_VERSION = 'new_version';

    public const OUTDATE = 'outdate';

    public function transitions(): array
    {
        return [
            'draft' => [self::UPDATE => 'draft', self::SUBMIT => 'in_review'],
            'in_review' => [self::APPROVE => 'approved', self::REJECT => 'rejected'],
            'approved' => [self::NEW_VERSION => 'approved', self::OUTDATE => 'outdated'],
            'rejected' => [self::NEW_VERSION => 'rejected'],
        ];
    }
}
