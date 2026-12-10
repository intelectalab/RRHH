<?php

namespace App\Modules\Surveys\Domain;

/**
 * ENC-4 · Anonimato real con umbral mínimo (C-06). Reglas puras, sin acceso a datos:
 *
 *  - RN-ENC-02 · Un segmento con menos respuestas que el umbral no se muestra; el umbral efectivo nunca baja del
 *    mínimo de la plataforma.
 *  - RN-ENC-03 · Supresión complementaria: si el total se muestra y lo oculto suma menos que el umbral (por ejemplo,
 *    un solo segmento oculto), restar los visibles del total lo revelaría; se ocultan también los segmentos visibles
 *    más chicos hasta que lo oculto, junto, cumpla el umbral.
 *  - Un filtro solo procede si lo filtrado y su complemento (el resto de la población) cumplen el umbral; si no, la
 *    diferencia con el total aislaría al grupo.
 *  - Las unidades bajo el umbral se agrupan con su unidad superior («nivel superior»), hasta la raíz.
 */
final class Anonymity
{
    /** Mínimo de la plataforma: ninguna organización ni encuesta puede fijar un umbral menor (RN-ENC-02). */
    public const PLATFORM_MINIMUM = 3;

    public const REST = '__rest';

    public static function threshold(?int $survey, ?int $organization = null): int
    {
        return max(self::PLATFORM_MINIMUM, (int) ($survey ?? 0), (int) ($organization ?? 0));
    }

    /**
     * Claves de los segmentos que no se muestran (RN-ENC-02 y RN-ENC-03).
     *
     * @param  array<string, int>  $counts  segmento => respuestas
     * @return list<string>
     */
    public static function suppressed(array $counts, int $threshold): array
    {
        $hidden = [];
        $visible = [];
        foreach ($counts as $key => $n) {
            if ($n <= 0) {
                continue;
            }
            if ($n < $threshold) {
                $hidden[(string) $key] = $n;
            } else {
                $visible[(string) $key] = $n;
            }
        }
        // Lo oculto, sumado, no puede deducirse restando los visibles del total.
        while ($hidden !== [] && array_sum($hidden) < $threshold && $visible !== []) {
            asort($visible);
            $key = (string) array_key_first($visible);
            $hidden[$key] = $visible[$key];
            unset($visible[$key]);
        }

        return array_map('strval', array_keys($hidden));
    }

    /** ¿Se puede mostrar el resultado de un filtro sin aislar a nadie por diferencia con el total? */
    public static function filterAllowed(int $filtered, int $total, int $threshold): bool
    {
        $rest = $total - $filtered;

        return $filtered >= $threshold && ($rest === 0 || $rest >= $threshold);
    }

    /**
     * Agrupa las unidades bajo el umbral con su unidad superior, hasta la raíz; lo que en la raíz sigue bajo el
     * umbral va al grupo «resto de la organización».
     *
     * @param  array<string, int>  $counts  unidad => respuestas
     * @param  array<string, string|null>  $parents  unidad => unidad superior (null en la raíz)
     * @return array<string, string> unidad => grupo (la propia unidad, una superior o Anonymity::REST)
     */
    public static function rollUp(array $counts, array $parents, int $threshold): array
    {
        $group = [];
        foreach (array_keys($counts) as $unit) {
            $group[(string) $unit] = (string) $unit;
        }
        while (true) {
            $sums = [];
            foreach ($group as $unit => $g) {
                $sums[$g] = ($sums[$g] ?? 0) + (int) ($counts[$unit] ?? 0);
            }
            // De abajo hacia arriba: primero el grupo más profundo, para que una subunidad se sume a su superior
            // antes de que esta suba a su vez.
            $pick = null;
            foreach ($sums as $g => $n) {
                $g = (string) $g;
                if ($g === self::REST || $n <= 0 || $n >= $threshold) {
                    continue;
                }
                if ($pick === null || self::depth($g, $parents) > self::depth($pick, $parents)) {
                    $pick = $g;
                }
            }
            if ($pick === null) {
                return $group;
            }
            $parent = $parents[$pick] ?? null;
            $target = $parent === null ? self::REST : (string) $parent;
            foreach ($group as $unit => $current) {
                if ($current === $pick) {
                    $group[$unit] = $target;
                }
            }
        }
    }

    /**
     * @param  array<string, string|null>  $parents
     */
    private static function depth(string $unit, array $parents): int
    {
        $depth = 0;
        $seen = [];
        while (($parents[$unit] ?? null) !== null && ! isset($seen[$unit])) {
            $seen[$unit] = true;
            $unit = (string) $parents[$unit];
            $depth++;
        }

        return $depth;
    }
}
