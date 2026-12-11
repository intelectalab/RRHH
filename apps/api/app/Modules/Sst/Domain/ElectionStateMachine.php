<?php

namespace App\Modules\Sst\Domain;

use App\Shared\StateMachine\StateMachine;

/**
 * ME-46 · Proceso electoral del comité (o supervisor) de SST: Planificado → Comunicado → Convocado → Junta electoral
 * conformada → Inscripción de candidatos → Candidatos publicados → En votación → Escrutado → Proclamado → Instalado;
 * se anula con motivo desde cualquier etapa entre Comunicado y Escrutado.
 */
final class ElectionStateMachine extends StateMachine
{
    public const COMMUNICATE = 'communicate';

    public const CALL = 'call';

    public const FORM_BOARD = 'form_board';

    public const OPEN_NOMINATIONS = 'open_nominations';

    public const PUBLISH_CANDIDATES = 'publish_candidates';

    public const OPEN_VOTING = 'open_voting';

    public const COUNT = 'count';

    public const PROCLAIM = 'proclaim';

    public const INSTALL = 'install';

    public const ANNUL = 'annul';

    public function transitions(): array
    {
        return [
            'planned' => [self::COMMUNICATE => 'notified'],
            'notified' => [self::CALL => 'called', self::ANNUL => 'annulled'],
            'called' => [self::FORM_BOARD => 'board_formed', self::ANNUL => 'annulled'],
            'board_formed' => [self::OPEN_NOMINATIONS => 'nominations', self::ANNUL => 'annulled'],
            'nominations' => [self::PUBLISH_CANDIDATES => 'candidates_published', self::ANNUL => 'annulled'],
            'candidates_published' => [self::OPEN_VOTING => 'voting', self::ANNUL => 'annulled'],
            'voting' => [self::COUNT => 'counted', self::ANNUL => 'annulled'],
            'counted' => [self::PROCLAIM => 'proclaimed', self::ANNUL => 'annulled'],
            'proclaimed' => [self::INSTALL => 'installed'],
        ];
    }
}
