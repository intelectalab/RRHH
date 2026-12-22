<?php

namespace App\Modules\Sst\Application;

use App\Shared\Audit\AuditLogger;
use App\Shared\Tenancy\TenancyScope;
use App\Shared\Time\LocalDate;
use Illuminate\Support\Facades\DB;

/**
 * SST-6 · Capacitaciones y simulacros de SST, y plan anual con su cumplimiento.
 *
 * - Una capacitación puede apoyarse en un curso del módulo de aprendizaje: cuando el colaborador completa el curso
 *   (evento course.completed), su asistencia se marca sola (sin importar clases de otro módulo, regla 8).
 * - El registro anual por trabajador junta las capacitaciones de SST a las que asistió.
 * - Quien no completó una capacitación obligatoria de su empresa aparece con su jefe.
 */
final class Trainings
{
    public const KINDS = ['induction', 'specific', 'general', 'emergency'];

    public const DRILL_KINDS = ['earthquake', 'fire', 'evacuation', 'spill', 'first_aid', 'other'];

    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * @param  array<string, mixed>  $filters
     * @return list<array<string, mixed>>
     */
    public function list(array $filters): array
    {
        $q = DB::table('sst_trainings')->whereNull('deleted_at');
        foreach (['legal_entity_id', 'site_id', 'kind', 'status'] as $f) {
            if (isset($filters[$f])) {
                $q->where($f, $filters[$f]);
            }
        }
        if (isset($filters['year'])) {
            $q->whereRaw('extract(year from coalesce(held_on, planned_on)) = ?', [(int) $filters['year']]);
        }

        return array_values($q->orderByDesc('planned_on')->limit(500)->get()->map(fn (\stdClass $t): array => $this->present($t, false))->all());
    }

    /**
     * @return array<string, mixed>
     */
    public function show(string $id): array
    {
        return $this->present($this->find($id), true);
    }

    /**
     * @param  array<string, mixed>  $in
     * @return array<string, mixed>
     */
    public function save(?string $id, array $in): array
    {
        $cur = $id === null ? null : $this->find($id);
        if ($cur !== null && (string) $cur->status !== 'planned') {
            throw SstSupport::conflict('invalid_transition', (string) trans('sst.trainings.not_planned'));
        }
        $row = [];
        $creating = $cur === null;
        if ($creating || array_key_exists('legal_entity_id', $in)) {
            $row['legal_entity_id'] = SstSupport::ref('legal_entities', $in['legal_entity_id'] ?? null, 'legal_entity_id', true);
        }
        if ($creating || array_key_exists('topic', $in)) {
            $row['topic'] = SstSupport::text($in, 'topic', true, 300);
        }
        if ($creating || array_key_exists('kind', $in)) {
            $row['kind'] = SstSupport::enum($in, 'kind', self::KINDS, true);
        }
        if ($creating || array_key_exists('planned_on', $in)) {
            $row['planned_on'] = SstSupport::date($in['planned_on'] ?? null, 'planned_on', true);
        }
        foreach (['site_id' => 'sites', 'course_id' => 'courses', 'sst_program_activity_id' => 'sst_program_activities'] as $f => $table) {
            if (array_key_exists($f, $in)) {
                $row[$f] = SstSupport::ref($table, $in[$f], $f);
            }
        }
        if (array_key_exists('mandatory', $in)) {
            $row['mandatory'] = $in['mandatory'] === true;
        }
        if (array_key_exists('trainer', $in)) {
            $row['trainer'] = SstSupport::text($in, 'trainer', false, 300);
        }
        if (array_key_exists('hours', $in)) {
            if ($in['hours'] !== null && (! is_numeric($in['hours']) || (float) $in['hours'] < 0 || (float) $in['hours'] > 1000)) {
                throw SstSupport::invalid('hours', (string) trans('sst.validation.range', ['field' => 'hours', 'min' => 0, 'max' => 1000]));
            }
            $row['hours'] = $in['hours'] === null ? null : (string) $in['hours'];
        }

        return DB::transaction(function () use ($cur, $row): array {
            if ($cur === null) {
                $id = (string) DB::table('sst_trainings')->insertGetId(['tenant_id' => TenancyScope::requireTenant(), 'status' => 'planned'] + $row);
                $this->audit->record('sst_training.created', 'sst_training', $id, null, $row);
            } else {
                $id = (string) $cur->id;
                DB::table('sst_trainings')->where('id', $id)->update($row);
                $this->audit->record('sst_training.updated', 'sst_training', $id, ['topic' => $cur->topic], $row);
            }

            return $this->show($id);
        });
    }

    /**
     * Registra la realización con la asistencia y la evaluación de cada participante.
     *
     * @param  array<string, mixed>  $in
     * @return array<string, mixed>
     */
    public function hold(string $id, array $in): array
    {
        $t = $this->find($id);
        if ((string) $t->status !== 'planned') {
            throw SstSupport::conflict('invalid_transition', (string) trans('sst.trainings.not_planned'));
        }
        $held = (string) SstSupport::date($in['held_on'] ?? null, 'held_on', true);
        if ($held > LocalDate::string()) {
            throw SstSupport::invalid('held_on', (string) trans('sst.trainings.future'));
        }
        $attendees = $in['attendees'] ?? null;
        if (! is_array($attendees) || $attendees === [] || ! array_is_list($attendees)) {
            throw SstSupport::invalid('attendees', (string) trans('sst.trainings.attendees_required'));
        }
        $rows = [];
        foreach ($attendees as $n => $a) {
            if (! is_array($a)) {
                throw SstSupport::invalid("attendees.{$n}", (string) trans('sst.trainings.attendees_required'));
            }
            $emp = (string) SstSupport::ref('employments', $a['employment_id'] ?? null, "attendees.{$n}.employment_id", true);
            $score = $a['score'] ?? null;
            if ($score !== null && (! is_numeric($score) || (float) $score < 0 || (float) $score > 100)) {
                throw SstSupport::invalid("attendees.{$n}.score", (string) trans('sst.validation.range', ['field' => 'score', 'min' => 0, 'max' => 100]));
            }
            $rows[$emp] = ['attended' => ($a['attended'] ?? true) === true, 'score' => $score === null ? null : (string) $score];
        }

        return DB::transaction(function () use ($id, $held, $rows): array {
            DB::table('sst_trainings')->where('id', $id)->update(['status' => 'held', 'held_on' => $held]);
            foreach ($rows as $emp => $r) {
                DB::table('sst_training_attendees')->upsert([['tenant_id' => TenancyScope::requireTenant(), 'sst_training_id' => $id, 'employment_id' => $emp] + $r],
                    ['tenant_id', 'sst_training_id', 'employment_id'], ['attended', 'score']);
            }
            $this->audit->record('sst_training.held', 'sst_training', $id, ['status' => 'planned'], ['status' => 'held', 'held_on' => $held, 'attendees' => count($rows)]);

            return $this->show($id);
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function cancel(string $id, ?string $reason): array
    {
        $t = $this->find($id);
        if ((string) $t->status !== 'planned') {
            throw SstSupport::conflict('invalid_transition', (string) trans('sst.trainings.not_planned'));
        }
        if ($reason === null) {
            throw SstSupport::invalid('reason', (string) trans('sst.validation.reason_required'));
        }
        DB::transaction(function () use ($id, $reason): void {
            DB::table('sst_trainings')->where('id', $id)->update(['status' => 'cancelled']);
            $this->audit->record('sst_training.cancelled', 'sst_training', $id, ['status' => 'planned'], ['status' => 'cancelled'], $reason);
        });

        return $this->show($id);
    }

    /**
     * Curso completado en el módulo de aprendizaje: marca la asistencia en las capacitaciones de SST de ese curso
     * (idempotente).
     */
    public function courseCompleted(string $courseId, string $employmentId, ?string $completedOn, mixed $score): int
    {
        $n = 0;
        foreach (DB::table('sst_trainings')->where('course_id', $courseId)->whereNull('deleted_at')->where('status', '!=', 'cancelled')->get() as $t) {
            DB::table('sst_training_attendees')->upsert([['tenant_id' => TenancyScope::requireTenant(), 'sst_training_id' => $t->id, 'employment_id' => $employmentId,
                'attended' => true, 'score' => is_numeric($score) ? (string) $score : null]], ['tenant_id', 'sst_training_id', 'employment_id'], ['attended', 'score']);
            if ((string) $t->status === 'planned' && $completedOn !== null) {
                DB::table('sst_trainings')->where('id', $t->id)->update(['status' => 'held', 'held_on' => $completedOn]);
            }
            $n++;
        }

        return $n;
    }

    /**
     * Registro anual por trabajador: capacitaciones de SST a las que asistió en el año.
     *
     * @param  array<string, mixed>  $filters
     * @return list<array<string, mixed>>
     */
    public function workerRecord(array $filters): array
    {
        $year = (int) (SstSupport::int($filters, 'year', 2000, 2100) ?? (int) now()->format('Y'));
        $q = DB::table('sst_training_attendees as a')->join('sst_trainings as t', 't.id', '=', 'a.sst_training_id')->whereNull('t.deleted_at')
            ->where('t.status', 'held')->where('a.attended', true)->whereRaw('extract(year from t.held_on) = ?', [$year]);
        if (isset($filters['employment_id'])) {
            $q->where('a.employment_id', $filters['employment_id']);
        }
        if (isset($filters['legal_entity_id'])) {
            $q->where('t.legal_entity_id', $filters['legal_entity_id']);
        }
        $out = [];
        foreach ($q->orderBy('t.held_on')->get(['a.employment_id', 'a.score', 't.id', 't.topic', 't.kind', 't.held_on', 't.hours', 't.mandatory']) as $r) {
            $emp = (string) $r->employment_id;
            $out[$emp] ??= ['employment_id' => $emp, 'person_name' => SstSupport::personName($emp), 'year' => $year, 'hours' => 0.0, 'trainings' => []];
            $out[$emp]['trainings'][] = ['id' => (string) $r->id, 'topic' => (string) $r->topic, 'kind' => (string) $r->kind, 'held_on' => substr((string) $r->held_on, 0, 10),
                'hours' => $r->hours === null ? null : (string) $r->hours, 'mandatory' => (bool) $r->mandatory, 'score' => $r->score === null ? null : (string) $r->score];
            $out[$emp]['hours'] += (float) ($r->hours ?? 0);
        }

        return array_values(array_map(fn (array $w): array => ['hours' => number_format($w['hours'], 2, '.', ''), 'count' => count($w['trainings'])] + $w, $out));
    }

    /**
     * Quien no completó una capacitación obligatoria (realizada) de su empresa, con su jefe.
     *
     * @param  array<string, mixed>  $filters
     * @return list<array<string, mixed>>
     */
    public function missing(array $filters): array
    {
        $day = LocalDate::string();
        $out = [];
        $trainings = DB::table('sst_trainings')->whereNull('deleted_at')->where('mandatory', true)->where('status', 'held');
        if (isset($filters['legal_entity_id'])) {
            $trainings->where('legal_entity_id', $filters['legal_entity_id']);
        }
        if (isset($filters['year'])) {
            $trainings->whereRaw('extract(year from held_on) = ?', [(int) $filters['year']]);
        }
        foreach ($trainings->get() as $t) {
            $q = DB::table('employments as e')->where('e.legal_entity_id', $t->legal_entity_id)->whereNull('e.deleted_at')
                ->whereIn('e.status', ['active', 'suspended', 'terminating'])->where('e.hire_date', '<=', $t->held_on)
                ->whereNotExists(fn ($s) => $s->from('sst_training_attendees as a')->whereColumn('a.employment_id', 'e.id')->where('a.sst_training_id', $t->id)->where('a.attended', true));
            if ($t->site_id !== null) {
                $q->whereExists(fn ($s) => $s->from('employment_assignments as x')->whereColumn('x.employment_id', 'e.id')->where('x.site_id', $t->site_id)
                    ->whereNull('x.deleted_at')->where('x.valid_from', '<=', $day)->where(fn ($w) => $w->whereNull('x.valid_to')->orWhere('x.valid_to', '>=', $day)));
            }
            foreach ($q->pluck('e.id') as $emp) {
                $manager = DB::table('employment_assignments')->where('employment_id', $emp)->whereNull('deleted_at')->where('valid_from', '<=', $day)
                    ->where(fn ($w) => $w->whereNull('valid_to')->orWhere('valid_to', '>=', $day))->orderByDesc('valid_from')->value('manager_employment_id');
                $out[] = ['employment_id' => (string) $emp, 'person_name' => SstSupport::personName((string) $emp),
                    'manager_employment_id' => $manager === null ? null : (string) $manager, 'manager_name' => SstSupport::personName($manager === null ? null : (string) $manager),
                    'training_id' => (string) $t->id, 'topic' => (string) $t->topic, 'held_on' => substr((string) $t->held_on, 0, 10)];
            }
        }

        return $out;
    }

    // ---- Simulacros

    /**
     * @param  array<string, mixed>  $filters
     * @return list<array<string, mixed>>
     */
    public function drills(array $filters): array
    {
        $q = DB::table('sst_drills')->whereNull('deleted_at');
        foreach (['legal_entity_id', 'site_id', 'kind'] as $f) {
            if (isset($filters[$f])) {
                $q->where($f, $filters[$f]);
            }
        }

        return array_values($q->orderByDesc('held_on')->get()->map(fn (\stdClass $d): array => $this->presentDrill($d))->all());
    }

    /**
     * @param  array<string, mixed>  $in
     * @return array<string, mixed>
     */
    public function createDrill(array $in): array
    {
        $row = ['legal_entity_id' => SstSupport::ref('legal_entities', $in['legal_entity_id'] ?? null, 'legal_entity_id', true),
            'site_id' => SstSupport::ref('sites', $in['site_id'] ?? null, 'site_id'), 'kind' => SstSupport::enum($in, 'kind', self::DRILL_KINDS, true),
            'held_on' => SstSupport::date($in['held_on'] ?? null, 'held_on', true), 'participants_count' => SstSupport::int($in, 'participants_count', 0, 100000),
            'evaluation' => SstSupport::text($in, 'evaluation')];

        return DB::transaction(function () use ($row): array {
            $id = (string) DB::table('sst_drills')->insertGetId(['tenant_id' => TenancyScope::requireTenant()] + $row);
            $this->audit->record('sst_drill.recorded', 'sst_drill', $id, null, $row);

            return $this->presentDrill(DB::table('sst_drills')->where('id', $id)->firstOrFail());
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function presentDrill(\stdClass $d): array
    {
        return ['id' => (string) $d->id, 'legal_entity_id' => (string) $d->legal_entity_id, 'site_id' => $d->site_id === null ? null : (string) $d->site_id,
            'kind' => (string) $d->kind, 'held_on' => substr((string) $d->held_on, 0, 10), 'participants_count' => $d->participants_count === null ? null : (int) $d->participants_count,
            'evaluation' => $d->evaluation, 'created_at' => $d->created_at];
    }

    // ---- Plan anual de SST

    /**
     * @param  array<string, mixed>  $filters
     * @return list<array<string, mixed>>
     */
    public function programs(array $filters): array
    {
        $q = DB::table('sst_programs')->whereNull('deleted_at');
        foreach (['legal_entity_id', 'fiscal_year', 'status'] as $f) {
            if (isset($filters[$f])) {
                $q->where($f, $filters[$f]);
            }
        }

        return array_values($q->orderByDesc('fiscal_year')->get()->map(fn (\stdClass $p): array => $this->presentProgram($p, false))->all());
    }

    /**
     * @return array<string, mixed>
     */
    public function program(string $id): array
    {
        return $this->presentProgram($this->findProgram($id), true);
    }

    /**
     * @param  array<string, mixed>  $in
     * @return array<string, mixed>
     */
    public function createProgram(array $in): array
    {
        $row = ['legal_entity_id' => (string) SstSupport::ref('legal_entities', $in['legal_entity_id'] ?? null, 'legal_entity_id', true),
            'fiscal_year' => (int) SstSupport::int($in, 'fiscal_year', 2000, 2100, true), 'title' => (string) SstSupport::text($in, 'title', true, 300),
            'objectives' => SstSupport::text($in, 'objectives')];
        if (DB::table('sst_programs')->where('legal_entity_id', $row['legal_entity_id'])->where('fiscal_year', $row['fiscal_year'])->whereNull('deleted_at')->exists()) {
            throw SstSupport::conflict('already_exists', (string) trans('sst.programs.exists'));
        }

        return DB::transaction(function () use ($row): array {
            $id = (string) DB::table('sst_programs')->insertGetId(['tenant_id' => TenancyScope::requireTenant(), 'status' => 'draft'] + $row);
            $this->audit->record('sst_program.created', 'sst_program', $id, null, $row);

            return $this->program($id);
        });
    }

    /**
     * @param  array<string, mixed>  $in
     * @return array<string, mixed>
     */
    public function addActivity(string $programId, array $in): array
    {
        $p = $this->findProgram($programId);
        if ((string) $p->status === 'closed') {
            throw SstSupport::conflict('invalid_transition', (string) trans('sst.programs.closed'));
        }
        $row = ['title' => (string) SstSupport::text($in, 'title', true, 300), 'planned_on' => SstSupport::date($in['planned_on'] ?? null, 'planned_on', true),
            'responsible_user_id' => SstSupport::userRef($in['responsible_user_id'] ?? null, 'responsible_user_id')];
        DB::transaction(function () use ($programId, $row): void {
            $id = (string) DB::table('sst_program_activities')->insertGetId(['tenant_id' => TenancyScope::requireTenant(), 'sst_program_id' => $programId, 'status' => 'planned'] + $row);
            $this->audit->record('sst_program.activity_added', 'sst_program', $programId, null, ['activity_id' => $id] + $row);
        });

        return $this->program($programId);
    }

    /**
     * @param  array<string, mixed>  $in
     * @return array<string, mixed>
     */
    public function completeActivity(string $activityId, array $in): array
    {
        $a = SstSupport::isUuid($activityId) ? DB::table('sst_program_activities')->where('id', $activityId)->first() : null;
        if ($a === null) {
            throw SstSupport::notFound();
        }
        if (! in_array((string) $a->status, ['planned', 'overdue'], true)) {
            throw SstSupport::conflict('invalid_transition', (string) trans('errors.invalid_transition'));
        }
        $done = SstSupport::date($in['done_on'] ?? null, 'done_on') ?? LocalDate::string();
        DB::transaction(function () use ($a, $done): void {
            DB::table('sst_program_activities')->where('id', $a->id)->update(['status' => 'done', 'done_on' => $done]);
            $this->audit->record('sst_program.activity_done', 'sst_program', (string) $a->sst_program_id, ['status' => $a->status], ['activity_id' => (string) $a->id, 'status' => 'done']);
        });

        return $this->program((string) $a->sst_program_id);
    }

    /**
     * Aprobación del plan anual (por el comité o el supervisor): de borrador a aprobado.
     *
     * @return array<string, mixed>
     */
    public function approveProgram(string $id): array
    {
        $p = $this->findProgram($id);
        if ((string) $p->status !== 'draft') {
            throw SstSupport::conflict('invalid_transition', (string) trans('errors.invalid_transition'));
        }
        DB::transaction(function () use ($id): void {
            DB::table('sst_programs')->where('id', $id)->update(['status' => 'approved']);
            $this->audit->record('sst_program.approved', 'sst_program', $id, ['status' => 'draft'], ['status' => 'approved']);
        });

        return $this->program($id);
    }

    /**
     * @return array<string, mixed>
     */
    public function presentProgram(\stdClass $p, bool $detail): array
    {
        $acts = DB::table('sst_program_activities')->where('sst_program_id', $p->id)->where('status', '!=', 'cancelled');
        $total = (clone $acts)->count();
        $done = (clone $acts)->where('status', 'done')->count();
        $out = ['id' => (string) $p->id, 'legal_entity_id' => (string) $p->legal_entity_id, 'fiscal_year' => (int) $p->fiscal_year, 'title' => (string) $p->title,
            'objectives' => $p->objectives, 'status' => (string) $p->status, 'activities_total' => $total, 'activities_done' => $done,
            'compliance_pct' => $total === 0 ? null : (int) floor($done * 100 / $total), 'created_at' => $p->created_at, 'updated_at' => $p->updated_at];
        if ($detail) {
            $today = LocalDate::string();
            $out['activities'] = array_values(DB::table('sst_program_activities')->where('sst_program_id', $p->id)->orderBy('planned_on')->get()
                ->map(fn (\stdClass $a): array => ['id' => (string) $a->id, 'title' => (string) $a->title, 'planned_on' => $a->planned_on === null ? null : substr((string) $a->planned_on, 0, 10),
                    'done_on' => $a->done_on === null ? null : substr((string) $a->done_on, 0, 10),
                    'responsible_user_id' => $a->responsible_user_id === null ? null : (string) $a->responsible_user_id,
                    'status' => (string) $a->status === 'planned' && $a->planned_on !== null && substr((string) $a->planned_on, 0, 10) < $today ? 'overdue' : (string) $a->status])->all());
        }

        return $out;
    }

    /**
     * @return array<string, mixed>
     */
    public function present(\stdClass $t, bool $detail): array
    {
        $att = DB::table('sst_training_attendees')->where('sst_training_id', $t->id);
        $out = ['id' => (string) $t->id, 'legal_entity_id' => (string) $t->legal_entity_id, 'site_id' => $t->site_id === null ? null : (string) $t->site_id,
            'topic' => (string) $t->topic, 'kind' => (string) $t->kind, 'mandatory' => (bool) $t->mandatory,
            'planned_on' => $t->planned_on === null ? null : substr((string) $t->planned_on, 0, 10), 'held_on' => $t->held_on === null ? null : substr((string) $t->held_on, 0, 10),
            'hours' => $t->hours === null ? null : (string) $t->hours, 'trainer' => $t->trainer, 'course_id' => $t->course_id === null ? null : (string) $t->course_id,
            'sst_program_activity_id' => $t->sst_program_activity_id === null ? null : (string) $t->sst_program_activity_id,
            'attended_count' => (clone $att)->where('attended', true)->count(), 'status' => (string) $t->status,
            'created_at' => $t->created_at, 'updated_at' => $t->updated_at];
        if ($detail) {
            $out['attendees'] = array_values($att->get()->map(fn (\stdClass $a): array => ['employment_id' => (string) $a->employment_id,
                'person_name' => SstSupport::personName((string) $a->employment_id), 'attended' => (bool) $a->attended, 'score' => $a->score === null ? null : (string) $a->score])->all());
        }

        return $out;
    }

    public function find(string $id): \stdClass
    {
        $t = SstSupport::isUuid($id) ? DB::table('sst_trainings')->where('id', $id)->whereNull('deleted_at')->first() : null;
        if ($t === null) {
            throw SstSupport::notFound();
        }

        return $t;
    }

    private function findProgram(string $id): \stdClass
    {
        $p = SstSupport::isUuid($id) ? DB::table('sst_programs')->where('id', $id)->whereNull('deleted_at')->first() : null;
        if ($p === null) {
            throw SstSupport::notFound();
        }

        return $p;
    }
}
