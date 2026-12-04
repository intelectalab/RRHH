<?php

namespace App\Shared\Time;

/**
 * TUR-1 · TUR-2 · TUR-4 · Puerto para que el cálculo diario de asistencia (ASI-8), la planilla y otros módulos
 * sepan qué se esperaba de un trabajador en una fecha sin importar las clases del módulo de horarios y turnos.
 *
 * Orden con que se resuelve el día (RN-TUR-04, RN-TUR-07, RN-TUR-08):
 *  1. un turno publicado para esa fecha (los borradores no rigen);
 *  2. el horario asignado al trabajador con vigencia;
 *  3. el horario por defecto de la política de su unidad, sede, empresa u organización, en ese orden.
 * Un feriado del calendario de la sede no espera asistencia salvo que haya un turno publicado ese día.
 *
 * Todas las horas son locales de la sede; un tramo que cruza la medianoche termina al día siguiente y se
 * imputa al día de inicio (TUR-3).
 */
interface ScheduledWork
{
    /**
     * Lo esperado del trabajador en la fecha.
     *
     * @return array{
     *   employment_id: string,
     *   date: string,
     *   source: 'shift'|'schedule'|'policy'|'none',
     *   work_schedule_id: string|null,
     *   shift_id: string|null,
     *   shift_assignment_id: string|null,
     *   is_rest_day: bool,
     *   is_holiday: bool,
     *   holiday_name: string|null,
     *   attendance_expected: bool,
     *   attendance_exempt: bool,
     *   segments: list<array{starts_at: string, ends_at: string}>,
     *   expected_minutes: int,
     *   break_minutes: int,
     *   tolerance_minutes: int,
     *   flex_window_minutes: int|null,
     *   generates_night_hours: bool,
     *   policy: array<string, mixed>|null
     * }
     */
    public function day(string $employmentId, string $date): array;

    /**
     * Política de tiempo vigente para el trabajador en la fecha (tolerancia, redondeo, ventana nocturna, sobretiempo,
     * métodos de marcación), con el nivel del que se heredó: org_unit, site, legal_entity u organization.
     *
     * @return array<string, mixed>|null
     */
    public function policy(string $employmentId, string $date): ?array;
}
