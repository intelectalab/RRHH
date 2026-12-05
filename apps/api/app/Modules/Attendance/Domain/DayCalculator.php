<?php

namespace App\Modules\Attendance\Domain;

use Carbon\CarbonImmutable;

/**
 * ASI-8 · Cálculo puro de un día de asistencia (sin base de datos ni zona horaria: horas locales de la sede).
 *
 * Compara las marcas que cuentan con lo esperado del día (puerto ScheduledWork) y las ausencias aprobadas:
 *  - tiempo trabajado: de entrada (o fin de descanso) a salida (o inicio de descanso); el refrigerio marcado
 *    es descanso; un tramo abierto al cerrar el día no se completa (RN-ASI-06: no se asume hora de salida);
 *  - tardanza: si la primera entrada pasa la hora de inicio más la tolerancia de la política, en minutos desde
 *    la hora de inicio (RN-ASI-04); un permiso por horas que cubre ese tramo la descuenta;
 *  - salida anticipada: minutos entre la última salida y el fin esperado, sin tolerancia;
 *  - falta: un día laborable sin marcas ni ausencia aprobada, cuando el día ya cerró (RN-ASI-05);
 *  - sobretiempo por calificar: lo trabajado sobre la jornada esperada; en feriado o descanso, todo lo
 *    trabajado (RN-ASI-11, RN-BHO-07); solo desde el mínimo de la política;
 *  - horas nocturnas: lo trabajado dentro de la franja nocturna (política o parámetro legal, RN-ASI-12);
 *  - un trabajador no sujeto a control no tiene tardanzas, faltas ni sobretiempo (RN-ASI-10).
 * Cada resultado lleva su explicación (notes) para mostrarla y auditarla.
 */
final class DayCalculator
{
    /**
     * @param  array<string, mixed>  $expected  lo esperado (ScheduledWork::day)
     * @param  list<array{id: string, kind: string, at: string, observations: list<string>}>  $punches  marcas que cuentan, hora local Y-m-d\TH:i:s, ordenadas
     * @param  array{full_day: array{id: string, type_code: string}|null, hourly: list<array{id: string, start_time: string|null, end_time: string|null, minutes: int}>}  $absences
     * @param  array{rounding: int, night: array{0: string, 1: string}|null, min_overtime: int, day_closed: bool}  $rules
     * @return array<string, mixed>
     */
    public static function compute(array $expected, array $punches, array $absences, array $rules): array
    {
        $notes = [];
        $date = (string) $expected['date'];
        $segments = array_values((array) ($expected['segments'] ?? []));
        $exempt = (bool) ($expected['attendance_exempt'] ?? false);
        $expectedWork = (bool) ($expected['attendance_expected'] ?? false);
        $scheduled = $expectedWork ? (int) ($expected['expected_minutes'] ?? 0) : 0;

        // Tramos trabajados y descansos a partir de la secuencia de marcas.
        $intervals = [];
        $breakMinutes = 0;
        $open = null;
        $breakOpen = null;
        $firstIn = null;
        $lastOut = null;
        foreach ($punches as $p) {
            $at = self::t($p['at']);
            switch ($p['kind']) {
                case 'in':
                    $firstIn ??= $p['at'];
                    if ($open === null) {
                        $open = $at;
                    }
                    break;
                case 'break_end':
                    if ($breakOpen !== null) {
                        $breakMinutes += self::diff($breakOpen, $at);
                        $breakOpen = null;
                    }
                    $open ??= $at;
                    break;
                case 'break_start':
                    if ($open !== null) {
                        $intervals[] = [$open, $at];
                        $open = null;
                    }
                    $breakOpen = $at;
                    break;
                case 'out':
                    if ($open !== null) {
                        $intervals[] = [$open, $at];
                        $open = null;
                    } else {
                        $notes[] = 'out_without_in';
                    }
                    $lastOut = $p['at'];
                    break;
            }
        }
        $incomplete = $open !== null || $breakOpen !== null;
        $worked = 0;
        foreach ($intervals as [$a, $b]) {
            $worked += self::diff($a, $b);
        }
        if ($rules['rounding'] > 0 && $worked > 0) {
            $worked -= $worked % $rules['rounding'];
            $notes[] = 'rounded';
        }
        $night = 0;
        if ($rules['night'] !== null) {
            foreach ($intervals as [$a, $b]) {
                $night += self::nightOverlap($a, $b, $rules['night'][0], $rules['night'][1]);
            }
        } elseif ($worked > 0) {
            $notes[] = 'night_window_unset';
        }

        $out = [
            'status' => 'open', 'scheduled_minutes' => $scheduled, 'worked_minutes' => $worked, 'break_minutes' => $breakMinutes,
            'late_minutes' => 0, 'early_leave_minutes' => 0, 'overtime_minutes' => 0, 'night_minutes' => $night,
            'holiday_worked' => false, 'rest_day_worked' => false, 'is_exempt' => $exempt,
            'first_in' => $firstIn, 'last_out' => $lastOut, 'absence_request_id' => null, 'incidents' => [], 'notes' => [],
        ];
        $hasPunches = $punches !== [];
        $observed = array_values(array_filter($punches, fn (array $p): bool => array_intersect($p['observations'], ['outside_network', 'outside_geofence']) !== []));

        if ($absences['full_day'] !== null) {
            // Una ausencia aprobada de día completo no genera falta (AUS-2).
            $out['status'] = 'leave';
            $out['absence_request_id'] = $absences['full_day']['id'];
            $notes[] = 'approved_absence';

            return self::finish($out, $notes);
        }
        if ($exempt) {
            $notes[] = 'attendance_exempt';
            $out['status'] = (bool) ($expected['is_holiday'] ?? false) ? 'holiday' : ((bool) ($expected['is_rest_day'] ?? false) ? 'rest' : 'complete');

            return self::finish($out, $notes);
        }
        if ($observed !== []) {
            $out['incidents'][] = ['kind' => 'out_of_geofence', 'minutes' => null];
        }

        if (! $expectedWork) {
            $isHoliday = (bool) ($expected['is_holiday'] ?? false);
            $out['status'] = $isHoliday ? 'holiday' : 'rest';
            if (($expected['source'] ?? 'none') === 'none') {
                $notes[] = 'no_schedule';
            }
            if ($worked > 0) {
                // RN-BHO-07: lo trabajado en feriado o descanso es sobretiempo por calificar con su propia regla.
                $out['holiday_worked'] = $isHoliday;
                $out['rest_day_worked'] = ! $isHoliday;
                $out['overtime_minutes'] = $worked >= $rules['min_overtime'] ? $worked : 0;
                $out['incidents'][] = ['kind' => 'unscheduled', 'minutes' => $worked];
            }
            if ($incomplete && $rules['day_closed']) {
                $out['incidents'][] = ['kind' => 'missing_punch', 'minutes' => null];
            }

            return self::finish($out, $notes);
        }

        $start = $segments === [] ? null : self::t((string) $segments[0]['starts_at']);
        $end = $segments === [] ? null : self::t((string) $segments[count($segments) - 1]['ends_at']);

        if (! $hasPunches) {
            $permit = array_sum(array_column($absences['hourly'], 'minutes'));
            if (! $rules['day_closed']) {
                $out['status'] = 'open';
            } elseif ($permit > 0 && $permit >= $scheduled) {
                $out['status'] = 'justified';
                $notes[] = 'hourly_permit_covers_day';
            } else {
                // RN-ASI-05: día laborable sin marcas ni ausencia aprobada → falta injustificada al cerrar el día.
                $out['status'] = 'absent';
                $out['incidents'][] = ['kind' => 'absence', 'minutes' => $scheduled];
            }

            return self::finish($out, $notes);
        }

        $tolerance = (int) ($expected['tolerance_minutes'] ?? 0) + (int) ($expected['flex_window_minutes'] ?? 0);
        if ($start !== null && $firstIn !== null) {
            $in = self::t($firstIn);
            if (self::diff($start, $in) > $tolerance) {
                $late = self::diff($start, $in);
                $covered = self::permitOverlap($absences['hourly'], $date, $start, $in);
                if ($covered > 0) {
                    $notes[] = 'late_covered_by_permit';
                }
                $out['late_minutes'] = max(0, $late - $covered);
            }
        }
        if ($end !== null && $lastOut !== null && ! $incomplete) {
            $leave = self::t($lastOut);
            if (self::diff($leave, $end) > 0) {
                $early = self::diff($leave, $end);
                $covered = self::permitOverlap($absences['hourly'], $date, $leave, $end);
                $out['early_leave_minutes'] = max(0, $early - $covered);
            }
        }
        if ($out['late_minutes'] > 0) {
            $out['incidents'][] = ['kind' => 'late', 'minutes' => $out['late_minutes']];
        }
        if ($out['early_leave_minutes'] > 0) {
            $out['incidents'][] = ['kind' => 'early_leave', 'minutes' => $out['early_leave_minutes']];
        }
        $extra = $worked - $scheduled;
        if ($extra > 0 && $extra >= $rules['min_overtime']) {
            $out['overtime_minutes'] = $extra;
        }

        if ($incomplete) {
            $out['status'] = $rules['day_closed'] ? 'incomplete' : 'open';
            if ($rules['day_closed']) {
                $out['incidents'][] = ['kind' => 'missing_punch', 'minutes' => null];
            }
        } else {
            $out['status'] = 'complete';
        }

        return self::finish($out, $notes);
    }

    /**
     * Minutos de [a, b) dentro de la franja nocturna, que puede cruzar la medianoche.
     */
    public static function nightOverlap(CarbonImmutable $a, CarbonImmutable $b, string $from, string $to): int
    {
        $total = 0;
        for ($d = $a->startOfDay()->subDay(); $d->lessThanOrEqualTo($b); $d = $d->addDay()) {
            $ws = self::at($d, $from);
            $we = self::at($d, $to);
            if ($we->lessThanOrEqualTo($ws)) {
                $we = $we->addDay();
            }
            $s = $a->greaterThan($ws) ? $a : $ws;
            $e = $b->lessThan($we) ? $b : $we;
            if ($e->greaterThan($s)) {
                $total += self::diff($s, $e);
            }
        }

        return $total;
    }

    /**
     * @param  list<array{id: string, start_time: string|null, end_time: string|null, minutes: int}>  $permits
     */
    private static function permitOverlap(array $permits, string $date, CarbonImmutable $a, CarbonImmutable $b): int
    {
        $total = 0;
        foreach ($permits as $p) {
            if ($p['start_time'] === null || $p['end_time'] === null) {
                continue;
            }
            $ps = self::at(CarbonImmutable::parse($date), $p['start_time']);
            $pe = self::at(CarbonImmutable::parse($date), $p['end_time']);
            $s = $a->greaterThan($ps) ? $a : $ps;
            $e = $b->lessThan($pe) ? $b : $pe;
            if ($e->greaterThan($s)) {
                $total += self::diff($s, $e);
            }
        }

        return $total;
    }

    /**
     * @param  array<string, mixed>  $out
     * @param  list<string>  $notes
     * @return array<string, mixed>
     */
    private static function finish(array $out, array $notes): array
    {
        $out['notes'] = array_values(array_unique($notes));

        return $out;
    }

    private static function t(string $local): CarbonImmutable
    {
        return CarbonImmutable::parse($local, 'UTC');
    }

    private static function at(CarbonImmutable $day, string $hm): CarbonImmutable
    {
        [$h, $m] = array_map('intval', explode(':', $hm) + [0, 0]);

        return $day->startOfDay()->setTime($h, $m);
    }

    private static function diff(CarbonImmutable $a, CarbonImmutable $b): int
    {
        return intdiv($b->getTimestamp() - $a->getTimestamp(), 60);
    }
}
