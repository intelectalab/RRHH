<?php

namespace App\Modules\Recruiting\Domain;

use App\Shared\StateMachine\StateMachine;

/**
 * ME-07 · Oferta laboral: borrador → en revisión → en aprobación → aprobada → enviada → aceptada | rechazada | vencida.
 * Devolver (revisor o aprobador) vuelve al borrador con observaciones; retirar procede desde aprobada o enviada y la
 * oferta se conserva (RN-ENT-07: los cambios van en una versión nueva). En base: draft, in_review, pending_approval,
 * approved, sent, accepted, declined, expired, withdrawn.
 */
final class JobOfferStateMachine extends StateMachine
{
    public function transitions(): array
    {
        return [
            'draft' => ['review' => 'in_review'],
            'in_review' => ['submit' => 'pending_approval', 'return' => 'draft'],
            'pending_approval' => ['approve' => 'approved', 'return' => 'draft'],
            'approved' => ['send' => 'sent', 'withdraw' => 'withdrawn'],
            'sent' => ['accept' => 'accepted', 'decline' => 'declined', 'expire' => 'expired', 'withdraw' => 'withdrawn'],
            'accepted' => [],
            'declined' => [],
            'expired' => [],
            'withdrawn' => [],
        ];
    }
}
