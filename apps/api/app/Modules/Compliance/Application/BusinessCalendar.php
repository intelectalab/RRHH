<?php

namespace App\Modules\Compliance\Application;

use App\Shared\Time\WorkingDays;
use Carbon\CarbonImmutable;

/**
 * CUM-7 · Días hábiles con el calendario de la empresa (descanso semanal y feriados, WorkingDays).
 */
final class BusinessCalendar
{
    public function __construct(private readonly WorkingDays $days) {}

    public function isBusinessDay(string $entityId, string $date): bool
    {
        return $this->days->count($entityId, null, $date, $date)['working_days'] === 1;
    }

    /** El mismo día si es hábil; si no, el siguiente hábil. */
    public function onOrNext(string $entityId, string $date): string
    {
        $d = CarbonImmutable::parse($date);
        for ($i = 0; $i < 60 && ! $this->isBusinessDay($entityId, $d->toDateString()); $i++) {
            $d = $d->addDay();
        }

        return $d->toDateString();
    }

    /** Suma días hábiles contando desde el día hábil siguiente a $from. */
    public function addBusinessDays(string $entityId, string $from, int $days): string
    {
        $d = CarbonImmutable::parse($from);
        $added = 0;
        for ($i = 0; $added < $days && $i < 400; $i++) {
            $d = $d->addDay();
            if ($this->isBusinessDay($entityId, $d->toDateString())) {
                $added++;
            }
        }

        return $d->toDateString();
    }

    /** Días hábiles entre hoy (excluido) y una fecha (incluida); 0 o negativo si ya pasó. */
    public function businessDaysUntil(string $entityId, string $today, string $due): int
    {
        if ($due <= $today) {
            return $due === $today ? 0 : -1;
        }

        return $this->days->count($entityId, null, CarbonImmutable::parse($today)->addDay()->toDateString(), $due)['working_days'];
    }
}
