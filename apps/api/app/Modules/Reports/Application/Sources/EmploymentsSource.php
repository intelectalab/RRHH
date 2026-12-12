<?php

namespace App\Modules\Reports\Application\Sources;

/**
 * RPT-2 · Fuente «Colaboradores»: relación laboral con su asignación y su sueldo vigentes hoy y los campos
 * personalizados del colaborador (CFG-5). Sueldo y datos personales exigen su permiso de campo (RPT-3).
 */
final class EmploymentsSource extends ReportSource
{
    public function key(): string
    {
        return 'employments';
    }

    public function module(): string
    {
        return 'core';
    }

    public function permission(): string
    {
        return 'people.employments.view';
    }

    protected function columns(): array
    {
        return [
            'employee_code' => ['text', 'e.employee_code', null],
            'full_name' => ['text', self::person('p'), null],
            'legal_entity' => ['text', 'le.legal_name', null],
            'site' => ['text', 'si.name', null],
            'org_unit' => ['text', 'ou.name', null],
            'job_profile' => ['text', 'jp.name', null],
            'manager' => ['text', self::person('mp'), null],
            'hire_date' => ['date', 'e.hire_date', null],
            'termination_date' => ['date', 'e.termination_date', null],
            'status' => ['text', 'e.status', null],
            'worker_category' => ['text', 'e.worker_category', null],
            'employment_kind' => ['text', 'e.kind', null],
            'tenure_years' => ['number', 'round(((current_date - e.hire_date) / 365.25)::numeric, 1)', null],
            'sex' => ['text', 'p.sex', 'people.people.personal_data.view', 'other'],
            'birth_date' => ['date', 'p.birth_date', 'people.people.personal_data.view', 'other'],
            'base_salary' => ['money', 'c.base_salary', 'people.employments.salary.view', 'salary'],
            'salary_currency' => ['text', 'c.currency', 'people.employments.salary.view', 'salary'],
        ];
    }

    protected function from(): string
    {
        return 'employments e
            JOIN people p ON p.id = e.person_id
            JOIN legal_entities le ON le.id = e.legal_entity_id
            LEFT JOIN LATERAL (SELECT a.* FROM employment_assignments a WHERE a.employment_id = e.id AND a.deleted_at IS NULL
              AND a.valid_from <= current_date ORDER BY a.valid_from DESC LIMIT 1) a ON true
            LEFT JOIN sites si ON si.id = a.site_id
            LEFT JOIN org_units ou ON ou.id = a.org_unit_id
            LEFT JOIN job_profiles jp ON jp.id = a.job_profile_id
            LEFT JOIN employments me ON me.id = a.manager_employment_id
            LEFT JOIN people mp ON mp.id = me.person_id
            LEFT JOIN LATERAL (SELECT c.base_salary, c.currency FROM employment_compensations c WHERE c.employment_id = e.id AND c.deleted_at IS NULL
              AND c.valid_from <= current_date AND (c.valid_to IS NULL OR c.valid_to >= current_date) ORDER BY c.valid_from DESC LIMIT 1) c ON true';
    }

    protected function baseWhere(): string
    {
        return "e.deleted_at IS NULL AND e.status <> 'cancelled'";
    }

    protected function employmentColumn(): string
    {
        return 'e.id';
    }

    protected function customEntity(): string
    {
        return 'employment';
    }

    protected function customIdColumn(): string
    {
        return 'e.id';
    }
}
