<?php

namespace App\Modules\Learning\Domain;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * LMS-3 · Califica un intento en el servidor (regla 11: el navegador no calcula notas). Las preguntas abiertas no se
 * califican solas: quedan fuera del puntaje. La nota es puntos obtenidos sobre puntos posibles × 100, con dos
 * decimales exactos.
 */
final class AssessmentGrader
{
    /**
     * @param  list<array{id: string, kind: string, correct_answer: mixed, points: string}>  $questions
     * @param  array<string, mixed>  $answers  pregunta => respuesta
     * @return array{score: string, earned: string, possible: string, results: array<string, bool|null>}
     */
    public static function grade(array $questions, array $answers): array
    {
        $earned = BigDecimal::zero();
        $possible = BigDecimal::zero();
        $results = [];
        foreach ($questions as $q) {
            if ($q['kind'] === 'open') {
                $results[$q['id']] = null;

                continue;
            }
            $points = BigDecimal::of($q['points']);
            $possible = $possible->plus($points);
            $ok = self::matches($q['kind'], $q['correct_answer'], $answers[$q['id']] ?? null);
            $results[$q['id']] = $ok;
            if ($ok) {
                $earned = $earned->plus($points);
            }
        }
        $score = $possible->isZero() ? BigDecimal::of('100') : $earned->multipliedBy(100)->dividedBy($possible, 2, RoundingMode::HALF_UP);

        return ['score' => (string) $score->toScale(2, RoundingMode::HALF_UP), 'earned' => (string) $earned, 'possible' => (string) $possible, 'results' => $results];
    }

    public static function passes(string $score, ?string $passingScore): bool
    {
        return $passingScore === null || BigDecimal::of($score)->isGreaterThanOrEqualTo(BigDecimal::of($passingScore));
    }

    private static function matches(string $kind, mixed $correct, mixed $given): bool
    {
        if ($given === null) {
            return false;
        }
        if ($kind === 'multiple') {
            $c = array_map(fn ($v): string => is_scalar($v) ? (string) $v : '', is_array($correct) ? $correct : [$correct]);
            $g = array_map(fn ($v): string => is_scalar($v) ? (string) $v : '', is_array($given) ? $given : [$given]);
            $g = array_values(array_unique($g));
            sort($c);
            sort($g);

            return $c === $g;
        }
        if ($kind === 'true_false') {
            return filter_var($correct, FILTER_VALIDATE_BOOLEAN) === filter_var($given, FILTER_VALIDATE_BOOLEAN);
        }
        $c = is_array($correct) ? ($correct[0] ?? null) : $correct;

        return is_scalar($c) && is_scalar($given) && (string) $c === (string) $given;
    }
}
