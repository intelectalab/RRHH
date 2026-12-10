<?php

namespace App\Modules\Surveys\Domain;

/**
 * ENC-5 · RN-ENC-06 · eNPS con la fórmula estándar: porcentaje de promotores (9 y 10) menos porcentaje de detractores
 * (0 a 6) sobre las respuestas válidas (0 a 10). Los pasivos (7 y 8) cuentan en el total. El resultado va de −100 a
 * 100 con un decimal, en aritmética entera (sin coma flotante).
 */
final class Enps
{
    /**
     * @param  iterable<int|string|float>  $scores
     * @return array{responses: int, promoters: int, passives: int, detractors: int, promoters_pct: string, passives_pct: string, detractors_pct: string, score: string|null}
     */
    public static function compute(iterable $scores): array
    {
        $p = $pa = $d = 0;
        foreach ($scores as $raw) {
            if (preg_match('/^\d{1,2}(\.0+)?$/', (string) $raw) !== 1) {
                continue;
            }
            $v = (int) $raw;
            if ($v > 10) {
                continue;
            }
            if ($v >= 9) {
                $p++;
            } elseif ($v >= 7) {
                $pa++;
            } else {
                $d++;
            }
        }
        $n = $p + $pa + $d;

        return [
            'responses' => $n,
            'promoters' => $p,
            'passives' => $pa,
            'detractors' => $d,
            'promoters_pct' => self::tenths($p * 100, $n),
            'passives_pct' => self::tenths($pa * 100, $n),
            'detractors_pct' => self::tenths($d * 100, $n),
            'score' => $n === 0 ? null : self::tenths(($p - $d) * 100, $n),
        ];
    }

    /** a / b con un decimal, redondeo a la mitad lejos de cero. */
    public static function tenths(int $a, int $b): string
    {
        if ($b === 0) {
            return '0.0';
        }
        $sign = ($a < 0) !== ($b < 0) ? -1 : 1;
        $q = intdiv(abs($a) * 20 + abs($b), 2 * abs($b));

        return ($sign < 0 && $q > 0 ? '-' : '').intdiv($q, 10).'.'.($q % 10);
    }
}
