<?php

namespace App\Modules\Performance\Domain;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * OKR-2 · Avance de resultados clave y objetivos, con decimal exacto (nunca float).
 *
 * - RN-OKR-02: avance de un resultado clave = (actual − inicial) / (meta − inicial), acotado entre 0 y 100. Vale para
 *   metas decrecientes (meta menor que el inicial). Sin valor actual el avance es 0; con meta igual al inicial, el avance
 *   es 100 si se alcanzó y 0 si no.
 * - Hitos: hechos / total. Booleano: 100 si se cumplió (actual distinto de 0).
 * - RN-OKR-01: avance del objetivo = promedio ponderado del avance de sus resultados clave; sin pesos completos,
 *   promedio simple.
 */
final class ObjectiveProgress
{
    private const SCALE = 6;

    /**
     * @param  array<int, array{title?: string, done?: bool}>|null  $milestones
     */
    public static function keyResult(string $kind, ?string $start, ?string $target, ?string $current, ?array $milestones = null): string
    {
        if ($kind === 'milestone') {
            $items = $milestones ?? [];
            if ($items === []) {
                return '0.00';
            }
            $done = count(array_filter($items, fn ($m): bool => (bool) ($m['done'] ?? false)));

            return self::clamp(BigDecimal::of($done)->multipliedBy(100)->dividedBy(count($items), self::SCALE, RoundingMode::HALF_UP));
        }
        if ($kind === 'boolean') {
            return $current !== null && ! BigDecimal::of($current)->isZero() ? '100.00' : '0.00';
        }
        if ($current === null || $target === null) {
            return '0.00';
        }
        $from = BigDecimal::of($start ?? '0');
        $span = BigDecimal::of($target)->minus($from);
        if ($span->isZero()) {
            return BigDecimal::of($current)->isEqualTo($target) ? '100.00' : '0.00';
        }

        return self::clamp(BigDecimal::of($current)->minus($from)->multipliedBy(100)->dividedBy($span, self::SCALE, RoundingMode::HALF_UP));
    }

    /**
     * @param  list<array{progress: string, weight: ?string}>  $keyResults
     */
    public static function objective(array $keyResults): string
    {
        if ($keyResults === []) {
            return '0.00';
        }
        $weighted = array_filter($keyResults, fn (array $k): bool => $k['weight'] !== null && BigDecimal::of($k['weight'])->isPositive());
        if (count($weighted) === count($keyResults)) {
            $sum = BigDecimal::zero();
            $weights = BigDecimal::zero();
            foreach ($keyResults as $k) {
                $sum = $sum->plus(BigDecimal::of($k['progress'])->multipliedBy((string) $k['weight']));
                $weights = $weights->plus((string) $k['weight']);
            }

            return self::clamp($sum->dividedBy($weights, self::SCALE, RoundingMode::HALF_UP));
        }
        $sum = BigDecimal::zero();
        foreach ($keyResults as $k) {
            $sum = $sum->plus($k['progress']);
        }

        return self::clamp($sum->dividedBy(count($keyResults), self::SCALE, RoundingMode::HALF_UP));
    }

    /** Suma exacta de decimales como texto. */
    public static function sum(string ...$values): string
    {
        $total = BigDecimal::zero();
        foreach ($values as $v) {
            $total = $total->plus($v === '' ? '0' : $v);
        }

        return (string) $total;
    }

    /** Promedio a dos decimales (texto), o null sin valores. */
    public static function average(string $sum, int $count): ?string
    {
        return $count === 0 ? null : (string) BigDecimal::of($sum)->dividedBy($count, 2, RoundingMode::HALF_UP);
    }

    /** Comparación exacta: -1, 0 o 1. */
    public static function compare(string $a, string $b): int
    {
        return BigDecimal::of($a)->compareTo($b);
    }

    /** Resta exacta (a − b) como texto. */
    public static function minus(string $a, string $b): string
    {
        return (string) BigDecimal::of($a)->minus($b);
    }

    private static function clamp(BigDecimal $value): string
    {
        if ($value->isNegative()) {
            return '0.00';
        }
        if ($value->isGreaterThan(100)) {
            return '100.00';
        }

        return (string) $value->toScale(2, RoundingMode::HALF_UP);
    }
}
