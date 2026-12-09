<?php

namespace App\Modules\Performance\Domain;

/**
 * DES-4 · DES-6 · Cálculo del resultado de un evaluado a partir de sus evaluaciones enviadas.
 *
 * - RN-DES-04: cada evaluación se resume por sección (promedio de sus calificaciones) y se pondera con el peso de la
 *   sección; el resultado del evaluado pondera a cada tipo de evaluador con el peso de la campaña. Los tipos sin
 *   respuestas no cuentan y los pesos de los presentes se reparten de nuevo (el reparto queda en la explicación).
 * - RN-DES-02: pares y subordinados con menos respuestas que el mínimo de anonimato no se muestran desglosados: se
 *   juntan en «otros evaluadores» y, si aun así no llegan al mínimo, se omiten del desglose (cuentan en el total).
 * - Por competencia: promedio de todas las respuestas, con el mismo cuidado de anonimato en su desglose.
 *
 * Es aritmética de calificaciones (no montos): se redondea a tres decimales, como la columna numeric(6,3).
 */
final class ResultCalculator
{
    public const ANONYMOUS_RELATIONSHIPS = ['peer', 'direct_report'];

    /**
     * @param  array<int, array{id: string, kind: string, weight: string|float|int|null}>  $sections
     * @param  array<int, array{relationship: string, answers: array<int, array{section_id: string|null, competency_id: string|null, rating: string|float|int|null}>}>  $reviews  evaluaciones enviadas
     * @param  array<string, string|float|int|null>  $relationshipWeights  self, manager, peer, direct_report, other
     * @param  array<int, array{value: string|float|int, label: string}>  $levels  niveles de la escala
     * @return array{score: string|null, label: string|null, by_relationship: array<int, array{relationship: string, responses: int, score: string|null, weight: string}>, hidden: array<int, string>, by_competency: array<int, array{competency_id: string, score: string|null, responses: int, by_relationship: array<string, string|null>}>, by_section: array<int, array{section_id: string, score: string|null}>, responses: int}
     */
    public function calculate(array $sections, array $reviews, array $relationshipWeights, int $minAnonymous, array $levels): array
    {
        $sectionWeights = [];
        foreach ($sections as $s) {
            if (in_array($s['kind'], ['competencies', 'goals', 'questions'], true)) {
                $sectionWeights[$s['id']] = $s['weight'] === null ? 1.0 : max(0.0, (float) $s['weight']);
            }
        }

        // Puntaje de cada evaluación y acumulados por sección y competencia.
        $byRel = [];
        $bySection = [];
        $byCompetency = [];
        foreach ($reviews as $review) {
            $perSection = [];
            foreach ($review['answers'] as $a) {
                if ($a['rating'] === null || $a['rating'] === '' || $a['section_id'] === null || ! isset($sectionWeights[$a['section_id']])) {
                    continue;
                }
                $r = (float) $a['rating'];
                $perSection[$a['section_id']][] = $r;
                $bySection[$a['section_id']][] = $r;
                if ($a['competency_id'] !== null) {
                    $byCompetency[$a['competency_id']][$review['relationship']][] = $r;
                }
            }
            $score = $this->weighted(array_map(fn (array $v): float => array_sum($v) / count($v), $perSection), $sectionWeights);
            if ($score !== null) {
                $byRel[$review['relationship']][] = $score;
            }
        }

        // Total con los pesos por tipo de evaluador (los tipos sin respuestas no cuentan).
        $relAvg = array_map(fn (array $v): float => array_sum($v) / count($v), $byRel);
        $weights = [];
        foreach (array_keys($relAvg) as $rel) {
            $w = $relationshipWeights[$rel] ?? null;
            $weights[$rel] = $w === null || $w === '' ? 1.0 : max(0.0, (float) $w);
        }
        $total = $this->weighted($relAvg, $weights);
        $sumW = array_sum($weights);

        // Desglose por tipo con anonimato (RN-DES-02).
        $display = [];
        $hidden = [];
        $merged = [];
        foreach ($byRel as $rel => $scores) {
            if (in_array($rel, self::ANONYMOUS_RELATIONSHIPS, true) && count($scores) < $minAnonymous) {
                $merged = array_merge($merged, $scores);
                $hidden[] = $rel;

                continue;
            }
            $display[] = ['relationship' => $rel, 'responses' => count($scores), 'score' => $this->round(array_sum($scores) / count($scores)),
                'weight' => $this->round($sumW > 0 ? ($weights[$rel] / $sumW) * 100 : 0.0) ?? '0.000'];
        }
        if ($merged !== []) {
            $others = $byRel['other'] ?? [];
            if (count($merged) + count($others) >= $minAnonymous) {
                // Se juntan con «otros evaluadores».
                $display = array_values(array_filter($display, fn (array $d): bool => $d['relationship'] !== 'other'));
                $all = array_merge($merged, $others);
                $w = array_sum(array_map(fn (string $r): float => $weights[$r] ?? 0.0, array_merge($hidden, isset($byRel['other']) ? ['other'] : [])));
                $display[] = ['relationship' => 'other', 'responses' => count($all), 'score' => $this->round(array_sum($all) / count($all)),
                    'weight' => $this->round($sumW > 0 ? ($w / $sumW) * 100 : 0.0) ?? '0.000'];
            }
        }
        usort($display, fn (array $a, array $b): int => $this->order($a['relationship']) <=> $this->order($b['relationship']));

        $competencies = [];
        foreach ($byCompetency as $competencyId => $rels) {
            $all = array_merge(...array_values($rels));
            $detail = [];
            foreach ($rels as $rel => $v) {
                if (in_array($rel, self::ANONYMOUS_RELATIONSHIPS, true) && count($v) < $minAnonymous) {
                    continue;
                }
                $detail[$rel] = $this->round(array_sum($v) / count($v));
            }
            $competencies[] = ['competency_id' => (string) $competencyId, 'score' => $this->round(array_sum($all) / count($all)), 'responses' => count($all), 'by_relationship' => $detail];
        }

        $sectionsOut = [];
        foreach ($bySection as $sid => $v) {
            $sectionsOut[] = ['section_id' => (string) $sid, 'score' => $this->round(array_sum($v) / count($v))];
        }

        $rounded = $this->round($total);

        return ['score' => $rounded, 'label' => $rounded === null ? null : $this->label((float) $rounded, $levels), 'by_relationship' => $display,
            'hidden' => array_values(array_unique($hidden)), 'by_competency' => $competencies, 'by_section' => $sectionsOut, 'responses' => count($reviews)];
    }

    /**
     * Nivel de la escala que corresponde a un puntaje: el más alto cuyo valor no supera el puntaje.
     *
     * @param  array<int, array{value: string|float|int, label: string}>  $levels
     */
    public function label(float $score, array $levels): ?string
    {
        usort($levels, fn (array $a, array $b): int => (float) $a['value'] <=> (float) $b['value']);
        $label = null;
        foreach ($levels as $l) {
            if ((float) $l['value'] <= $score + 0.0005) {
                $label = $l['label'];
            }
        }

        return $label ?? ($levels[0]['label'] ?? null);
    }

    /**
     * @param  array<string, float>  $values
     * @param  array<string, float>  $weights
     */
    private function weighted(array $values, array $weights): ?float
    {
        $num = 0.0;
        $den = 0.0;
        foreach ($values as $k => $v) {
            $w = $weights[$k] ?? 1.0;
            $num += $v * $w;
            $den += $w;
        }
        if ($values === []) {
            return null;
        }

        return $den > 0 ? $num / $den : array_sum($values) / count($values);
    }

    private function round(?float $v): ?string
    {
        return $v === null ? null : number_format(round($v, 3), 3, '.', '');
    }

    private function order(string $rel): int
    {
        return (int) array_search($rel, ['self', 'manager', 'peer', 'direct_report', 'other'], true);
    }
}
