<?php

namespace App\Modules\WhatsApp\Domain;

use Carbon\CarbonImmutable;

/**
 * WHA-4 · Lee un rango de fechas escrito en la conversación: «15/01 al 19/01», «15/01/2027 - 19/01/2027» o
 * «2027-01-15 al 2027-01-19». Sin año se toma el próximo en que la fecha aún no pasó. Solo interpreta el texto: las
 * reglas de vacaciones (saldo, anticipación, solapes) las valida el módulo de vacaciones.
 */
final class DateRangeParser
{
    /**
     * @return array{0: string, 1: string}|null fechas Y-m-d (inicio, fin) o null si el texto no es un rango válido
     */
    public static function parse(string $text, CarbonImmutable $today): ?array
    {
        $dates = [];
        preg_match_all('/(?<iy>\d{4})-(?<im>\d{1,2})-(?<id>\d{1,2})|(?<d>\d{1,2})[\/.\-](?<m>\d{1,2})(?:[\/.\-](?<y>\d{2,4}))?/', $text, $all, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);
        foreach ($all as $match) {
            if (isset($match['iy'], $match['im'], $match['id'])) {
                $date = self::make((int) $match['iy'], (int) $match['im'], (int) $match['id']);
            } else {
                $day = (int) ($match['d'] ?? 0);
                $month = (int) ($match['m'] ?? 0);
                $year = isset($match['y']) ? (int) $match['y'] : null;
                if ($year !== null && $year < 100) {
                    $year += 2000;
                }
                $date = self::make($year ?? $today->year, $month, $day);
                if ($year === null && $date !== null && $date->lt($today)) {
                    $date = self::make($today->year + 1, $month, $day);
                }
            }
            if ($date === null) {
                return null;
            }
            $dates[] = $date;
        }
        if (count($dates) !== 2) {
            return null;
        }
        [$from, $to] = $dates;
        if ($to->lt($from) && $from->year === $to->year) {
            $to = $to->addYear(); // «28/12 al 03/01»: el fin es del año siguiente.
        }
        if ($to->lt($from)) {
            return null;
        }

        return [$from->toDateString(), $to->toDateString()];
    }

    private static function make(int $year, int $month, int $day): ?CarbonImmutable
    {
        return checkdate($month, $day, $year) ? CarbonImmutable::create($year, $month, $day)?->startOfDay() : null;
    }
}
