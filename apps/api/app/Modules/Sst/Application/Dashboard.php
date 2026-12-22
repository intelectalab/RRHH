<?php

namespace App\Modules\Sst\Application;

use App\Shared\Time\AttendanceRecords;
use App\Shared\Time\LocalDate;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * SST-9 · Tablero de SST por empresa, sede y periodo.
 *
 * - Índices de frecuencia, gravedad y accidentabilidad con las horas trabajadas reales que calculó el módulo de
 *   asistencia (puerto AttendanceRecords). Sin asistencia no se estiman horas: los índices quedan vacíos y se explica.
 *   La base de horas y el divisor del índice de accidentabilidad son parámetros (regla 4).
 * - Días sin accidentes, medidas pendientes y vencidas, y una sola lista de vencimientos del sistema de gestión.
 */
final class Dashboard
{
    public function __construct(private readonly SstSupport $support, private readonly AttendanceRecords $attendance) {}

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function summary(array $filters): array
    {
        $entity = SstSupport::ref('legal_entities', $filters['legal_entity_id'] ?? null, 'legal_entity_id');
        $site = SstSupport::ref('sites', $filters['site_id'] ?? null, 'site_id');
        $to = SstSupport::date($filters['to'] ?? null, 'to') ?? LocalDate::string();
        $from = SstSupport::date($filters['from'] ?? null, 'from') ?? CarbonImmutable::parse($to)->startOfYear()->toDateString();
        if ($to < $from) {
            throw SstSupport::invalid('to', (string) trans('sst.records.range'));
        }
        $last = DB::table('sst_incidents')->whereNull('deleted_at')->where('kind', 'work_accident')->where('status', '!=', 'dismissed')
            ->when($entity !== null, fn ($q) => $q->where('legal_entity_id', $entity))->when($site !== null, fn ($q) => $q->where('site_id', $site))->max('occurred_at');
        $actions = DB::table('corrective_actions')->when($entity !== null, fn ($q) => $q->where('legal_entity_id', $entity));

        return [
            'legal_entity_id' => $entity, 'site_id' => $site, 'from' => $from, 'to' => $to,
            'indices' => $this->indices(['legal_entity_id' => $entity, 'site_id' => $site, 'from' => $from, 'to' => $to]),
            'last_accident_at' => $last === null ? null : CarbonImmutable::parse((string) $last)->toIso8601String(),
            'days_without_accidents' => $last === null ? null : (int) CarbonImmutable::parse((string) $last)->startOfDay()->diffInDays(now()->startOfDay()),
            'open_incidents' => DB::table('sst_incidents')->whereNull('deleted_at')->whereNotIn('status', ['closed', 'dismissed'])
                ->when($entity !== null, fn ($q) => $q->where('legal_entity_id', $entity))->when($site !== null, fn ($q) => $q->where('site_id', $site))->count(),
            'pending_actions' => (clone $actions)->whereIn('status', ['open', 'in_progress', 'overdue', 'done'])->count(),
            'overdue_actions' => (clone $actions)->where('status', 'overdue')->count(),
            'expirations' => $this->expirations($entity, $site),
        ];
    }

    /**
     * Índices del periodo. IF = accidentes incapacitantes × base / horas; IG = días perdidos × base / horas;
     * IA = IF × IG / divisor.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function indices(array $filters): array
    {
        $entity = $filters['legal_entity_id'] ?? null;
        $site = $filters['site_id'] ?? null;
        $from = (string) $filters['from'];
        $to = (string) $filters['to'];
        $acc = DB::table('sst_incidents')->whereNull('deleted_at')->where('kind', 'work_accident')->where('status', '!=', 'dismissed')
            ->where('occurred_at', '>=', $from)->where('occurred_at', '<', CarbonImmutable::parse($to)->addDay()->toDateString())
            ->when($entity !== null, fn ($q) => $q->where('legal_entity_id', $entity))->when($site !== null, fn ($q) => $q->where('site_id', $site));
        $accidents = (clone $acc)->count();
        $disabling = (clone $acc)->where(fn ($w) => $w->whereIn('severity', ['disabling', 'fatal'])->orWhere('lost_days', '>', 0))->count();
        $lost = (int) (clone $acc)->sum('lost_days');
        $hours = $this->hoursWorked($entity, $site, $from, $to);
        $base = (int) ($this->support->param('sst.indice_horas_base', $entity) ?? 0);
        $divisor = (int) ($this->support->param('sst.indice_accidentabilidad_divisor', $entity) ?? 0);
        $fi = $hours === null || $hours <= 0 || $base <= 0 ? null : round($disabling * $base / $hours, 2);
        $si = $hours === null || $hours <= 0 || $base <= 0 ? null : round($lost * $base / $hours, 2);

        return [
            'accidents' => $accidents, 'disabling_accidents' => $disabling, 'lost_days' => $lost,
            'hours_worked' => $hours === null ? null : round($hours, 2), 'hours_source' => $hours === null ? 'unavailable' : 'attendance',
            'hours_base' => $base, 'frequency_index' => $fi, 'severity_index' => $si,
            'accident_index' => $fi === null || $si === null || $divisor <= 0 ? null : round($fi * $si / $divisor, 2),
            'explanation' => (string) trans($hours === null ? 'sst.dashboard.no_hours' : 'sst.dashboard.formula', ['base' => $base, 'divisor' => $divisor]),
        ];
    }

    /**
     * Horas trabajadas reales del periodo (minutos que calculó asistencia), o null si asistencia no está activa.
     */
    private function hoursWorked(?string $entity, ?string $site, string $from, string $to): ?float
    {
        if (! $this->attendance->isActive()) {
            return null;
        }
        $q = DB::table('employments as e')->whereNull('e.deleted_at')->where('e.hire_date', '<=', $to)
            ->where(fn ($w) => $w->whereNull('e.termination_date')->orWhere('e.termination_date', '>=', $from))
            ->when($entity !== null, fn ($w) => $w->where('e.legal_entity_id', $entity));
        if ($site !== null) {
            $q->whereExists(fn ($s) => $s->from('employment_assignments as a')->whereColumn('a.employment_id', 'e.id')->where('a.site_id', $site)->whereNull('a.deleted_at')
                ->where('a.valid_from', '<=', $to)->where(fn ($w) => $w->whereNull('a.valid_to')->orWhere('a.valid_to', '>=', $from)));
        }
        $minutes = 0;
        foreach ($q->pluck('e.id') as $emp) {
            foreach ($this->attendance->days((string) $emp, $from, $to) as $day) {
                $minutes += (int) $day['worked_minutes'];
            }
        }

        return $minutes / 60;
    }

    /**
     * Vencimientos del sistema de gestión en una sola lista (exámenes, equipos, mandato del comité, actividades del plan
     * y medidas correctivas), ordenados por fecha.
     *
     * @return list<array<string, mixed>>
     */
    private function expirations(?string $entity, ?string $site): array
    {
        $days = (int) ($this->support->param('sst.aviso_examen_dias', $entity) ?? 30);
        $limit = now()->addDays(max($days, (int) ($this->support->param('sst.aviso_epp_dias', $entity) ?? 15)))->toDateString();
        $today = LocalDate::string();
        $out = [];
        $exams = DB::table('occupational_exams as x')->join('employments as e', 'e.id', '=', 'x.employment_id')->whereNull('x.deleted_at')->where('x.status', 'done')
            ->whereIn('e.status', ['active', 'suspended', 'terminating'])->whereNotNull('x.next_exam_on')->where('x.next_exam_on', '<=', $limit)
            ->whereNotExists(fn ($s) => $s->from('occupational_exams as y')->whereColumn('y.employment_id', 'x.employment_id')->whereNull('y.deleted_at')
                ->whereIn('y.status', ['done', 'scheduled'])->whereColumn('y.exam_on', '>', 'x.exam_on'))
            ->when($entity !== null, fn ($q) => $q->where('e.legal_entity_id', $entity))->get(['x.id', 'x.employment_id', 'x.next_exam_on']);
        foreach ($exams as $x) {
            $out[] = ['type' => 'medical_exam', 'id' => (string) $x->id, 'label' => (string) SstSupport::personName((string) $x->employment_id), 'due_on' => substr((string) $x->next_exam_on, 0, 10)];
        }
        $equipment = DB::table('safety_equipment as s')->join('sites as t', 't.id', '=', 's.site_id')->whereNull('s.deleted_at')
            ->when($entity !== null, fn ($q) => $q->where('t.legal_entity_id', $entity))->when($site !== null, fn ($q) => $q->where('s.site_id', $site))
            ->where(fn ($w) => $w->where('s.expires_on', '<=', $limit)->orWhere('s.next_inspection_on', '<=', $limit))->get(['s.id', 's.code', 's.kind', 's.expires_on', 's.next_inspection_on']);
        foreach ($equipment as $s) {
            $dates = array_values(array_filter([$s->expires_on === null ? null : substr((string) $s->expires_on, 0, 10), $s->next_inspection_on === null ? null : substr((string) $s->next_inspection_on, 0, 10)]));
            $due = $dates === [] ? $limit : min($dates);
            $out[] = ['type' => 'safety_equipment', 'id' => (string) $s->id, 'label' => $s->code.' · '.trans('sst.equipment.kinds.'.$s->kind), 'due_on' => $due];
        }
        $committees = DB::table('sst_committees')->whereNull('deleted_at')->where('status', 'active')->whereNotNull('term_end')
            ->where('term_end', '<=', LocalDate::today()->addMonths(3)->toDateString())->when($entity !== null, fn ($q) => $q->where('legal_entity_id', $entity))->get(['id', 'kind', 'term_end']);
        foreach ($committees as $c) {
            $out[] = ['type' => 'committee_term', 'id' => (string) $c->id, 'label' => (string) trans('sst.committees.kinds.'.$c->kind), 'due_on' => substr((string) $c->term_end, 0, 10)];
        }
        $activities = DB::table('sst_program_activities as a')->join('sst_programs as p', 'p.id', '=', 'a.sst_program_id')->whereNull('p.deleted_at')
            ->where('a.status', 'planned')->where('a.planned_on', '<=', $limit)->when($entity !== null, fn ($q) => $q->where('p.legal_entity_id', $entity))->get(['a.id', 'a.title', 'a.planned_on']);
        foreach ($activities as $a) {
            $out[] = ['type' => 'program_activity', 'id' => (string) $a->id, 'label' => (string) $a->title, 'due_on' => substr((string) $a->planned_on, 0, 10)];
        }
        $actions = DB::table('corrective_actions')->whereIn('status', ['open', 'in_progress', 'overdue'])->where('due_on', '<=', $limit)
            ->when($entity !== null, fn ($q) => $q->where('legal_entity_id', $entity))->get(['id', 'description', 'due_on']);
        foreach ($actions as $a) {
            $out[] = ['type' => 'corrective_action', 'id' => (string) $a->id, 'label' => mb_substr((string) $a->description, 0, 120), 'due_on' => substr((string) $a->due_on, 0, 10)];
        }
        usort($out, fn ($a, $b) => strcmp((string) $a['due_on'], (string) $b['due_on']));

        return array_map(fn (array $r): array => $r + ['overdue' => $r['due_on'] < $today], $out);
    }
}
