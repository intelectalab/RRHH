<?php

namespace App\Modules\Surveys\Domain;

use App\Shared\StateMachine\StateMachine;

/**
 * ME-30 · Encuesta: borrador → programada → abierta → cerrada → resultados publicados → archivada.
 * Programar y lanzar fijan preguntas, población y anonimato (RN-ENC-04); cerrar calcula los resultados con el umbral.
 */
final class SurveyStateMachine extends StateMachine
{
    public const SCHEDULE = 'schedule';

    public const LAUNCH = 'launch';

    public const CLOSE = 'close';

    public const PUBLISH = 'publish';

    public const ARCHIVE = 'archive';

    public function transitions(): array
    {
        return [
            'draft' => [self::SCHEDULE => 'scheduled', self::LAUNCH => 'open'],
            'scheduled' => [self::LAUNCH => 'open'],
            'open' => [self::CLOSE => 'closed'],
            'closed' => [self::PUBLISH => 'results_published', self::ARCHIVE => 'archived'],
            'results_published' => [self::ARCHIVE => 'archived'],
            'archived' => [],
        ];
    }
}
