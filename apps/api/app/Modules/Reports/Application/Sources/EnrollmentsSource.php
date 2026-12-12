<?php

namespace App\Modules\Reports\Application\Sources;

/**
 * RPT-2 · Fuente «Capacitación»: inscripciones con curso, avance, vencimiento y resultado.
 */
final class EnrollmentsSource extends ReportSource
{
    public function key(): string
    {
        return 'enrollments';
    }

    public function module(): string
    {
        return 'learning';
    }

    public function permission(): string
    {
        return 'learning.enrollments.view';
    }

    protected function columns(): array
    {
        return [
            'employee_code' => ['text', 'e.employee_code', null],
            'full_name' => ['text', self::person('p'), null],
            'legal_entity' => ['text', 'le.legal_name', null],
            'course' => ['text', 'c.title', null],
            'is_mandatory' => ['boolean', 'en.is_mandatory', null],
            'enrollment_source' => ['text', 'en.source', null],
            'status' => ['text', 'en.status', null],
            'progress_pct' => ['number', 'en.progress_pct', null],
            'due_on' => ['date', 'en.due_on', null],
            'completed_on' => ['date', 'en.completed_at::date', null],
            'score' => ['number', 'en.score', null],
        ];
    }

    protected function from(): string
    {
        return 'enrollments en JOIN courses c ON c.id = en.course_id JOIN employments e ON e.id = en.employment_id
            JOIN people p ON p.id = e.person_id JOIN legal_entities le ON le.id = e.legal_entity_id';
    }

    protected function employmentColumn(): string
    {
        return 'e.id';
    }
}
