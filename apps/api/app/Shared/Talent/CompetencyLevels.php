<?php

namespace App\Shared\Talent;

/**
 * CMP-4 · Puerto para registrar el nivel observado de una competencia de una persona desde otros módulos (por ejemplo,
 * el resultado publicado de una evaluación de desempeño, fuente «review»). Guarda fuente, fecha, autor y la escala
 * vigente de la competencia (RN-CMP-02, RN-CMP-05) y emite competency.level_recorded.
 */
interface CompetencyLevels
{
    /**
     * @param  string  $source  review, assessment, manager, certification o course
     * @return string id del registro
     */
    public function record(string $employmentId, string $competencyId, string $level, string $source, string $assessedOn, ?string $recordedByUserId = null, ?string $reviewId = null, ?string $comment = null): string;

    /**
     * Nivel vigente por competencia: el más reciente de la fuente de mayor jerarquía (RN-CMP-02).
     *
     * @return array<string, array{level: string, source: string, assessed_on: string, scale_max: ?int}>
     */
    public function current(string $employmentId): array;
}
