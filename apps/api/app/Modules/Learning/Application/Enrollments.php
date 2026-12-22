<?php

namespace App\Modules\Learning\Application;

use App\Modules\Learning\Domain\AssessmentGrader;
use App\Modules\Learning\Domain\EnrollmentStateMachine;
use App\Shared\Audit\AuditLogger;
use App\Shared\Exceptions\AyniException;
use App\Shared\Files\FileService;
use App\Shared\Notifications\Notifier;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\OutboxService;
use App\Shared\Settings\ParameterResolver;
use App\Shared\Talent\CompetencyLevels;
use App\Shared\Tenancy\TenancyScope;
use App\Shared\Time\LocalDate;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * LMS-2 · LMS-3 · LMS-5 · LMS-6 · Inscripciones (ME-28).
 *
 * - Asignar crea una inscripción por persona de la población (persona, equipo, unidad con sus subunidades, puesto,
 *   sede, empresa o todos) con fecha límite y obligatoriedad; no duplica una inscripción abierta ni una completada
 *   vigente. Las reglas inscriben también a quien entra después a la población (RN-LMS-04).
 * - El avance se guarda por lección con la posición para retomar; la versión cursada queda fijada al iniciar
 *   (RN-LMS-05). El curso se completa solo con las lecciones obligatorias vistas y la evaluación aprobada
 *   (RN-LMS-01): completar emite el certificado y registra el nivel de competencia del curso (CMP-4, fuente «course»).
 * - Vencer y completar los hace el sistema; al cesar, las pendientes se cancelan (RN-LMS-07).
 */
final class Enrollments
{
    public function __construct(
        private readonly EnrollmentStateMachine $machine,
        private readonly Certificates $certificates,
        private readonly CompetencyLevels $competencies,
        private readonly LearningAccess $access,
        private readonly AuditLogger $audit,
        private readonly OutboxService $outbox,
        private readonly Notifier $notifier,
        private readonly FileService $files,
        private readonly ParameterResolver $parameters,
    ) {}

    /**
     * LMS-5 · Asigna un curso publicado a una población.
     *
     * @param  array<string, mixed>  $input
     * @param  list<string>|null  $scopeEmployments  relaciones del alcance de quien asigna (null = toda la organización)
     * @return array{created: int, skipped: int, enrollment_ids: list<string>}
     */
    public function assign(string $courseId, array $input, ?array $scopeEmployments, ?string $userId, ?string $ruleId = null): array
    {
        $course = DB::table('courses')->where('id', $courseId)->whereNull('deleted_at')->first();
        abort_unless($course !== null, 404);
        if ($course->status !== 'published') {
            throw new AyniException('course_not_published', 422, (string) trans('learning.enrollments.not_published'));
        }
        $population = $this->population($input);
        if ($scopeEmployments !== null) {
            $population = array_values(array_intersect($population, $scopeEmployments));
        }
        if ($population === []) {
            if ($ruleId !== null) {
                return ['created' => 0, 'skipped' => 0, 'enrollment_ids' => []];
            }
            throw new AyniException('validation_failed', 422, (string) trans('learning.enrollments.empty_population'));
        }
        $due = $input['due_on'] ?? (isset($input['due_days']) ? LocalDate::today()->addDays((int) $input['due_days'])->toDateString() : null);
        $mandatory = (bool) ($input['is_mandatory'] ?? $course->is_mandatory);
        $created = [];
        DB::transaction(function () use ($population, $courseId, $due, $mandatory, $userId, $ruleId, $input, &$created): void {
            foreach ($population as $employment) {
                $id = $this->enroll($courseId, $employment, $due, $mandatory, (string) ($input['source'] ?? 'assigned'), $userId, $ruleId);
                if ($id !== null) {
                    $created[] = $id;
                }
            }
        });
        $this->audit->record('learning.course.assigned', 'course', $courseId, null, ['target_kind' => $input['target_kind'] ?? null, 'created' => count($created), 'due_on' => $due, 'is_mandatory' => $mandatory]);

        return ['created' => count($created), 'skipped' => count($population) - count($created), 'enrollment_ids' => $created];
    }

    /**
     * Crea la inscripción si la persona no tiene una abierta ni una completada vigente (idempotente).
     */
    public function enroll(string $courseId, string $employmentId, ?string $due, bool $mandatory, string $source, ?string $userId, ?string $ruleId = null, ?string $sessionId = null): ?string
    {
        $today = LocalDate::string();
        $exists = DB::table('enrollments')->where('course_id', $courseId)->where('employment_id', $employmentId)
            ->where(fn ($q) => $q->whereIn('status', EnrollmentStateMachine::OPEN)
                ->orWhere(fn ($w) => $w->where('status', 'completed')->where(fn ($x) => $x->whereNull('expires_on')->orWhere('expires_on', '>', $due ?? $today))))
            ->exists();
        if ($exists) {
            return null;
        }
        $id = (string) DB::table('enrollments')->insertGetId([
            'tenant_id' => TenancyScope::requireTenant(), 'course_id' => $courseId, 'employment_id' => $employmentId, 'course_assignment_rule_id' => $ruleId,
            'training_session_id' => $sessionId, 'source' => $source, 'status' => 'not_started', 'progress_pct' => 0, 'due_on' => $due,
            'is_mandatory' => $mandatory, 'assigned_by_user_id' => $userId,
        ]);
        $this->outbox->record(DomainEventTypes::COURSE_ASSIGNED, 'enrollment', $id, ['enrollment_id' => $id, 'course_id' => $courseId, 'employment_id' => $employmentId, 'due_on' => $due]);
        $user = $this->access->userOf($employmentId);
        if ($user !== null && $sessionId === null) {
            $title = (string) DB::table('courses')->where('id', $courseId)->value('title');
            $this->notifier->notify('learning.course_assigned', [$user], ['course' => $title, 'due_on' => $due ?? '—'], 'enrollment', $id);
        }

        return $id;
    }

    /**
     * LMS-5 · RN-LMS-04 · Inscribe a una persona en los cursos de las reglas activas que la alcanzan (al ingresar o al
     * cambiar de puesto, unidad o sede).
     *
     * @return list<string>
     */
    public function applyRulesFor(string $employmentId, bool $isNewHire): array
    {
        if (! DB::table('employments')->where('id', $employmentId)->whereIn('status', ['active', 'pending', 'suspended'])->exists()) {
            return [];
        }
        $a = $this->access->assignment($employmentId);
        $rules = DB::table('course_assignment_rules as r')->join('courses as c', 'c.id', '=', 'r.course_id')
            ->where('r.is_active', true)->whereNull('r.deleted_at')->where('c.status', 'published')->whereNull('c.deleted_at')
            ->get(['r.*']);
        $created = [];
        foreach ($rules as $r) {
            $match = match ((string) $r->target_kind) {
                'all' => true,
                'new_hires' => $isNewHire,
                'org_unit' => $a['org_unit_id'] !== null && in_array($a['org_unit_id'], $this->unitTree((string) $r->org_unit_id), true),
                'job_profile' => $a['job_profile_id'] !== null && $a['job_profile_id'] === $r->job_profile_id,
                'site' => $a['site_id'] !== null && $a['site_id'] === $r->site_id,
                'legal_entity' => $a['legal_entity_id'] !== null && $a['legal_entity_id'] === $r->legal_entity_id,
                'team' => $a['manager_employment_id'] !== null && $a['manager_employment_id'] === $r->employment_id,
                default => false,
            };
            if (! $match) {
                continue;
            }
            $due = $r->due_days === null ? null : LocalDate::today()->addDays((int) $r->due_days)->toDateString();
            $id = DB::transaction(fn (): ?string => $this->enroll((string) $r->course_id, $employmentId, $due, (bool) $r->is_mandatory, $isNewHire ? 'onboarding' : 'assigned', null, (string) $r->id));
            if ($id !== null) {
                $created[] = $id;
            }
        }

        return $created;
    }

    /**
     * Población de una asignación o regla: relaciones laborales vigentes.
     *
     * @param  array<string, mixed>  $input
     * @return list<string>
     */
    public function population(array $input): array
    {
        $date = LocalDate::string();
        $q = DB::table('employments as e')
            ->leftJoin('employment_assignments as a', function ($j) use ($date): void {
                $j->on('a.employment_id', '=', 'e.id')->where('a.valid_from', '<=', $date)
                    ->where(fn ($w) => $w->whereNull('a.valid_to')->orWhere('a.valid_to', '>=', $date));
            })
            ->leftJoin('positions as p', 'p.id', '=', 'a.position_id')
            ->whereIn('e.status', ['active', 'suspended'])->whereNull('e.deleted_at');
        match ((string) ($input['target_kind'] ?? '')) {
            'individual' => $q->whereIn('e.id', array_values(array_filter(array_merge((array) ($input['employment_ids'] ?? []), [$input['employment_id'] ?? null])))),
            'team' => $q->where('a.manager_employment_id', (string) ($input['employment_id'] ?? '')),
            'org_unit' => $q->whereIn('a.org_unit_id', $this->unitTree((string) ($input['org_unit_id'] ?? ''))),
            'job_profile' => $q->where(fn ($w) => $w->where('a.job_profile_id', (string) ($input['job_profile_id'] ?? ''))->orWhere('p.job_profile_id', (string) ($input['job_profile_id'] ?? ''))),
            'site' => $q->where('a.site_id', (string) ($input['site_id'] ?? '')),
            'legal_entity' => $q->where('e.legal_entity_id', (string) ($input['legal_entity_id'] ?? '')),
            'all' => $q,
            default => $q->whereRaw('false'),
        };

        return array_values(array_unique($q->pluck('e.id')->map(fn ($v): string => (string) $v)->all()));
    }

    /**
     * Unidad con todas sus subunidades.
     *
     * @return list<string>
     */
    public function unitTree(string $unitId): array
    {
        if (! Str::isUuid($unitId)) {
            return [];
        }
        $rows = DB::select('WITH RECURSIVE t AS (SELECT id FROM org_units WHERE id = ?::uuid UNION SELECT u.id FROM org_units u JOIN t ON u.parent_id = t.id) SELECT id FROM t', [$unitId]);

        return array_values(array_map(fn ($r): string => (string) $r->id, $rows));
    }

    public function start(string $id): void
    {
        $e = $this->row($id);
        if ($e->status === 'overdue') {
            return;
        }
        $course = DB::table('courses')->where('id', $e->course_id)->first();
        if ($course === null || $course->status !== 'published') {
            throw new AyniException('course_not_published', 422, (string) trans('learning.enrollments.not_published'));
        }
        $to = $this->machine->getNextState((string) $e->status, EnrollmentStateMachine::START);
        DB::transaction(function () use ($e, $to, $course): void {
            DB::table('enrollments')->where('id', $e->id)->update(['status' => $to, 'started_at' => now(), 'course_version' => (int) $course->content_version, 'updated_at' => now()]);
            $this->outbox->record(DomainEventTypes::ENROLLMENT_STARTED, 'enrollment', (string) $e->id, ['enrollment_id' => (string) $e->id, 'course_id' => (string) $e->course_id, 'employment_id' => (string) $e->employment_id]);
        });
    }

    /**
     * LMS-2 · Guarda el avance de una lección (posición para retomar) y completa el curso si corresponde.
     *
     * @param  array{seconds_spent?: int|null, position_seconds?: int|null, completed?: bool|null}  $input
     */
    public function progress(string $id, string $lessonId, array $input, ?string $userId): void
    {
        $e = $this->row($id);
        $this->assertWorkable($e);
        $lesson = $this->lesson((string) $e->course_id, $lessonId);
        if ($e->status === 'not_started') {
            $this->start($id);
        }
        DB::transaction(function () use ($e, $lesson, $input): void {
            $p = DB::table('lesson_progress')->where('enrollment_id', $e->id)->where('course_lesson_id', $lesson->id)->first();
            $completed = (bool) ($input['completed'] ?? false) || ($p !== null && $p->status === 'completed');
            $values = [
                'status' => $completed ? 'completed' : 'in_progress',
                'seconds_spent' => (int) ($p->seconds_spent ?? 0) + max(0, (int) ($input['seconds_spent'] ?? 0)),
                'position_seconds' => $input['position_seconds'] ?? ($p->position_seconds ?? null),
                'last_accessed_at' => now(), 'updated_at' => now(),
                'completed_at' => $completed ? ($p->completed_at ?? now()) : null,
            ];
            if ($p === null) {
                DB::table('lesson_progress')->insert($values + ['tenant_id' => TenancyScope::requireTenant(), 'enrollment_id' => $e->id, 'course_lesson_id' => $lesson->id]);
            } else {
                DB::table('lesson_progress')->where('id', $p->id)->update($values);
            }
            DB::table('enrollments')->where('id', $e->id)->update(['last_course_lesson_id' => $lesson->id, 'progress_pct' => $this->progressPct((string) $e->id, (string) $e->course_id), 'updated_at' => now()]);
        });
        $this->completeIfDone($id, $userId);
    }

    /**
     * LMS-2 · Contenido de la lección para quien está inscrito: los archivos salen por URL firmada de corta vida
     * (transmisión protegida, sin enlace público).
     *
     * @return array<string, mixed>
     */
    public function content(string $id, string $lessonId, ?string $userId): array
    {
        $e = $this->row($id);
        if ($e->status === 'cancelled') {
            throw new AyniException('invalid_transition', 409, (string) trans('learning.enrollments.cancelled'));
        }
        $lesson = $this->lesson((string) $e->course_id, $lessonId);
        $base = ['lesson_id' => (string) $lesson->id, 'kind' => (string) $lesson->kind, 'title' => (string) $lesson->title];
        $progress = DB::table('lesson_progress')->where('enrollment_id', $e->id)->where('course_lesson_id', $lesson->id)->first();
        $base['position_seconds'] = $progress?->position_seconds === null ? null : (int) $progress->position_seconds;

        return match ((string) $lesson->kind) {
            'text' => $base + ['content' => $lesson->content],
            'link' => $base + ['url' => $lesson->external_url],
            default => $base + [
                'url' => $lesson->stored_file_id === null ? null : $this->files->getSignedUrl((string) $lesson->stored_file_id, null, $userId, 300),
                'expires_at' => now()->addSeconds(300)->toIso8601String(),
            ],
        };
    }

    /**
     * LMS-3 · Abre un intento (o devuelve el abierto) con las preguntas sin las respuestas correctas, en orden aleatorio
     * si la evaluación lo pide. Sin intentos disponibles o ya aprobada: 409.
     *
     * @return array<string, mixed>
     */
    public function startAttempt(string $id): array
    {
        $e = $this->row($id);
        $this->assertWorkable($e);
        $a = DB::table('course_assessments')->where('course_id', $e->course_id)->first();
        if ($a === null) {
            throw new AyniException('validation_failed', 422, (string) trans('learning.assessments.none'));
        }
        if ($e->status === 'not_started') {
            $this->start($id);
        }
        $open = DB::table('assessment_attempts')->where('enrollment_id', $e->id)->where('course_assessment_id', $a->id)->whereNull('submitted_at')->first();
        if ($open === null) {
            $this->assertAttemptsLeft($e, $a);
            $questions = DB::table('assessment_questions')->where('course_assessment_id', $a->id)->orderBy('sort_order')->pluck('id')->map(fn ($v): string => (string) $v)->all();
            if ((bool) $a->shuffle) {
                shuffle($questions);
            }
            $number = (int) DB::table('assessment_attempts')->where('enrollment_id', $e->id)->where('course_assessment_id', $a->id)->max('attempt_number') + 1;
            $attemptId = (string) DB::table('assessment_attempts')->insertGetId([
                'tenant_id' => TenancyScope::requireTenant(), 'enrollment_id' => $e->id, 'course_assessment_id' => $a->id,
                'attempt_number' => $number, 'answers' => json_encode(['order' => $questions]), 'started_at' => now(),
            ]);
            $open = DB::table('assessment_attempts')->where('id', $attemptId)->first();
            abort_unless($open !== null, 404);
        }
        $order = (array) (json_decode((string) $open->answers, true)['order'] ?? []);
        $byId = DB::table('assessment_questions')->where('course_assessment_id', $a->id)->get()->keyBy(fn ($q): string => (string) $q->id);
        $questions = [];
        foreach ($order as $qid) {
            $q = $byId[(string) $qid] ?? null;
            if ($q !== null) {
                $questions[] = ['id' => (string) $q->id, 'text' => (string) $q->text, 'kind' => (string) $q->kind,
                    'options' => $q->options === null ? null : json_decode((string) $q->options, true), 'points' => (string) $q->points];
            }
        }

        return [
            'id' => (string) $open->id, 'enrollment_id' => (string) $e->id, 'attempt_number' => (int) $open->attempt_number,
            'started_at' => CarbonImmutable::parse($open->started_at)->toIso8601String(),
            'time_limit_minutes' => $a->time_limit_minutes === null ? null : (int) $a->time_limit_minutes,
            'max_attempts' => $a->max_attempts === null ? null : (int) $a->max_attempts, 'questions' => $questions,
        ];
    }

    /**
     * LMS-3 · RN-LMS-01 · Califica el intento en el servidor. Aprobado completa el curso si las lecciones están vistas;
     * sin aprobar y sin intentos restantes, la inscripción queda «failed».
     *
     * @param  array<string, mixed>  $answers
     * @return array<string, mixed>
     */
    public function submitAttempt(string $id, string $attemptId, array $answers, ?string $userId): array
    {
        $e = $this->row($id);
        abort_unless(Str::isUuid($attemptId), 404);
        $attempt = DB::table('assessment_attempts')->where('id', $attemptId)->where('enrollment_id', $e->id)->first();
        abort_unless($attempt !== null, 404);
        if ($attempt->submitted_at !== null) {
            throw new AyniException('attempt_submitted', 409, (string) trans('learning.assessments.already_submitted'));
        }
        $a = DB::table('course_assessments')->where('id', $attempt->course_assessment_id)->first();
        abort_unless($a !== null, 404);
        $course = DB::table('courses')->where('id', $e->course_id)->first();
        $questions = DB::table('assessment_questions')->where('course_assessment_id', $a->id)->orderBy('sort_order')->get();
        $grade = AssessmentGrader::grade(array_values($questions->map(fn ($q): array => [
            'id' => (string) $q->id, 'kind' => (string) $q->kind, 'points' => (string) $q->points,
            'correct_answer' => $q->correct_answer === null ? null : json_decode((string) $q->correct_answer, true),
        ])->all()), $answers);
        $late = $a->time_limit_minutes !== null && CarbonImmutable::parse($attempt->started_at)->addMinutes((int) $a->time_limit_minutes + 1)->isPast();
        $score = $late ? '0.00' : $grade['score'];
        $passing = $a->passing_score ?? $course?->passing_score;
        $passed = ! $late && AssessmentGrader::passes($score, $passing === null ? null : (string) $passing);
        $stored = (array) json_decode((string) $attempt->answers, true);
        DB::transaction(function () use ($attempt, $stored, $answers, $grade, $score, $passed, $e, $a): void {
            DB::table('assessment_attempts')->where('id', $attempt->id)->update([
                'answers' => json_encode($stored + ['answers' => $answers, 'results' => $grade['results']]),
                'score' => $score, 'passed' => $passed, 'submitted_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('enrollments')->where('id', $e->id)->update(['score' => $this->bestScore((string) $e->id), 'progress_pct' => $this->progressPct((string) $e->id, (string) $e->course_id), 'updated_at' => now()]);
            if (! $passed && $a->max_attempts !== null && $this->attemptsUsed($e, (string) $a->id) >= (int) $a->max_attempts) {
                $fresh = $this->row((string) $e->id);
                $to = $this->machine->getNextState((string) $fresh->status, EnrollmentStateMachine::FAIL);
                DB::table('enrollments')->where('id', $e->id)->update(['status' => $to, 'updated_at' => now()]);
            }
        });
        $this->completeIfDone($id, $userId);
        $feedback = null;
        if ((bool) $a->show_feedback) {
            $feedback = $questions->map(fn ($q): array => ['question_id' => (string) $q->id, 'correct' => $grade['results'][(string) $q->id] ?? null, 'explanation' => $q->explanation])->values()->all();
        }
        $fresh = $this->row($id);

        return [
            'attempt_id' => $attemptId, 'score' => $score, 'passed' => $passed, 'late' => $late,
            'passing_score' => $passing === null ? null : (string) $passing,
            'attempts_left' => $a->max_attempts === null ? null : max(0, (int) $a->max_attempts - $this->attemptsUsed($fresh, (string) $a->id)),
            'enrollment_status' => (string) $fresh->status, 'feedback' => $feedback,
        ];
    }

    /**
     * Completa la inscripción si cumplió los requisitos: lecciones obligatorias vistas y evaluación aprobada.
     */
    public function completeIfDone(string $id, ?string $userId): bool
    {
        $e = $this->row($id);
        if (! in_array($e->status, ['in_progress', 'overdue'], true)) {
            return false;
        }
        $required = DB::table('course_lessons')->where('course_id', $e->course_id)->whereNull('deleted_at')->where('is_required', true)->pluck('id')->map(fn ($v): string => (string) $v)->all();
        $seen = DB::table('lesson_progress')->where('enrollment_id', $e->id)->where('status', 'completed')->pluck('course_lesson_id')->map(fn ($v): string => (string) $v)->all();
        if (array_diff($required, $seen) !== []) {
            return false;
        }
        $a = DB::table('course_assessments')->where('course_id', $e->course_id)->first();
        if ($a !== null && ! DB::table('assessment_attempts')->where('enrollment_id', $e->id)->where('course_assessment_id', $a->id)->where('passed', true)->exists()) {
            return false;
        }
        $this->complete($id, $userId);

        return true;
    }

    /**
     * Completa (sistema): por requisitos cumplidos o por asistencia a una sesión. Emite el certificado y registra el
     * nivel de competencia que el curso acredita.
     */
    public function complete(string $id, ?string $userId, ?string $hours = null): void
    {
        $e = $this->row($id);
        $late = $e->status === 'overdue' || ($e->due_on !== null && (string) $e->due_on < LocalDate::string());
        if ($e->status === 'not_started') {
            $this->start($id);
            $e = $this->row($id);
        }
        $to = $this->machine->getNextState((string) $e->status, EnrollmentStateMachine::COMPLETE);
        $course = DB::table('courses')->where('id', $e->course_id)->first();
        abort_unless($course !== null, 404);
        DB::transaction(function () use ($e, $to, $late, $course, $userId): void {
            DB::table('enrollments')->where('id', $e->id)->update(['status' => $to, 'completed_at' => now(), 'completed_late' => $late, 'progress_pct' => 100,
                'course_version' => $e->course_version ?? (int) $course->content_version, 'updated_at' => now()]);
            $this->outbox->record(DomainEventTypes::COURSE_COMPLETED, 'enrollment', (string) $e->id, ['enrollment_id' => (string) $e->id, 'course_id' => (string) $e->course_id,
                'employment_id' => (string) $e->employment_id, 'compliance_tag' => (string) $course->compliance_tag, 'completed_late' => $late]);
            $this->certificates->issueFor((string) $e->id, $userId);
            if ($course->competency_id !== null && $course->competency_level !== null) {
                $this->competencies->record((string) $e->employment_id, (string) $course->competency_id, (string) $course->competency_level, 'course',
                    LocalDate::string(), $userId, null, (string) trans('learning.enrollments.competency_comment', ['course' => $course->title]));
            }
        });
        $this->audit->record('learning.enrollment.completed', 'enrollment', (string) $e->id, ['status' => $e->status], ['status' => $to, 'completed_late' => $late, 'hours' => $hours]);
    }

    public function cancel(string $id, string $reason): void
    {
        $e = $this->row($id);
        $to = $this->machine->getNextState((string) $e->status, EnrollmentStateMachine::CANCEL);
        DB::transaction(function () use ($e, $to, $reason): void {
            DB::table('enrollments')->where('id', $e->id)->update(['status' => $to, 'cancelled_reason' => $reason, 'updated_at' => now()]);
            $this->outbox->record(DomainEventTypes::ENROLLMENT_CANCELLED, 'enrollment', (string) $e->id, ['enrollment_id' => (string) $e->id, 'course_id' => (string) $e->course_id, 'employment_id' => (string) $e->employment_id]);
        });
        $this->audit->record('learning.enrollment.cancelled', 'enrollment', (string) $e->id, ['status' => $e->status], ['status' => $to], $reason);
    }

    /** learning.enrollments.reset · Da nuevos intentos a quien agotó los suyos sin aprobar. */
    public function reset(string $id, ?string $reason): void
    {
        $e = $this->row($id);
        $to = $this->machine->getNextState((string) $e->status, EnrollmentStateMachine::RESET);
        DB::table('enrollments')->where('id', $e->id)->update(['status' => $to, 'started_at' => now(), 'updated_at' => now()]);
        $this->audit->record('learning.enrollment.reset', 'enrollment', (string) $e->id, ['status' => $e->status], ['status' => $to], $reason);
    }

    /** RN-LMS-07 · Al cesar, las inscripciones pendientes se cancelan; los certificados se conservan. */
    public function cancelForTermination(string $employmentId): int
    {
        $ids = DB::table('enrollments')->where('employment_id', $employmentId)->whereIn('status', array_merge(EnrollmentStateMachine::OPEN, ['failed']))->pluck('id');
        foreach ($ids as $id) {
            $this->cancel((string) $id, (string) trans('learning.enrollments.terminated'));
        }

        return $ids->count();
    }

    /**
     * RN-LMS-02 · Vence las inscripciones con fecha límite superada y avisa al colaborador, a su jefe y a quien asignó;
     * recuerda las que vencen dentro del aviso (aprendizaje.aviso_vencimiento_dias).
     *
     * @return array{overdue: int, reminded: int}
     */
    public function sweepDueDates(): array
    {
        $today = LocalDate::string();
        $overdue = 0;
        foreach (DB::table('enrollments')->whereIn('status', ['not_started', 'in_progress'])->whereNotNull('due_on')->where('due_on', '<', $today)->get() as $e) {
            $to = $this->machine->getNextState((string) $e->status, EnrollmentStateMachine::EXPIRE);
            DB::transaction(function () use ($e, $to): void {
                DB::table('enrollments')->where('id', $e->id)->update(['status' => $to, 'overdue_notified_at' => now(), 'updated_at' => now()]);
                $this->outbox->record(DomainEventTypes::COURSE_EXPIRED, 'enrollment', (string) $e->id, ['enrollment_id' => (string) $e->id, 'course_id' => (string) $e->course_id,
                    'employment_id' => (string) $e->employment_id, 'due_on' => (string) $e->due_on]);
                $users = array_values(array_unique(array_filter([$this->access->userOf((string) $e->employment_id), $this->access->managerUserOf((string) $e->employment_id),
                    $e->assigned_by_user_id === null ? null : (string) $e->assigned_by_user_id])));
                if ($users !== []) {
                    $this->notifier->notify('learning.course_overdue', $users, ['course' => (string) DB::table('courses')->where('id', $e->course_id)->value('title'),
                        'employee' => (string) $this->access->personName((string) $e->employment_id), 'due_on' => (string) $e->due_on], 'enrollment', (string) $e->id);
                }
            });
            $overdue++;
        }
        $days = (int) ($this->parameters->value('aprendizaje.aviso_vencimiento_dias') ?? 7);
        $reminded = $this->remind(DB::table('enrollments')->whereIn('status', ['not_started', 'in_progress'])->where('due_on', LocalDate::today()->addDays($days)->toDateString())->pluck('id')->map(fn ($v): string => (string) $v)->all());

        return ['overdue' => $overdue, 'reminded' => $reminded];
    }

    /**
     * @param  array<int, string>  $ids
     */
    public function remind(array $ids): int
    {
        $sent = 0;
        foreach ($ids as $id) {
            $e = DB::table('enrollments as e')->join('courses as c', 'c.id', '=', 'e.course_id')->where('e.id', $id)->first(['e.employment_id', 'e.due_on', 'c.title']);
            $user = $e === null ? null : $this->access->userOf((string) $e->employment_id);
            if ($e !== null && $user !== null) {
                $sent += $this->notifier->notify('learning.course_due_soon', [$user], ['course' => (string) $e->title, 'due_on' => $e->due_on === null ? '—' : (string) $e->due_on], 'enrollment', $id) > 0 ? 1 : 0;
            }
        }

        return $sent;
    }

    /**
     * @return array<string, mixed>
     */
    public function view(string $id): array
    {
        $e = DB::table('enrollments as e')->join('courses as c', 'c.id', '=', 'e.course_id')
            ->join('employments as em', 'em.id', '=', 'e.employment_id')->join('people as p', 'p.id', '=', 'em.person_id')
            ->where('e.id', $id)->first(['e.*', 'c.title as course_title', 'c.code as course_code', 'em.employee_code', 'p.first_names', 'p.paternal_surname']);
        abort_unless($e !== null, 404);
        $unit = $this->access->assignment((string) $e->employment_id)['org_unit_id'];

        return [
            'id' => (string) $e->id, 'course_id' => (string) $e->course_id, 'course_title' => (string) $e->course_title, 'course_code' => (string) $e->course_code,
            'employment_id' => (string) $e->employment_id, 'person_name' => trim($e->first_names.' '.$e->paternal_surname), 'employee_code' => $e->employee_code,
            'org_unit_id' => $unit, 'org_unit_name' => $unit === null ? null : DB::table('org_units')->where('id', $unit)->value('name'),
            'source' => (string) $e->source, 'is_mandatory' => (bool) $e->is_mandatory, 'status' => (string) $e->status, 'progress_pct' => (int) $e->progress_pct,
            'due_on' => $e->due_on === null ? null : (string) $e->due_on,
            'started_at' => $e->started_at === null ? null : CarbonImmutable::parse($e->started_at)->toIso8601String(),
            'completed_at' => $e->completed_at === null ? null : CarbonImmutable::parse($e->completed_at)->toIso8601String(),
            'completed_late' => (bool) $e->completed_late, 'score' => $e->score === null ? null : (string) $e->score,
            'expires_on' => $e->expires_on === null ? null : (string) $e->expires_on, 'course_version' => $e->course_version === null ? null : (int) $e->course_version,
            'cancelled_reason' => $e->cancelled_reason, 'certificate_id' => DB::table('certificates')->where('enrollment_id', $e->id)->value('id'),
            'allowed_actions' => in_array('reset', $this->machine->allowedActions((string) $e->status), true) ? ['reset'] : [],
            'created_at' => CarbonImmutable::parse($e->created_at)->toIso8601String(), 'updated_at' => CarbonImmutable::parse($e->updated_at)->toIso8601String(),
        ];
    }

    /**
     * LMS-2 · Detalle para quien cursa: lecciones con su avance (para retomar donde quedó) y evaluación.
     *
     * @return array<string, mixed>
     */
    public function detail(string $id): array
    {
        $e = $this->row($id);
        $course = DB::table('courses')->where('id', $e->course_id)->first();
        abort_unless($course !== null, 404);
        $progress = DB::table('lesson_progress')->where('enrollment_id', $e->id)->get()->keyBy(fn ($p): string => (string) $p->course_lesson_id);
        $lessons = DB::table('course_lessons')->where('course_id', $e->course_id)->whereNull('deleted_at')->orderBy('sort_order')->get()
            ->map(function ($l) use ($progress): array {
                $p = $progress[(string) $l->id] ?? null;

                return ['id' => (string) $l->id, 'title' => (string) $l->title, 'kind' => (string) $l->kind, 'duration_minutes' => $l->duration_minutes === null ? null : (int) $l->duration_minutes,
                    'is_required' => (bool) $l->is_required, 'status' => $p === null ? 'not_started' : (string) $p->status,
                    'position_seconds' => $p?->position_seconds === null ? null : (int) $p->position_seconds];
            })->values()->all();
        $a = DB::table('course_assessments')->where('course_id', $e->course_id)->first();
        $assessment = null;
        if ($a !== null) {
            $attempts = DB::table('assessment_attempts')->where('enrollment_id', $e->id)->where('course_assessment_id', $a->id)->orderBy('attempt_number')->get();
            $assessment = [
                'id' => (string) $a->id, 'title' => (string) $a->title, 'passing_score' => ($a->passing_score ?? $course->passing_score) === null ? null : (string) ($a->passing_score ?? $course->passing_score),
                'max_attempts' => $a->max_attempts === null ? null : (int) $a->max_attempts, 'time_limit_minutes' => $a->time_limit_minutes === null ? null : (int) $a->time_limit_minutes,
                'question_count' => DB::table('assessment_questions')->where('course_assessment_id', $a->id)->count(),
                'attempts_used' => $this->attemptsUsed($e, (string) $a->id),
                'passed' => $attempts->contains(fn ($t): bool => (bool) $t->passed),
                'open_attempt_id' => $attempts->first(fn ($t): bool => $t->submitted_at === null)?->id,
                'attempts' => $attempts->filter(fn ($t): bool => $t->submitted_at !== null)->map(fn ($t): array => ['attempt_number' => (int) $t->attempt_number,
                    'score' => $t->score === null ? null : (string) $t->score, 'passed' => (bool) $t->passed,
                    'submitted_at' => CarbonImmutable::parse($t->submitted_at)->toIso8601String()])->values()->all(),
            ];
        }
        $actions = [];
        if ($e->status === 'not_started') {
            $actions[] = 'start';
        }

        return $this->view($id) + [
            'course' => ['title' => (string) $course->title, 'description' => $course->description, 'modality' => (string) $course->modality,
                'duration_minutes' => $course->duration_minutes === null ? null : (int) $course->duration_minutes, 'content_version' => (int) $course->content_version],
            'last_course_lesson_id' => $e->last_course_lesson_id, 'lessons' => $lessons, 'assessment' => $assessment, 'my_actions' => $actions,
        ];
    }

    public function row(string $id): \stdClass
    {
        abort_unless(Str::isUuid($id), 404);
        $e = DB::table('enrollments')->where('id', $id)->first();
        abort_unless($e !== null, 404);

        return $e;
    }

    private function lesson(string $courseId, string $lessonId): \stdClass
    {
        abort_unless(Str::isUuid($lessonId), 404);
        $l = DB::table('course_lessons')->where('id', $lessonId)->where('course_id', $courseId)->whereNull('deleted_at')->first();
        abort_unless($l !== null, 404);

        return $l;
    }

    private function assertWorkable(\stdClass $e): void
    {
        if (! in_array($e->status, EnrollmentStateMachine::OPEN, true)) {
            throw new AyniException('invalid_transition', 409, (string) trans('learning.enrollments.not_open', ['status' => $e->status]));
        }
    }

    private function assertAttemptsLeft(\stdClass $e, \stdClass $a): void
    {
        if (DB::table('assessment_attempts')->where('enrollment_id', $e->id)->where('course_assessment_id', $a->id)->where('passed', true)->exists()) {
            throw new AyniException('assessment_passed', 409, (string) trans('learning.assessments.already_passed'));
        }
        if ($a->max_attempts !== null && $this->attemptsUsed($e, (string) $a->id) >= (int) $a->max_attempts) {
            throw new AyniException('no_attempts_left', 409, (string) trans('learning.assessments.no_attempts'));
        }
    }

    /** Intentos rendidos desde el último inicio o reinicio de la inscripción. */
    private function attemptsUsed(\stdClass $e, string $assessmentId): int
    {
        return DB::table('assessment_attempts')->where('enrollment_id', $e->id)->where('course_assessment_id', $assessmentId)->whereNotNull('submitted_at')
            ->when($e->started_at !== null, fn ($q) => $q->where('started_at', '>=', $e->started_at))->count();
    }

    private function bestScore(string $enrollmentId): ?string
    {
        $best = DB::table('assessment_attempts')->where('enrollment_id', $enrollmentId)->whereNotNull('submitted_at')->max('score');

        return $best === null ? null : (string) $best;
    }

    private function progressPct(string $enrollmentId, string $courseId): int
    {
        $required = DB::table('course_lessons')->where('course_id', $courseId)->whereNull('deleted_at')->where('is_required', true)->pluck('id');
        $done = DB::table('lesson_progress')->where('enrollment_id', $enrollmentId)->where('status', 'completed')->whereIn('course_lesson_id', $required)->count();
        $steps = $required->count();
        $a = DB::table('course_assessments')->where('course_id', $courseId)->value('id');
        if ($a !== null) {
            $steps++;
            $done += DB::table('assessment_attempts')->where('enrollment_id', $enrollmentId)->where('course_assessment_id', $a)->where('passed', true)->exists() ? 1 : 0;
        }

        return $steps === 0 ? 0 : intdiv($done * 100, $steps);
    }
}
