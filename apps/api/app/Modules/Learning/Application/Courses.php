<?php

namespace App\Modules\Learning\Application;

use App\Modules\Learning\Domain\CourseStateMachine;
use App\Shared\Audit\AuditLogger;
use App\Shared\Exceptions\AyniException;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\OutboxService;
use App\Shared\Tenancy\TenancyScope;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * LMS-1 · LMS-2 · LMS-3 · Catálogo de cursos: categorías, proveedores, cursos con lecciones ordenadas y su evaluación.
 *
 * - Un curso no publicado no es visible para los colaboradores ni se asigna (CourseStateMachine).
 * - Cambiar lecciones o la evaluación de un curso publicado sube su versión de contenido: quien ya lo completó conserva
 *   la versión cursada (RN-LMS-05).
 * - La evaluación no se reemplaza si ya hay intentos rendidos (409): se crea otro curso o se archiva.
 */
final class Courses
{
    public const LESSON_KINDS = ['video', 'pdf', 'text', 'scorm', 'link'];

    public function __construct(
        private readonly CourseStateMachine $machine,
        private readonly AuditLogger $audit,
        private readonly OutboxService $outbox,
    ) {}

    /**
     * @param  array<string, mixed>  $input
     */
    public function create(array $input): string
    {
        $this->assertCodeFree((string) $input['code'], null);
        $this->assertReferences($input);
        $id = (string) DB::table('courses')->insertGetId($this->columns($input) + [
            'tenant_id' => TenancyScope::requireTenant(), 'status' => 'draft', 'content_version' => 1,
        ]);
        $this->audit->record('learning.course.created', 'course', $id, null, $this->view($id));

        return $id;
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function update(string $id, array $input): void
    {
        $course = $this->row($id);
        if ($course->status === 'archived') {
            throw new AyniException('invalid_transition', 409, (string) trans('learning.courses.archived'));
        }
        if (isset($input['code'])) {
            $this->assertCodeFree((string) $input['code'], $id);
        }
        $this->assertReferences($input);
        $before = $this->view($id);
        DB::table('courses')->where('id', $id)->update($this->columns($input) + ['updated_at' => now()]);
        $this->audit->record('learning.course.updated', 'course', $id, $before, $this->view($id));
    }

    public function transition(string $id, string $action): void
    {
        $course = $this->row($id);
        $to = $this->machine->getNextState((string) $course->status, $action);
        if ($action === CourseStateMachine::PUBLISH && ! DB::table('course_lessons')->where('course_id', $id)->whereNull('deleted_at')->exists()) {
            throw new AyniException('validation_failed', 422, (string) trans('learning.courses.no_lessons'));
        }
        if ($action === CourseStateMachine::PUBLISH && DB::table('course_lessons')->where('course_id', $id)->whereNull('deleted_at')
            ->whereIn('kind', ['video', 'pdf', 'scorm'])->whereNull('stored_file_id')->exists()) {
            throw new AyniException('validation_failed', 422, (string) trans('learning.courses.lesson_without_file'));
        }
        DB::transaction(function () use ($id, $course, $to, $action): void {
            DB::table('courses')->where('id', $id)->update(['status' => $to, 'updated_at' => now()]
                + ($action === CourseStateMachine::PUBLISH ? ['published_at' => now()] : []));
            $this->audit->record('learning.course.'.$action, 'course', $id, ['status' => $course->status], ['status' => $to]);
            if ($action === CourseStateMachine::PUBLISH) {
                $this->outbox->record(DomainEventTypes::COURSE_PUBLISHED, 'course', $id, ['course_id' => $id, 'content_version' => (int) $course->content_version]);
            }
        });
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function addLesson(string $courseId, array $input): string
    {
        $course = $this->editable($courseId);
        $this->assertLesson($input, true, $course->status === 'draft');
        $order = (int) DB::table('course_lessons')->where('course_id', $courseId)->whereNull('deleted_at')->max('sort_order') + 1;
        $id = (string) DB::table('course_lessons')->insertGetId($this->lessonColumns($input) + [
            'tenant_id' => TenancyScope::requireTenant(), 'course_id' => $courseId, 'sort_order' => $order,
        ]);
        $this->bumpVersion($course);
        $this->audit->record('learning.lesson.created', 'course_lesson', $id, null, $this->lessonView($id));

        return $id;
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function updateLesson(string $courseId, string $lessonId, array $input): void
    {
        $course = $this->editable($courseId);
        $this->lessonRow($courseId, $lessonId);
        $this->assertLesson($input, false, $course->status === 'draft');
        $before = $this->lessonView($lessonId);
        DB::table('course_lessons')->where('id', $lessonId)->update($this->lessonColumns($input) + ['updated_at' => now()]);
        $this->bumpVersion($course);
        $this->audit->record('learning.lesson.updated', 'course_lesson', $lessonId, $before, $this->lessonView($lessonId));
    }

    public function removeLesson(string $courseId, string $lessonId): void
    {
        $course = $this->editable($courseId);
        $this->lessonRow($courseId, $lessonId);
        $before = $this->lessonView($lessonId);
        DB::table('course_lessons')->where('id', $lessonId)->update(['deleted_at' => now()]);
        $this->bumpVersion($course);
        $this->audit->record('learning.lesson.removed', 'course_lesson', $lessonId, $before, null);
    }

    /**
     * LMS-1 · Nuevo orden de las lecciones (como queda al arrastrarlas): deben venir todas las lecciones vigentes.
     *
     * @param  list<string>  $lessonIds
     */
    public function reorder(string $courseId, array $lessonIds): void
    {
        $course = $this->editable($courseId);
        $current = DB::table('course_lessons')->where('course_id', $courseId)->whereNull('deleted_at')->orderBy('sort_order')->pluck('id')->map(fn ($v): string => (string) $v)->all();
        $given = array_values(array_unique($lessonIds));
        $sortedGiven = $given;
        $sortedCurrent = $current;
        sort($sortedGiven);
        sort($sortedCurrent);
        if ($sortedGiven !== $sortedCurrent) {
            throw new AyniException('validation_failed', 422, (string) trans('learning.courses.reorder_mismatch'));
        }
        DB::transaction(function () use ($given): void {
            foreach ($given as $i => $id) {
                DB::table('course_lessons')->where('id', $id)->update(['sort_order' => $i + 1, 'updated_at' => now()]);
            }
        });
        if ($given !== $current) {
            $this->bumpVersion($course);
        }
        $this->audit->record('learning.lessons.reordered', 'course', $courseId, ['order' => $current], ['order' => $given]);
    }

    /**
     * LMS-3 · Define la evaluación del curso con su banco de preguntas (reemplaza la anterior si nadie la rindió).
     *
     * @param  array<string, mixed>  $input
     */
    public function defineAssessment(string $courseId, array $input): void
    {
        $course = $this->editable($courseId);
        $existing = DB::table('course_assessments')->where('course_id', $courseId)->first();
        if ($existing !== null && DB::table('assessment_attempts')->where('course_assessment_id', $existing->id)->exists()) {
            throw new AyniException('assessment_in_use', 409, (string) trans('learning.assessments.in_use'));
        }
        foreach ($input['questions'] as $i => $q) {
            $this->assertQuestion($q, $i);
        }
        $before = $existing === null ? null : $this->assessmentView($courseId, true);
        DB::transaction(function () use ($courseId, $input, $existing): void {
            $tenant = TenancyScope::requireTenant();
            if ($existing !== null) {
                DB::table('assessment_questions')->where('course_assessment_id', $existing->id)->delete();
                DB::table('course_assessments')->where('id', $existing->id)->delete();
            }
            $assessment = (string) DB::table('course_assessments')->insertGetId([
                'tenant_id' => $tenant, 'course_id' => $courseId, 'title' => (string) ($input['title'] ?? trans('learning.assessments.default_title')),
                'passing_score' => isset($input['passing_score']) ? (string) $input['passing_score'] : null,
                'max_attempts' => $input['max_attempts'] ?? null, 'time_limit_minutes' => $input['time_limit_minutes'] ?? null,
                'shuffle' => (bool) ($input['shuffle'] ?? false), 'show_feedback' => (bool) ($input['show_feedback'] ?? true),
            ]);
            foreach (array_values($input['questions']) as $i => $q) {
                DB::table('assessment_questions')->insert([
                    'tenant_id' => $tenant, 'course_assessment_id' => $assessment, 'text' => (string) $q['text'], 'kind' => (string) $q['kind'],
                    'options' => isset($q['options']) ? json_encode(array_values($q['options'])) : null,
                    'correct_answer' => array_key_exists('correct_answer', $q) ? json_encode($q['correct_answer']) : null,
                    'points' => (string) ($q['points'] ?? '1'), 'sort_order' => $i + 1, 'explanation' => $q['explanation'] ?? null,
                ]);
            }
        });
        $this->bumpVersion($course);
        $this->audit->record('learning.assessment.defined', 'course', $courseId, $before, $this->assessmentView($courseId, true));
    }

    /**
     * @return array<string, mixed>
     */
    public function view(string $id, bool $detail = false, bool $editor = false): array
    {
        $c = $this->row($id);
        $row = [
            'id' => (string) $c->id,
            'code' => (string) $c->code,
            'title' => (string) $c->title,
            'course_category_id' => $c->course_category_id,
            'category_name' => $c->course_category_id === null ? null : DB::table('course_categories')->where('id', $c->course_category_id)->value('name'),
            'description' => $c->description,
            'modality' => (string) $c->modality,
            'duration_minutes' => $c->duration_minutes === null ? null : (int) $c->duration_minutes,
            'is_mandatory' => (bool) $c->is_mandatory,
            'validity_months' => $c->validity_months === null ? null : (int) $c->validity_months,
            'training_provider_id' => $c->training_provider_id,
            'provider_name' => $c->training_provider_id === null ? null : DB::table('training_providers')->where('id', $c->training_provider_id)->value('name'),
            'passing_score' => $c->passing_score === null ? null : (string) $c->passing_score,
            'certificate_template_id' => $c->certificate_template_id,
            'compliance_tag' => (string) $c->compliance_tag,
            'competency_id' => $c->competency_id,
            'competency_level' => $c->competency_level === null ? null : (int) $c->competency_level,
            'content_version' => (int) $c->content_version,
            'status' => (string) $c->status,
            'published_at' => $c->published_at === null ? null : CarbonImmutable::parse($c->published_at)->toIso8601String(),
            'enrolled_count' => DB::table('enrollments')->where('course_id', $id)->where('status', '!=', 'cancelled')->count(),
            'allowed_actions' => $this->machine->allowedActions((string) $c->status),
            'created_at' => CarbonImmutable::parse($c->created_at)->toIso8601String(),
            'updated_at' => CarbonImmutable::parse($c->updated_at)->toIso8601String(),
        ];
        if ($detail) {
            $row['lessons'] = array_map(fn (string $l): array => $this->lessonView($l), $this->lessonIds($id));
            $row['assessment'] = $this->assessmentView($id, $editor);
        }

        return $row;
    }

    /**
     * @return list<string>
     */
    public function lessonIds(string $courseId): array
    {
        return array_values(DB::table('course_lessons')->where('course_id', $courseId)->whereNull('deleted_at')
            ->orderBy('sort_order')->orderBy('created_at')->pluck('id')->map(fn ($v): string => (string) $v)->all());
    }

    /**
     * @return array<string, mixed>
     */
    public function lessonView(string $id): array
    {
        $l = DB::table('course_lessons')->where('id', $id)->first();
        abort_unless($l !== null, 404);

        return [
            'id' => (string) $l->id, 'course_id' => (string) $l->course_id, 'title' => (string) $l->title, 'kind' => (string) $l->kind,
            'content' => $l->kind === 'text' ? $l->content : null, 'stored_file_id' => $l->stored_file_id, 'external_url' => $l->external_url,
            'duration_minutes' => $l->duration_minutes === null ? null : (int) $l->duration_minutes, 'sort_order' => (int) $l->sort_order,
            'is_required' => (bool) $l->is_required,
        ];
    }

    /**
     * Evaluación del curso. Las respuestas correctas solo viajan al editor del curso.
     *
     * @return array<string, mixed>|null
     */
    public function assessmentView(string $courseId, bool $editor): ?array
    {
        $a = DB::table('course_assessments')->where('course_id', $courseId)->first();
        if ($a === null) {
            return null;
        }
        $questions = DB::table('assessment_questions')->where('course_assessment_id', $a->id)->orderBy('sort_order')->get();

        return [
            'id' => (string) $a->id, 'title' => (string) $a->title, 'passing_score' => $a->passing_score === null ? null : (string) $a->passing_score,
            'max_attempts' => $a->max_attempts === null ? null : (int) $a->max_attempts, 'time_limit_minutes' => $a->time_limit_minutes === null ? null : (int) $a->time_limit_minutes,
            'shuffle' => (bool) $a->shuffle, 'show_feedback' => (bool) $a->show_feedback, 'question_count' => $questions->count(),
            'questions' => $editor ? $questions->map(fn ($q): array => [
                'id' => (string) $q->id, 'text' => (string) $q->text, 'kind' => (string) $q->kind,
                'options' => $q->options === null ? null : json_decode((string) $q->options, true),
                'correct_answer' => $q->correct_answer === null ? null : json_decode((string) $q->correct_answer, true),
                'points' => (string) $q->points, 'explanation' => $q->explanation,
            ])->values()->all() : null,
        ];
    }

    public function row(string $id): \stdClass
    {
        abort_unless(Str::isUuid($id), 404);
        $c = DB::table('courses')->where('id', $id)->whereNull('deleted_at')->first();
        abort_unless($c !== null, 404);

        return $c;
    }

    private function editable(string $courseId): \stdClass
    {
        $course = $this->row($courseId);
        if ($course->status === 'archived') {
            throw new AyniException('invalid_transition', 409, (string) trans('learning.courses.archived'));
        }

        return $course;
    }

    /** RN-LMS-05 · Cambiar el contenido de un curso publicado crea una nueva versión. */
    private function bumpVersion(\stdClass $course): void
    {
        if ($course->status === 'published') {
            DB::table('courses')->where('id', $course->id)->update(['content_version' => (int) $course->content_version + 1, 'updated_at' => now()]);
            $course->content_version = (int) $course->content_version + 1;
        }
    }

    private function lessonRow(string $courseId, string $lessonId): \stdClass
    {
        abort_unless(Str::isUuid($lessonId), 404);
        $l = DB::table('course_lessons')->where('id', $lessonId)->where('course_id', $courseId)->whereNull('deleted_at')->first();
        abort_unless($l !== null, 404);

        return $l;
    }

    private function assertCodeFree(string $code, ?string $except): void
    {
        if (DB::table('courses')->where('code', $code)->whereNull('deleted_at')->when($except !== null, fn ($q) => $q->where('id', '!=', $except))->exists()) {
            throw new AyniException('validation_failed', 422, (string) trans('learning.courses.code_taken'));
        }
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function assertReferences(array $input): void
    {
        foreach (['course_category_id' => 'course_categories', 'training_provider_id' => 'training_providers', 'certificate_template_id' => 'document_templates', 'competency_id' => 'competencies'] as $field => $table) {
            if (isset($input[$field]) && ! DB::table($table)->where('id', $input[$field])->exists()) {
                throw new AyniException('validation_failed', 422, (string) trans('learning.courses.unknown_reference', ['field' => $field]));
            }
        }
        if (isset($input['competency_id']) xor isset($input['competency_level'])) {
            throw new AyniException('validation_failed', 422, (string) trans('learning.courses.competency_pair'));
        }
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function assertLesson(array $input, bool $creating, bool $draft): void
    {
        $kind = $input['kind'] ?? null;
        if ($kind === null) {
            if ($creating) {
                throw new AyniException('validation_failed', 422, (string) trans('learning.lessons.kind_required'));
            }

            return;
        }
        $needs = match ($kind) {
            'video', 'pdf', 'scorm' => 'stored_file_id',
            'link' => 'external_url',
            default => 'content',
        };
        // En borrador, una lección de archivo puede crearse antes de subirlo; publicar exige el archivo.
        if (empty($input[$needs]) && ! ($draft && $needs === 'stored_file_id')) {
            throw new AyniException('validation_failed', 422, (string) trans('learning.lessons.content_required', ['field' => $needs]));
        }
        if (isset($input['stored_file_id']) && ! DB::table('stored_files')->where('id', $input['stored_file_id'])->exists()) {
            throw new AyniException('validation_failed', 422, (string) trans('learning.lessons.file_unknown'));
        }
    }

    /**
     * @param  array<string, mixed>  $q
     */
    private function assertQuestion(array $q, int|string $index): void
    {
        $kind = (string) ($q['kind'] ?? '');
        $options = array_map(fn ($o): string => is_array($o) ? (string) ($o['key'] ?? '') : (string) $o, (array) ($q['options'] ?? []));
        $correct = $q['correct_answer'] ?? null;
        $valid = match ($kind) {
            'single' => count($options) >= 2 && is_scalar($correct) && in_array((string) $correct, $options, true),
            'multiple' => count($options) >= 2 && is_array($correct) && $correct !== [] && array_diff(array_map('strval', $correct), $options) === [],
            'true_false' => is_bool($correct),
            'open' => true,
            default => false,
        };
        if (! $valid) {
            throw new AyniException('validation_failed', 422, (string) trans('learning.assessments.invalid_question', ['n' => (int) $index + 1]));
        }
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function columns(array $input): array
    {
        $out = [];
        foreach (['code', 'title', 'course_category_id', 'description', 'modality', 'duration_minutes', 'is_mandatory', 'validity_months',
            'training_provider_id', 'certificate_template_id', 'compliance_tag', 'competency_id', 'competency_level'] as $k) {
            if (array_key_exists($k, $input)) {
                $out[$k] = $input[$k];
            }
        }
        if (array_key_exists('passing_score', $input)) {
            $out['passing_score'] = $input['passing_score'] === null ? null : (string) $input['passing_score'];
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function lessonColumns(array $input): array
    {
        $out = [];
        foreach (['title', 'kind', 'content', 'stored_file_id', 'external_url', 'duration_minutes', 'is_required'] as $k) {
            if (array_key_exists($k, $input)) {
                $out[$k] = $input[$k];
            }
        }

        return $out;
    }
}
