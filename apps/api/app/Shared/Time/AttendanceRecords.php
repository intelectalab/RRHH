<?php

namespace App\Shared\Time;

/**
 * ASI-8 · BHO-2 · Puerto con lo que el módulo de asistencia calculó, para que ausencias (AUS-6) y la planilla
 * (PER-3, NOM-5) lo lean sin importar sus clases. Con el módulo de asistencia apagado, isActive() es falso y
 * los demás métodos no devuelven nada: los días laborados salen del calendario (AUS-6).
 */
interface AttendanceRecords
{
    /** ¿La organización usa el módulo de asistencia (contratado y encendido)? */
    public function isActive(): bool;

    /**
     * Días calculados del trabajador en el rango, por fecha: estado (complete, incomplete, absent, justified,
     * holiday, rest, leave, open), minutos trabajados y si la falta quedó justificada.
     *
     * @return array<string, array{status: string, worked_minutes: int, late_minutes: int, overtime_minutes: int, night_minutes: int, absence_justified: bool}>
     */
    public function days(string $employmentId, string $from, string $to): array;

    /**
     * Lo que la planilla debe pagar o descontar del rango, ya calificado y explicado: faltas injustificadas
     * (días), tardanzas no justificadas (minutos), horas nocturnas y el sobretiempo aprobado por tramo (horas
     * del primer y segundo tramo, feriado y descanso trabajados). Cada renglón trae el concepto de planilla.
     *
     * @return list<array{source: 'attendance'|'overtime', source_type: string, concept_code: string, quantity: string, unit: string, explanation: string}>
     */
    public function payrollItems(string $employmentId, string $from, string $to): array;
}
