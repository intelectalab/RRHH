<?php

namespace App\Modules\Careers\Domain;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use InvalidArgumentException;

/**
 * CAR-6 · Ejes de la matriz 9-box (C-08: insumo de análisis, nunca una decisión). Cada eje se calcula con su
 * explicación, para que ninguna ubicación quede como un puntaje sin sustento:
 *
 *  - Desempeño: el resultado publicado de la última evaluación, ubicado dentro de su escala (0 % = mínimo,
 *    100 % = máximo) y comparado con los cortes de la organización (carrera.nine_box_corte_*_pct): bajo, medio o alto.
 *  - Potencial: el promedio ponderado de las respuestas al cuestionario de potencial, comparado con sus cortes.
 *
 * Aritmética decimal exacta con dos decimales en lo que se muestra.
 */
final class NineBox
{
    private const SCALE = 4;

    /**
     * @return array{score: int, explanation: array<string, mixed>}
     */
    public static function performance(string $result, string $scaleMin, string $scaleMax, int $lowPct, int $highPct): array
    {
        $min = BigDecimal::of($scaleMin);
        $range = BigDecimal::of($scaleMax)->minus($min);
        if (! $range->isPositive()) {
            throw new InvalidArgumentException('La escala de la evaluación no tiene rango.');
        }
        $position = BigDecimal::of($result)->minus($min)->multipliedBy(100)->dividedBy($range, self::SCALE, RoundingMode::HALF_UP);
        $score = self::band($position, BigDecimal::of($lowPct), BigDecimal::of($highPct));

        return ['score' => $score, 'explanation' => [
            'source' => 'review', 'result' => self::fmt(BigDecimal::of($result)), 'scale_min' => self::fmt($min), 'scale_max' => self::fmt(BigDecimal::of($scaleMax)),
            'position_pct' => self::fmt($position), 'low_cutoff_pct' => $lowPct, 'high_cutoff_pct' => $highPct,
        ]];
    }

    /**
     * @param  array<int, array{key: string, label: string, weight: string}>  $criteria
     * @param  array<array-key, mixed>  $answers  clave del criterio => valor de 1 a scaleMax
     * @return array{score: int, explanation: array<string, mixed>}
     */
    public static function potential(array $criteria, array $answers, int $scaleMax, string $lowCutoff, string $highCutoff): array
    {
        $totalWeight = BigDecimal::zero();
        $weighted = BigDecimal::zero();
        $factors = [];
        foreach ($criteria as $c) {
            $key = $c['key'];
            $value = $answers[$key] ?? null;
            if (! is_int($value) && ! (is_string($value) && ctype_digit($value))) {
                throw new InvalidArgumentException("Falta la respuesta del criterio {$key}.");
            }
            $value = (int) $value;
            if ($value < 1 || $value > $scaleMax) {
                throw new InvalidArgumentException("La respuesta del criterio {$key} está fuera de la escala.");
            }
            $weight = BigDecimal::of($c['weight']);
            $totalWeight = $totalWeight->plus($weight);
            $weighted = $weighted->plus($weight->multipliedBy($value));
            $factors[] = ['key' => $key, 'label' => $c['label'], 'weight' => self::fmt($weight), 'value' => $value];
        }
        if (! $totalWeight->isPositive()) {
            throw new InvalidArgumentException('El cuestionario no tiene pesos.');
        }
        $average = $weighted->dividedBy($totalWeight, self::SCALE, RoundingMode::HALF_UP);
        $score = self::band($average, BigDecimal::of($lowCutoff), BigDecimal::of($highCutoff));

        return ['score' => $score, 'explanation' => [
            'source' => 'questionnaire', 'weighted_average' => self::fmt($average), 'scale_max' => $scaleMax,
            'low_cutoff' => self::fmt(BigDecimal::of($lowCutoff)), 'high_cutoff' => self::fmt(BigDecimal::of($highCutoff)), 'factors' => $factors,
        ]];
    }

    /** Celda de la matriz: desempeño (1 bajo a 3 alto) × potencial (1 bajo a 3 alto). */
    public static function cell(?int $performance, int $potential): ?string
    {
        return $performance === null ? null : "p{$performance}_q{$potential}";
    }

    /** Porcentaje con dos decimales (para la distribución). */
    public static function pct(int $part, int $total): string
    {
        return $total === 0 ? '0.00' : (string) BigDecimal::of($part)->multipliedBy(100)->dividedBy($total, 2, RoundingMode::HALF_UP);
    }

    /** Número con dos decimales. */
    public static function decimal(string $n): string
    {
        return self::fmt(BigDecimal::of($n));
    }

    private static function band(BigDecimal $value, BigDecimal $low, BigDecimal $high): int
    {
        if ($value->isLessThan($low)) {
            return 1;
        }

        return $value->isGreaterThanOrEqualTo($high) ? 3 : 2;
    }

    private static function fmt(BigDecimal $n): string
    {
        return (string) $n->toScale(2, RoundingMode::HALF_UP);
    }
}
