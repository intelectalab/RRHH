<?php

namespace App\Modules\Helpdesk\Application;

use App\Shared\Settings\ParameterResolver;
use App\Shared\Time\WorkingDays;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;

/**
 * HSD-3 · RN-HSD-01 · Reloj hábil de la mesa de ayuda: suma minutos de atención sobre el horario hábil de la empresa
 * (parámetros mesa_ayuda.horario_inicio y mesa_ayuda.horario_fin, en la zona horaria de la empresa), sin los días de
 * descanso semanal ni los feriados del calendario de la empresa (CFG-8, servicio común WorkingDays).
 *
 * Sin empresa (solicitud sin relación laboral), usa la zona horaria de la organización y sus calendarios por defecto.
 */
final class BusinessClock
{
    private const WEEKDAYS = [1 => 'monday', 2 => 'tuesday', 3 => 'wednesday', 4 => 'thursday', 5 => 'friday', 6 => 'saturday', 7 => 'sunday'];

    /** Tope de días recorridos, para que una configuración sin días hábiles no deje el cálculo sin fin. */
    private const MAX_DAYS = 400;

    public function __construct(
        private readonly WorkingDays $days,
        private readonly ParameterResolver $parameters,
    ) {}

    /** Instante en que se cumplen $minutes minutos hábiles desde $from. */
    public function addMinutes(DateTimeInterface $from, int $minutes, ?string $legalEntityId, bool $businessOnly = true): CarbonImmutable
    {
        $start = CarbonImmutable::instance($from)->utc();
        if (! $businessOnly || $minutes <= 0) {
            return $start->addMinutes(max(0, $minutes));
        }
        [$tz, $open, $close, $rest] = $this->calendar($legalEntityId);
        $cursor = $start->setTimezone($tz);
        $left = $minutes;
        $holidays = $this->holidays($legalEntityId, $cursor, $cursor->addDays(self::MAX_DAYS));
        for ($i = 0; $i < self::MAX_DAYS; $i++) {
            $day = $cursor->startOfDay();
            if ($this->isWorkingDay($day, $rest, $holidays)) {
                $dayOpen = $day->setTimeFromTimeString($open);
                $dayClose = $day->setTimeFromTimeString($close);
                $begin = $cursor->greaterThan($dayOpen) ? $cursor : $dayOpen;
                if ($begin->lessThan($dayClose)) {
                    $available = (int) $begin->diffInMinutes($dayClose);
                    if ($left <= $available) {
                        return $begin->addMinutes($left)->utc();
                    }
                    $left -= $available;
                }
            }
            $cursor = $day->addDay();
        }

        return $cursor->utc();
    }

    /** Minutos hábiles entre dos instantes (0 si el segundo no es posterior). */
    public function minutesBetween(DateTimeInterface $from, DateTimeInterface $to, ?string $legalEntityId, bool $businessOnly = true): int
    {
        $a = CarbonImmutable::instance($from)->utc();
        $b = CarbonImmutable::instance($to)->utc();
        if ($b->lessThanOrEqualTo($a)) {
            return 0;
        }
        if (! $businessOnly) {
            return (int) $a->diffInMinutes($b);
        }
        [$tz, $open, $close, $rest] = $this->calendar($legalEntityId);
        $cursor = $a->setTimezone($tz);
        $end = $b->setTimezone($tz);
        $holidays = $this->holidays($legalEntityId, $cursor, $end);
        $total = 0;
        for ($i = 0; $i < self::MAX_DAYS && $cursor->lessThan($end); $i++) {
            $day = $cursor->startOfDay();
            if ($this->isWorkingDay($day, $rest, $holidays)) {
                $begin = $cursor->greaterThan($day->setTimeFromTimeString($open)) ? $cursor : $day->setTimeFromTimeString($open);
                $finish = $end->lessThan($day->setTimeFromTimeString($close)) ? $end : $day->setTimeFromTimeString($close);
                if ($finish->greaterThan($begin)) {
                    $total += (int) $begin->diffInMinutes($finish);
                }
            }
            $cursor = $day->addDay();
        }

        return $total;
    }

    /** Días hábiles completos (según el calendario) transcurridos desde $from hasta hoy. */
    public function workingDaysSince(DateTimeInterface $from, ?string $legalEntityId): int
    {
        [$tz, , , $rest] = $this->calendar($legalEntityId);
        $start = CarbonImmutable::instance($from)->setTimezone($tz)->startOfDay()->addDay();
        $today = CarbonImmutable::now($tz)->startOfDay();
        if ($start->greaterThan($today)) {
            return 0;
        }
        $holidays = $this->holidays($legalEntityId, $start, $today);
        $n = 0;
        for ($d = $start; $d->lessThanOrEqualTo($today) && $n < self::MAX_DAYS; $d = $d->addDay()) {
            if ($this->isWorkingDay($d, $rest, $holidays)) {
                $n++;
            }
        }

        return $n;
    }

    /**
     * @return array{0: string, 1: string, 2: string, 3: list<string>}
     */
    private function calendar(?string $legalEntityId): array
    {
        $tz = $legalEntityId === null ? null : DB::table('legal_entities')->where('id', $legalEntityId)->value('timezone');
        $tz ??= DB::table('current_tenant')->value('timezone');
        $tz = is_string($tz) && $tz !== '' ? $tz : (string) config('app.timezone', 'UTC');
        $open = $this->time('mesa_ayuda.horario_inicio', $legalEntityId, '09:00');
        $close = $this->time('mesa_ayuda.horario_fin', $legalEntityId, '18:00');
        if ($close <= $open) {
            [$open, $close] = ['00:00', '23:59'];
        }
        $rest = $legalEntityId === null ? $this->defaultRest() : $this->days->restDays($legalEntityId);

        return [$tz, $open, $close, $rest];
    }

    private function time(string $code, ?string $legalEntityId, string $default): string
    {
        $value = $this->parameters->value($code, $legalEntityId);

        return is_string($value) && preg_match('/^\d{2}:\d{2}$/', $value) === 1 ? $value : $default;
    }

    /** @return list<string> */
    private function defaultRest(): array
    {
        $value = $this->parameters->value('ausencias.dias_descanso_semanal');

        return is_array($value) ? array_values(array_filter($value, 'is_string')) : ['saturday', 'sunday'];
    }

    /** @return list<string> */
    private function holidays(?string $legalEntityId, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $site = null;
        if ($legalEntityId !== null) {
            $site = DB::table('sites')->where('legal_entity_id', $legalEntityId)->whereNotNull('holiday_calendar_id')->whereNull('deleted_at')->value('id');
        }

        return $this->days->holidays(is_string($site) ? $site : null, $from->toDateString(), $to->toDateString());
    }

    /**
     * @param  list<string>  $rest
     * @param  list<string>  $holidays
     */
    private function isWorkingDay(CarbonImmutable $day, array $rest, array $holidays): bool
    {
        return ! in_array(self::WEEKDAYS[$day->dayOfWeekIso], $rest, true) && ! in_array($day->toDateString(), $holidays, true);
    }
}
