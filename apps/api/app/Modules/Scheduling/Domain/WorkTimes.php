<?php

namespace App\Modules\Scheduling\Domain;

use Carbon\CarbonImmutable;

/**
 * TUR-1 · TUR-3 · Cálculo puro de tramos de trabajo de un día: horas locales de la sede, sin zona horaria.
 *  - Un tramo cuyo fin es igual o anterior a su inicio cruza la medianoche y termina al día siguiente; se imputa
 *    al día de inicio (TUR-3).
 *  - Un turno partido tiene dos tramos el mismo día.
 *  - Los minutos esperados son la suma de los tramos menos el refrigerio no pagado.
 */
final class WorkTimes
{
    /**
     * @param  list<array{0: string, 1: string}>  $spans  pares [inicio, fin] en HH:MM o HH:MM:SS
     * @return list<array{starts_at: string, ends_at: string, minutes: int}>
     */
    public static function segments(string $date, array $spans): array
    {
        $out = [];
        $cursor = CarbonImmutable::parse($date)->startOfDay();
        foreach ($spans as [$from, $to]) {
            $start = self::at($cursor, $from);
            $end = self::at($cursor, $to);
            if ($end->lessThanOrEqualTo($start)) {
                $end = $end->addDay();
            }
            $out[] = ['starts_at' => $start->format('Y-m-d\TH:i'), 'ends_at' => $end->format('Y-m-d\TH:i'), 'minutes' => (int) $start->diffInMinutes($end)];
        }

        return $out;
    }

    /**
     * @param  list<array{starts_at: string, ends_at: string, minutes: int}>  $segments
     */
    public static function minutes(array $segments, int $unpaidBreak): int
    {
        return max(0, array_sum(array_column($segments, 'minutes')) - $unpaidBreak);
    }

    /** ¿Algún tramo termina al día siguiente? */
    public static function crossesMidnight(string $from, string $to): bool
    {
        return self::clock($to) <= self::clock($from);
    }

    /**
     * Horas de descanso entre el fin de un día y el inicio del siguiente, en minutos (null si alguno no trabaja).
     *
     * @param  list<array{starts_at: string, ends_at: string, minutes: int}>  $before
     * @param  list<array{starts_at: string, ends_at: string, minutes: int}>  $after
     */
    public static function restBetween(array $before, array $after): ?int
    {
        if ($before === [] || $after === []) {
            return null;
        }
        $end = max(array_column($before, 'ends_at'));
        $start = min(array_column($after, 'starts_at'));

        return (int) CarbonImmutable::parse($end)->diffInMinutes(CarbonImmutable::parse($start), false);
    }

    /** Minutos desde la medianoche de una hora HH:MM[:SS]. */
    public static function clock(string $time): int
    {
        [$h, $m] = array_map('intval', explode(':', $time) + [0, 0]);

        return $h * 60 + $m;
    }

    /** Normaliza HH:MM:SS a HH:MM. */
    public static function hm(?string $time): ?string
    {
        return $time === null ? null : substr($time, 0, 5);
    }

    private static function at(CarbonImmutable $day, string $time): CarbonImmutable
    {
        return $day->addMinutes(self::clock($time));
    }
}
