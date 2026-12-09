<?php

namespace App\Modules\Learning\Http\Controllers;

use App\Modules\Learning\Application\Courses;
use App\Modules\Learning\Application\LearningAccess;
use App\Modules\Learning\Domain\CourseStateMachine;
use App\Shared\Audit\AuditLogger;
use App\Shared\Exceptions\AyniException;
use App\Shared\Files\FileService;
use App\Shared\Tenancy\TenancyScope;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/**
 * LMS-1 · LMS-2 · LMS-3 · Catálogo de cursos (esquema Course), categorías, proveedores, lecciones y evaluación.
 * Un curso no publicado solo lo ve quien puede editar cursos (learning.courses.update).
 */
final class CourseController
{
    public function __construct(
        private readonly Courses $courses,
        private readonly LearningAccess $access,
        private readonly AuditLogger $audit,
        private readonly FileService $files,
    ) {}

    public function categories(): JsonResponse
    {
        $rows = DB::table('course_categories')->whereNull('deleted_at')->orderBy('name')->get()->map(fn ($c): array => [
            'id' => (string) $c->id, 'code' => (string) $c->code, 'name' => (string) $c->name, 'parent_id' => $c->parent_id,
            'courses_count' => DB::table('courses')->where('course_category_id', $c->id)->whereNull('deleted_at')->count(),
            'created_at' => CarbonImmutable::parse($c->created_at)->toIso8601String(), 'updated_at' => CarbonImmutable::parse($c->updated_at)->toIso8601String(),
        ])->values()->all();

        return response()->json(['data' => $rows, 'meta' => ['total' => count($rows), 'page' => 1, 'per_page' => count($rows)]]);
    }

    public function storeCategory(Request $request): JsonResponse
    {
        $input = $request->validate(['code' => ['required', 'string', 'max:40'], 'name' => ['required', 'string', 'max:160'], 'parent_id' => ['sometimes', 'nullable', 'uuid']]);
        if (DB::table('course_categories')->where('code', $input['code'])->whereNull('deleted_at')->exists()) {
            throw new AyniException('validation_failed', 422, (string) trans('learning.courses.code_taken'));
        }
        if (isset($input['parent_id']) && ! DB::table('course_categories')->where('id', $input['parent_id'])->exists()) {
            throw new AyniException('validation_failed', 422, (string) trans('learning.courses.unknown_reference', ['field' => 'parent_id']));
        }
        $id = (string) DB::table('course_categories')->insertGetId($input + ['tenant_id' => TenancyScope::requireTenant()]);
        $this->audit->record('learning.course_category.created', 'course_category', $id, null, $input);
        $c = DB::table('course_categories')->where('id', $id)->first();
        abort_unless($c !== null, 404);

        return response()->json(['data' => ['id' => $id, 'code' => (string) $c->code, 'name' => (string) $c->name, 'parent_id' => $c->parent_id, 'courses_count' => 0,
            'created_at' => CarbonImmutable::parse($c->created_at)->toIso8601String(), 'updated_at' => CarbonImmutable::parse($c->updated_at)->toIso8601String()]], 201);
    }

    public function providers(): JsonResponse
    {
        $rows = DB::table('training_providers')->whereNull('deleted_at')->orderBy('name')->get()->map(fn ($p): array => [
            'id' => (string) $p->id, 'name' => (string) $p->name, 'tax_id' => $p->tax_id, 'contact' => $p->contact,
            'created_at' => CarbonImmutable::parse($p->created_at)->toIso8601String(), 'updated_at' => CarbonImmutable::parse($p->updated_at)->toIso8601String(),
        ])->values()->all();

        return response()->json(['data' => $rows, 'meta' => ['total' => count($rows), 'page' => 1, 'per_page' => count($rows)]]);
    }

    public function storeProvider(Request $request): JsonResponse
    {
        $input = $request->validate(['name' => ['required', 'string', 'max:200'], 'tax_id' => ['sometimes', 'nullable', 'string', 'max:20'], 'contact' => ['sometimes', 'nullable', 'string', 'max:300']]);
        $id = (string) DB::table('training_providers')->insertGetId($input + ['tenant_id' => TenancyScope::requireTenant()]);
        $this->audit->record('learning.training_provider.created', 'training_provider', $id, null, $input);
        $p = DB::table('training_providers')->where('id', $id)->first();
        abort_unless($p !== null, 404);

        return response()->json(['data' => ['id' => $id, 'name' => (string) $p->name, 'tax_id' => $p->tax_id, 'contact' => $p->contact,
            'created_at' => CarbonImmutable::parse($p->created_at)->toIso8601String(), 'updated_at' => CarbonImmutable::parse($p->updated_at)->toIso8601String()]], 201);
    }

    public function index(Request $request): JsonResponse
    {
        $input = $request->validate([
            'q' => ['sometimes', 'nullable', 'string', 'max:100'], 'filter' => ['sometimes', 'array'], 'filter.status' => ['sometimes', 'string', 'max:60'],
            'filter.category_id' => ['sometimes', 'uuid'], 'page' => ['sometimes', 'integer', 'min:1'], 'per_page' => ['sometimes', 'integer', 'min:1', 'max:200'],
        ]);
        $statuses = isset($input['filter']['status']) ? explode(',', (string) $input['filter']['status']) : [];
        if (array_diff($statuses, ['draft', 'published', 'archived']) !== []) {
            throw new AyniException('invalid_filter', 400);
        }
        $term = trim((string) ($input['q'] ?? ''));
        $q = DB::table('courses')->whereNull('deleted_at')
            ->when(! $this->editor($request), fn ($w) => $w->where('status', 'published'))
            ->when($statuses !== [], fn ($w) => $w->whereIn('status', $statuses))
            ->when(isset($input['filter']['category_id']), fn ($w) => $w->where('course_category_id', $input['filter']['category_id']))
            ->when($term !== '', fn ($w) => $w->where(fn ($x) => $x->where('title', 'ilike', '%'.$term.'%')->orWhere('code', 'ilike', '%'.$term.'%')));
        $total = (clone $q)->count();
        $page = (int) ($input['page'] ?? 1);
        $per = (int) ($input['per_page'] ?? 50);
        $rows = $q->orderBy('title')->forPage($page, $per)->pluck('id')->map(fn ($id): array => $this->courses->view((string) $id))->values()->all();

        return response()->json(['data' => $rows, 'meta' => ['total' => $total, 'page' => $page, 'per_page' => $per]]);
    }

    public function store(Request $request): JsonResponse
    {
        $input = $this->validated($request, true);
        $id = $this->courses->create($input);

        return response()->json(['data' => $this->courses->view($id, true, true)], 201);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $course = $this->courses->row($id);
        $editor = $this->editor($request);
        abort_unless($editor || $course->status === 'published', 404);

        return response()->json(['data' => $this->courses->view($id, true, $editor)]);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $this->courses->row($id);
        $this->courses->update($id, $this->validated($request, false));

        return response()->json(['data' => $this->courses->view($id, true, true)]);
    }

    public function publish(string $id): JsonResponse
    {
        $this->courses->transition($id, CourseStateMachine::PUBLISH);

        return response()->json(['data' => $this->courses->view($id, true, true)]);
    }

    public function archive(string $id): JsonResponse
    {
        $this->courses->transition($id, CourseStateMachine::ARCHIVE);

        return response()->json(['data' => $this->courses->view($id, true, true)]);
    }

    public function addLesson(Request $request, string $id): JsonResponse
    {
        $this->courses->row($id);
        $lesson = $this->courses->addLesson($id, $this->lessonInput($request, true));

        return response()->json(['data' => $this->courses->lessonView($lesson)], 201);
    }

    public function updateLesson(Request $request, string $id, string $lessonId): JsonResponse
    {
        $this->courses->row($id);
        $this->courses->updateLesson($id, $lessonId, $this->lessonInput($request, false));

        return response()->json(['data' => $this->courses->lessonView($lessonId)]);
    }

    /**
     * LMS-1 · Archivo de una lección de video, PDF o SCORM (multipart, campo file). El archivo queda privado y el
     * colaborador lo abre con una URL firmada de vida corta.
     */
    public function lessonFile(Request $request, string $id, string $lessonId): JsonResponse
    {
        $this->courses->row($id);
        $lesson = $this->courses->lessonView($lessonId);
        abort_unless($lesson['course_id'] === $id, 404);
        $request->validate(['file' => ['required', 'file']]);
        if (! in_array($lesson['kind'], ['video', 'pdf', 'scorm'], true)) {
            throw new AyniException('validation_failed', 422, (string) trans('learning.lessons.file_kind'));
        }
        $file = $request->file('file');
        abort_unless($file instanceof UploadedFile, 422);
        $stored = $this->files->upload($file, $file->getClientOriginalName(), (string) $file->getMimeType(), TenancyScope::requireTenant(), $this->access->userId($request));
        $this->courses->updateLesson($id, $lessonId, ['stored_file_id' => (string) $stored->getKey()]);

        return response()->json(['data' => $this->courses->view($id, true, true)]);
    }

    public function removeLesson(string $id, string $lessonId): JsonResponse
    {
        $this->courses->removeLesson($id, $lessonId);

        return response()->json(['data' => $this->courses->view($id, true, true)]);
    }

    public function reorder(Request $request, string $id): JsonResponse
    {
        $this->courses->row($id);
        $input = $request->validate(['lesson_ids' => ['required', 'array', 'min:1'], 'lesson_ids.*' => ['uuid']]);
        $this->courses->reorder($id, array_values(array_map('strval', $input['lesson_ids'])));

        return response()->json(['data' => $this->courses->view($id, true, true)]);
    }

    public function assessment(Request $request, string $id): JsonResponse
    {
        $this->courses->row($id);
        $input = $request->validate([
            'title' => ['sometimes', 'nullable', 'string', 'max:200'], 'passing_score' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:100'],
            'max_attempts' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:20'], 'time_limit_minutes' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:600'],
            'shuffle' => ['sometimes', 'boolean'], 'show_feedback' => ['sometimes', 'boolean'],
            'questions' => ['required', 'array', 'min:1', 'max:200'], 'questions.*.text' => ['required', 'string', 'max:2000'],
            'questions.*.kind' => ['required', 'in:single,multiple,true_false,open'], 'questions.*.options' => ['sometimes', 'nullable', 'array', 'max:20'],
            'questions.*.correct_answer' => ['present_unless:questions.*.kind,open'], 'questions.*.points' => ['sometimes', 'numeric', 'min:0', 'max:100'],
            'questions.*.explanation' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ]);
        $this->courses->defineAssessment($id, $input);

        return response()->json(['data' => $this->courses->view($id, true, true)]);
    }

    private function editor(Request $request): bool
    {
        return $this->access->has($this->access->userId($request), 'learning.courses.update');
    }

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request, bool $creating): array
    {
        $req = $creating ? 'required' : 'sometimes';

        return $request->validate([
            'code' => [$req, 'string', 'max:40'], 'title' => [$req, 'string', 'max:200'], 'course_category_id' => ['sometimes', 'nullable', 'uuid'],
            'description' => ['sometimes', 'nullable', 'string', 'max:5000'], 'modality' => ['sometimes', 'in:self_paced,live_online,onsite,blended,external'],
            'duration_minutes' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:100000'], 'is_mandatory' => ['sometimes', 'boolean'],
            'validity_months' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:120'], 'training_provider_id' => ['sometimes', 'nullable', 'uuid'],
            'passing_score' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:100'], 'certificate_template_id' => ['sometimes', 'nullable', 'uuid'],
            'compliance_tag' => ['sometimes', 'in:none,safety,harassment,privacy,induction,other'], 'competency_id' => ['sometimes', 'nullable', 'uuid'],
            'competency_level' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:10'],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function lessonInput(Request $request, bool $creating): array
    {
        $req = $creating ? 'required' : 'sometimes';

        return $request->validate([
            'title' => [$req, 'string', 'max:200'], 'kind' => [$req, 'in:video,pdf,text,scorm,link'], 'content' => ['sometimes', 'nullable', 'string', 'max:100000'],
            'stored_file_id' => ['sometimes', 'nullable', 'uuid'], 'external_url' => ['sometimes', 'nullable', 'url:https,http', 'max:2000'],
            'duration_minutes' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:10000'], 'is_required' => ['sometimes', 'boolean'],
        ]);
    }
}
