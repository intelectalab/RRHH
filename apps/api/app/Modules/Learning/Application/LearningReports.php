<?php

namespace App\Modules\Learning\Application;

use App\Modules\Learning\Domain\EnrollmentStateMachine;
use App\Shared\Time\LocalDate;
use Illuminate\Support\Facades\DB;

/**
 * LMS-6 · Seguimiento del aprendizaje: avance por unidad, por curso o por jefe (no iniciado, en progreso, completado,
 * vencido), la lista de vencidos con su jefe y unidad, mis cursos para el portal y el historial de la ficha.
 */
final class LearningReports
{
    public function __construct(
        private readonly LearningAccess $access,
        private readonly Enrollments $enrollments,
        private readonly Certificates $certificates,
    ) {}

    /**
     * @param  array{group_by?: string, course_id?: string|null, org_unit_id?: string|null}  $filters
     * @return array<string, mixed>
     */
    public function dashboard(string $userId, array $filters): array
    {
        $groupBy = $filters['group_by'] ?? 'org_unit';
        $date = LocalDate::string();
        $q = DB::table('enrollments as e')->join('courses as c', 'c.id', '=', 'e.course_id')
            ->join('employments as em', 'em.id', '=', 'e.employment_id')->join('people as p', 'p.id', '=', 'em.person_id')
            ->leftJoin('employment_assignments as a', function ($j) use ($date): void {
                $j->on('a.employment_id', '=', 'e.employment_id')->where('a.valid_from', '<=', $date)
                    ->where(fn ($w) => $w->whereNull('a.valid_to')->orWhere('a.valid_to', '>=', $date));
            })
            ->leftJoin('org_units as u', 'u.id', '=', 'a.org_unit_id')
            ->leftJoin('employments as me', 'me.id', '=', 'a.manager_employment_id')->leftJoin('people as mp', 'mp.id', '=', 'me.person_id')
            ->where('e.status', '!=', 'cancelled')
            ->when(! empty($filters['course_id']), fn ($w) => $w->where('e.course_id', (string) ($filters['course_id'] ?? '')))
            ->when(! empty($filters['org_unit_id']), fn ($w) => $w->whereIn('a.org_unit_id', $this->enrollments->unitTree((string) ($filters['org_unit_id'] ?? ''))));
        $this->access->restrict($q, $userId, 'learning.enrollments.view', 'e.employment_id');
        $rows = $q->get(['e.id', 'e.status', 'e.due_on', 'e.is_mandatory', 'e.employment_id', 'c.id as course_id', 'c.title as course_title', 'a.org_unit_id', 'u.name as unit_name',
            'a.manager_employment_id', 'mp.first_names as m_first', 'mp.paternal_surname as m_last', 'p.first_names', 'p.paternal_surname', 'em.employee_code']);
        $groups = [];
        foreach ($rows as $r) {
            [$key, $name] = match ($groupBy) {
                'course' => [(string) $r->course_id, (string) $r->course_title],
                'manager' => [(string) ($r->manager_employment_id ?? ''), $r->manager_employment_id === null ? null : trim($r->m_first.' '.$r->m_last)],
                default => [(string) ($r->org_unit_id ?? ''), $r->unit_name],
            };
            $groups[$key] ??= ['key' => $key === '' ? null : $key, 'name' => $name, 'total' => 0, 'not_started' => 0, 'in_progress' => 0, 'completed' => 0, 'overdue' => 0, 'failed' => 0];
            $groups[$key]['total']++;
            $groups[$key][(string) $r->status]++;
        }
        $groups = array_values(array_map(fn (array $g): array => $g + ['completion_pct' => $g['total'] === 0 ? 0 : intdiv($g['completed'] * 100, $g['total'])], $groups));
        usort($groups, fn (array $a, array $b): int => strcmp((string) $a['name'], (string) $b['name']));
        $overdue = $rows->where('status', 'overdue')->sortBy('due_on')->take(200)->map(fn ($r): array => [
            'enrollment_id' => (string) $r->id, 'course_id' => (string) $r->course_id, 'course_title' => (string) $r->course_title,
            'employment_id' => (string) $r->employment_id, 'person_name' => trim($r->first_names.' '.$r->paternal_surname), 'employee_code' => $r->employee_code,
            'org_unit_name' => $r->unit_name, 'manager_name' => $r->manager_employment_id === null ? null : trim($r->m_first.' '.$r->m_last),
            'due_on' => $r->due_on === null ? null : (string) $r->due_on, 'is_mandatory' => (bool) $r->is_mandatory,
        ])->values()->all();

        return [
            'group_by' => $groupBy, 'groups' => $groups, 'overdue' => $overdue,
            'totals' => ['total' => $rows->count(), 'completed' => $rows->where('status', 'completed')->count(), 'overdue' => $rows->where('status', 'overdue')->count(),
                'in_progress' => $rows->where('status', 'in_progress')->count(), 'not_started' => $rows->where('status', 'not_started')->count()],
        ];
    }

    /**
     * LMS-6 · Portal: mis cursos asignados con su avance y el catálogo publicado al que puedo inscribirme.
     *
     * @return array<string, mixed>
     */
    public function mine(string $userId): array
    {
        $own = $this->access->ownEmployments($userId);
        $assigned = DB::table('enrollments')->whereIn('employment_id', $own === [] ? ['00000000-0000-0000-0000-000000000000'] : $own)->where('status', '!=', 'cancelled')
            ->orderByRaw("CASE status WHEN 'overdue' THEN 0 WHEN 'in_progress' THEN 1 WHEN 'not_started' THEN 2 WHEN 'failed' THEN 3 ELSE 4 END")->orderBy('due_on')
            ->pluck('id')->map(fn ($v): array => $this->enrollments->view((string) $v))->values()->all();
        $open = array_column(array_filter($assigned, fn (array $e): bool => in_array($e['status'], EnrollmentStateMachine::OPEN, true) || $e['status'] === 'completed'), 'course_id');
        $available = DB::table('courses')->where('status', 'published')->whereNull('deleted_at')->whereNotIn('id', $open === [] ? ['00000000-0000-0000-0000-000000000000'] : $open)
            ->orderBy('title')->limit(100)->get()->map(fn ($c): array => ['id' => (string) $c->id, 'code' => (string) $c->code, 'title' => (string) $c->title,
                'description' => $c->description, 'modality' => (string) $c->modality, 'duration_minutes' => $c->duration_minutes === null ? null : (int) $c->duration_minutes,
                'is_mandatory' => (bool) $c->is_mandatory, 'category_name' => $c->course_category_id === null ? null : DB::table('course_categories')->where('id', $c->course_category_id)->value('name')])
            ->values()->all();

        return ['assigned' => $assigned, 'available' => $available,
            'certificates' => DB::table('certificates')->whereIn('employment_id', $own === [] ? ['00000000-0000-0000-0000-000000000000'] : $own)->count()];
    }

    /**
     * Inscripciones y certificados de una relación laboral (pestaña Capacitaciones de la ficha).
     *
     * @return array<string, mixed>
     */
    public function forEmployment(string $employmentId): array
    {
        return [
            'employment_id' => $employmentId,
            'enrollments' => DB::table('enrollments')->where('employment_id', $employmentId)->orderByDesc('created_at')->pluck('id')
                ->map(fn ($v): array => $this->enrollments->view((string) $v))->values()->all(),
            'certificates' => DB::table('certificates')->where('employment_id', $employmentId)->orderByDesc('issued_on')->pluck('id')
                ->map(fn ($v): array => $this->certificates->view((string) $v))->values()->all(),
        ];
    }
}
