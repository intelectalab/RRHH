<?php

namespace App\Modules\Learning\Domain;

use App\Shared\StateMachine\StateMachine;

/**
 * LMS-1 · Curso: borrador → publicado → archivado. Solo un curso publicado es visible para los colaboradores y se
 * asigna; uno archivado deja de ofrecerse (sus inscripciones y certificados se conservan) y puede volver a publicarse.
 */
final class CourseStateMachine extends StateMachine
{
    public const PUBLISH = 'publish';

    public const ARCHIVE = 'archive';

    public function transitions(): array
    {
        return [
            'draft' => [self::PUBLISH => 'published', self::ARCHIVE => 'archived'],
            'published' => [self::ARCHIVE => 'archived'],
            'archived' => [self::PUBLISH => 'published'],
        ];
    }
}
