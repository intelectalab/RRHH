<?php

namespace App\Modules\Reports\Application;

use App\Shared\Permissions\EffectivePermissions;
use App\Shared\Time\LocalDate;
use Illuminate\Validation\ValidationException;

/**
 * RPT-1 · Reportes predefinidos que cada módulo registra con su fuente, su permiso y sus parámetros de ejecución.
 * El centro de reportes muestra solo los de módulos contratados y con permiso (fuente usable y permisos de campo).
 * Los parámetros ($from, $to) se reemplazan en los filtros al ejecutar.
 */
final class PredefinedReports
{
    private const ACTIVE = ['active', 'suspended', 'terminating'];

    public function __construct(private readonly ReportSourceRegistry $sources) {}

    /**
     * @return array<string, array{category: string, source: string, fields: array<int, string>, group_by?: array<int, string>, metrics?: array<int, array{op: string, field: string|null}>, filters: array<int, array{field: string, op: string, value: mixed}>, parameters: array<int, string>, visualization: string, permissions?: array<int, string>}>
     */
    public function all(): array
    {
        $period = fn (string $field): array => ['field' => $field, 'op' => 'between', 'value' => ['$from', '$to']];

        return [
            'headcount_by_unit' => ['category' => 'people', 'source' => 'employments', 'fields' => [], 'group_by' => ['org_unit'], 'metrics' => [['op' => 'count', 'field' => null]],
                'filters' => [['field' => 'status', 'op' => 'in', 'value' => self::ACTIVE]], 'parameters' => [], 'visualization' => 'bar'],
            'active_employees' => ['category' => 'people', 'source' => 'employments', 'fields' => ['employee_code', 'full_name', 'legal_entity', 'site', 'org_unit', 'job_profile', 'manager', 'hire_date'],
                'filters' => [['field' => 'status', 'op' => 'in', 'value' => self::ACTIVE]], 'parameters' => [], 'visualization' => 'table'],
            'hires_period' => ['category' => 'people', 'source' => 'employments', 'fields' => ['employee_code', 'full_name', 'legal_entity', 'org_unit', 'job_profile', 'hire_date'],
                'filters' => [$period('hire_date')], 'parameters' => ['from', 'to'], 'visualization' => 'table'],
            'terminations_period' => ['category' => 'people', 'source' => 'employments', 'fields' => ['employee_code', 'full_name', 'legal_entity', 'org_unit', 'job_profile', 'hire_date', 'termination_date'],
                'filters' => [$period('termination_date')], 'parameters' => ['from', 'to'], 'visualization' => 'table'],
            'salaries' => ['category' => 'compensation', 'source' => 'employments', 'fields' => ['employee_code', 'full_name', 'legal_entity', 'job_profile', 'base_salary', 'salary_currency'],
                'filters' => [['field' => 'status', 'op' => 'in', 'value' => self::ACTIVE]], 'parameters' => [], 'visualization' => 'table', 'permissions' => ['people.employments.salary.view']],
            'absences_period' => ['category' => 'time', 'source' => 'absences', 'fields' => ['employee_code', 'full_name', 'absence_type', 'starts_on', 'ends_on', 'days', 'status'],
                'filters' => [$period('starts_on')], 'parameters' => ['from', 'to'], 'visualization' => 'table'],
            'absences_by_type' => ['category' => 'time', 'source' => 'absences', 'fields' => [], 'group_by' => ['absence_type'], 'metrics' => [['op' => 'count', 'field' => null], ['op' => 'sum', 'field' => 'days']],
                'filters' => [$period('starts_on'), ['field' => 'status', 'op' => 'in', 'value' => ['approved', 'in_progress', 'completed']]], 'parameters' => ['from', 'to'], 'visualization' => 'donut'],
            'training_status' => ['category' => 'talent', 'source' => 'enrollments', 'fields' => ['employee_code', 'full_name', 'course', 'status', 'progress_pct', 'due_on', 'completed_on'],
                'filters' => [], 'parameters' => [], 'visualization' => 'table'],
            'mandatory_training_pending' => ['category' => 'talent', 'source' => 'enrollments', 'fields' => ['employee_code', 'full_name', 'course', 'status', 'due_on'],
                'filters' => [['field' => 'is_mandatory', 'op' => 'eq', 'value' => true], ['field' => 'status', 'op' => 'in', 'value' => ['not_started', 'in_progress', 'overdue']]], 'parameters' => [], 'visualization' => 'table'],
            'applications_by_requisition' => ['category' => 'recruiting', 'source' => 'applications', 'fields' => [], 'group_by' => ['requisition_title', 'status'], 'metrics' => [['op' => 'count', 'field' => null]],
                'filters' => [$period('applied_on')], 'parameters' => ['from', 'to'], 'visualization' => 'bar'],
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    public function find(string $code): ?array
    {
        return $this->all()[$code] ?? null;
    }

    /**
     * Reportes que el usuario puede ver (módulo contratado, permiso de la fuente y de sus campos sensibles).
     *
     * @return array<string, array<string, mixed>>
     */
    public function visible(EffectivePermissions $permissions): array
    {
        return array_filter($this->all(), fn (array $r): bool => $this->allowed($r, $permissions));
    }

    /**
     * @param  array<string, mixed>  $report
     */
    public function allowed(array $report, EffectivePermissions $permissions): bool
    {
        $source = $this->sources->get((string) $report['source']);
        if ($source === null || ! $this->sources->usable($source, $permissions)) {
            return false;
        }
        foreach ((array) ($report['permissions'] ?? []) as $p) {
            if (! $permissions->has((string) $p)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Definición lista para ejecutar con los parámetros (desde y hasta: por defecto el mes en curso).
     *
     * @param  array<string, mixed>  $report
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    public function definition(array $report, array $params): array
    {
        $values = ['$from' => LocalDate::today()->startOfMonth()->toDateString(), '$to' => LocalDate::string()];
        $errors = [];
        foreach (['from', 'to'] as $p) {
            $v = $params[$p] ?? null;
            if ($v === null || $v === '') {
                continue;
            }
            if (! is_string($v) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) !== 1) {
                $errors[$p][] = (string) trans('reports.errors.parameter_invalid', ['parameter' => $p]);

                continue;
            }
            $values['$'.$p] = $v;
        }
        if ($values['$from'] > $values['$to']) {
            $errors['from'][] = (string) trans('reports.errors.range');
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
        $filters = [];
        foreach ((array) $report['filters'] as $f) {
            $v = $f['value'];
            $f['value'] = is_array($v) ? array_map(fn ($x) => is_string($x) && isset($values[$x]) ? $values[$x] : $x, $v) : (is_string($v) && isset($values[$v]) ? $values[$v] : $v);
            $filters[] = $f;
        }

        return ['source' => $report['source'], 'fields' => $report['fields'], 'group_by' => $report['group_by'] ?? [], 'metrics' => $report['metrics'] ?? [],
            'filters' => $filters, 'visualization' => $report['visualization'], 'parameters' => ['from' => $values['$from'], 'to' => $values['$to']]];
    }
}
