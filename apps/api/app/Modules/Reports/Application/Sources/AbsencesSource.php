<?php

namespace App\Modules\Reports\Application\Sources;

/**
 * RPT-2 · Fuente «Ausencias»: solicitudes con tipo, fechas, días y estado. No publica el motivo médico ni el sustento
 * (RN-RPT-06): esos datos solo se ven en la ficha con su permiso.
 */
final class AbsencesSource extends ReportSource
{
    public function key(): string
    {
        return 'absences';
    }

    public function module(): string
    {
        return 'time_off';
    }

    public function permission(): string
    {
        return 'time.absences.view';
    }

    protected function columns(): array
    {
        return [
            'employee_code' => ['text', 'e.employee_code', null],
            'full_name' => ['text', self::person('p'), null],
            'legal_entity' => ['text', 'le.legal_name', null],
            'absence_type' => ['text', 't.name', null],
            'starts_on' => ['date', 'r.starts_at::date', null],
            'ends_on' => ['date', 'r.ends_at::date', null],
            'days' => ['number', 'r.days', null],
            'hours' => ['number', 'r.hours', null],
            'status' => ['text', 'r.status', null],
        ];
    }

    protected function from(): string
    {
        return 'absence_requests r JOIN employments e ON e.id = r.employment_id JOIN people p ON p.id = e.person_id
            JOIN legal_entities le ON le.id = e.legal_entity_id JOIN absence_types t ON t.id = r.absence_type_id';
    }

    protected function baseWhere(): string
    {
        return 'r.deleted_at IS NULL';
    }

    protected function employmentColumn(): string
    {
        return 'e.id';
    }
}
