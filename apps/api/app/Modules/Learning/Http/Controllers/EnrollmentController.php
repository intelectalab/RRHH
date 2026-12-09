<?php

namespace App\Modules\Learning\Http\Controllers;

use App\Modules\Learning\Application\Courses;
use App\Modules\Learning\Application\Enrollments;
use App\Modules\Learning\Application\LearningAccess;
use App\Modules\Learning\Application\LearningReports;
use App\Shared\Audit\AuditLogger;
use App\Shared\Exceptions\AyniException;
use App\Shared\Permissions\DataScope;
use App\Shared\Tenancy\TenancyScope;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * LMS-5 · LMS-6 · Inscripciones (esquema Enrollment), asignación de cursos, reglas (esquema CourseAssignmentRule),
 * seguimiento y capacitaciones de la ficha. Alcance (regla 6): un jefe asigna y ve solo a su equipo; lo propio
 * siempre se ve.
 */
final class EnrollmentController
{
    private const STATUSES = ['not_started', 'in_progress', 'completed', 'overdue', 'failed', 'cancelled'];

    public function __construct(
        private readonly Enrollments $enrollments,
        private readonly Courses $courses,
        private readonly LearningAccess $access,
        private readonly LearningReports $reports,
        private readonly DataScope $scope,
        private readonly AuditLogger $audit,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $input = $request->validate([
            'filter' => ['sometimes', 'array'], 'filter.status' => ['sometimes', 'string', 'max:80'], 'filter.course_id' => ['sometimes', 'uuid'],
            'filter.employment_id' => ['sometimes', 'uuid'], 'q' => ['sometimes', 'nullable', 'string', 'max:100'],
            'page' => ['sometimes', 'integer', 'min:1'], 'per_page' => ['sometimes', 'integer', 'min:1', 'max:200'],
        ]);
        $statuses = isset($input['filter']['status']) ? explode(',', (string) $input['filter']['status']) : [];
        if (array_diff($statuses, self::STATUSES) !== []) {
            throw new AyniException('invalid_filter', 400);
        }
        $term = trim((string) ($input['q'] ?? ''));
        $q = DB::table('enrollments as e')->join('employments as em', 'em.id', '=', 'e.employment_id')->join('people as p', 'p.id', '=', 'em.person_id')
            ->join('courses as c', 'c.id', '=', 'e.course_id')
            ->when($statuses !== [], fn ($w) => $w->whereIn('e.status', $statuses))
            ->when(isset($input['filter']['course_id']), fn ($w) => $w->where('e.course_id', $input['filter']['course_id']))
            ->when(isset($input['filter']['employment_id']), fn ($w) => $w->where('e.employment_id', $input['filter']['employment_id']))
            ->when($term !== '', fn ($w) => $w->where(fn ($x) => $x->where('c.title', 'ilike', '%'.$term.'%')->orWhere('p.first_names', 'ilike', '%'.$term.'%')->orWhere('p.paternal_surname', 'ilike', '%'.$term.'%')));
        $this->access->restrict($q, $this->access->userId($request), 'learning.enrollments.view', 'e.employment_id');
        $total = (clone $q)->count();
        $page = (int) ($input['page'] ?? 1);
        $per = (int) ($input['per_page'] ?? 50);
        $rows = $q->orderByDesc('e.created_at')->forPage($page, $per)->pluck('e.id')->map(fn ($id): array => $this->enrollments->view((string) $id))->values()->all();

        return response()->json(['data' => $rows, 'meta' => ['total' => $total, 'page' => $page, 'per_page' => $per]]);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $this->find($request, $id, 'learning.enrollments.view');

        return response()->json(['data' => $this->enrollments->view($id)]);
    }

    public function reset(Request $request, string $id): JsonResponse
    {
        $this->find($request, $id, 'learning.enrollments.reset');
        $input = $request->validate(['reason' => ['sometimes', 'nullable', 'string', 'max:500']]);
        $this->enrollments->reset($id, $input['reason'] ?? null);

        return response()->json(['data' => $this->enrollments->view($id)]);
    }

    public function cancel(Request $request, string $id): JsonResponse
    {
        $this->find($request, $id, 'learning.enrollments.update');
        $input = $request->validate(['reason' => ['required', 'string', 'max:500']]);
        $this->enrollments->cancel($id, (string) $input['reason']);

        return response()->json(['data' => $this->enrollments->view($id)]);
    }

    public function assign(Request $request, string $courseId): JsonResponse
    {
        $this->courses->row($courseId);
        $input = $this->targetInput($request, false);
        $user = $this->access->userId($request);
        $result = $this->enrollments->assign($courseId, $input, $this->scopeEmployments($user, 'learning.enrollments.create'), $user);

        return response()->json(['data' => $result]);
    }

    public function remind(Request $request, string $courseId): JsonResponse
    {
        $this->courses->row($courseId);
        $q = DB::table('enrollments')->where('course_id', $courseId)->whereIn('status', ['not_started', 'in_progress', 'overdue']);
        $this->access->restrict($q, $this->access->userId($request), 'learning.enrollments.update', 'employment_id');
        $sent = $this->enrollments->remind($q->pluck('id')->map(fn ($v): string => (string) $v)->all());
        $this->audit->record('learning.course.reminded', 'course', $courseId, null, ['sent' => $sent]);

        return response()->json(['data' => ['sent' => $sent]]);
    }

    public function rules(Request $request): JsonResponse
    {
        $input = $request->validate(['filter' => ['sometimes', 'array'], 'filter.course_id' => ['sometimes', 'uuid']]);
        $rows = DB::table('course_assignment_rules')->whereNull('deleted_at')
            ->when(isset($input['filter']['course_id']), fn ($w) => $w->where('course_id', $input['filter']['course_id']))
            ->orderByDesc('created_at')->pluck('id')->map(fn ($id): array => $this->ruleView((string) $id))->values()->all();

        return response()->json(['data' => $rows, 'meta' => ['total' => count($rows), 'page' => 1, 'per_page' => count($rows)]]);
    }

    public function storeRule(Request $request): JsonResponse
    {
        $input = $this->targetInput($request, true);
        $course = $this->courses->row((string) $input['course_id']);
        if ($course->status !== 'published') {
            throw new AyniException('course_not_published', 422, (string) trans('learning.enrollments.not_published'));
        }
        $user = $this->access->userId($request);
        $id = (string) DB::table('course_assignment_rules')->insertGetId([
            'tenant_id' => TenancyScope::requireTenant(), 'course_id' => $input['course_id'], 'target_kind' => $input['target_kind'],
            'employment_id' => $input['employment_id'] ?? null, 'org_unit_id' => $input['org_unit_id'] ?? null, 'job_profile_id' => $input['job_profile_id'] ?? null,
            'site_id' => $input['site_id'] ?? null, 'legal_entity_id' => $input['legal_entity_id'] ?? null, 'due_days' => $input['due_days'] ?? null,
            'recurrence_months' => $input['recurrence_months'] ?? null, 'is_mandatory' => (bool) ($input['is_mandatory'] ?? true), 'is_active' => true, 'created_by_user_id' => $user,
        ]);
        $this->audit->record('learning.assignment_rule.created', 'course_assignment_rule', $id, null, $this->ruleView($id));
        if ($input['target_kind'] !== 'new_hires') {
            $this->applyRule($id, $user);
        }

        return response()->json(['data' => $this->ruleView($id)], 201);
    }

    public function showRule(string $id): JsonResponse
    {
        return response()->json(['data' => $this->ruleView($id)]);
    }

    public function apply(Request $request, string $id): JsonResponse
    {
        $rule = $this->rule($id);
        if (! (bool) $rule->is_active || $rule->target_kind === 'new_hires') {
            throw new AyniException('invalid_transition', 409, (string) trans('learning.rules.not_applicable'));
        }

        return response()->json(['data' => $this->applyRule($id, $this->access->userId($request))]);
    }

    public function deactivate(string $id): JsonResponse
    {
        $rule = $this->rule($id);
        if (! (bool) $rule->is_active) {
            throw new AyniException('invalid_transition', 409, (string) trans('learning.rules.inactive'));
        }
        DB::table('course_assignment_rules')->where('id', $id)->update(['is_active' => false, 'updated_at' => now()]);
        $this->audit->record('learning.assignment_rule.deactivated', 'course_assignment_rule', $id, ['is_active' => true], ['is_active' => false]);

        return response()->json(['data' => $this->ruleView($id)]);
    }

    public function dashboard(Request $request): JsonResponse
    {
        $input = $request->validate(['group_by' => ['sometimes', 'in:org_unit,course,manager'], 'course_id' => ['sometimes', 'nullable', 'uuid'], 'org_unit_id' => ['sometimes', 'nullable', 'uuid']]);

        return response()->json(['data' => $this->reports->dashboard($this->access->userId($request), $input)]);
    }

    public function employment(Request $request, string $employmentId): JsonResponse
    {
        abort_unless(Str::isUuid($employmentId) && DB::table('employments')->where('id', $employmentId)->exists(), 404);
        abort_unless($this->access->reaches($this->access->userId($request), 'learning.enrollments.view', $employmentId), 404);

        return response()->json(['data' => $this->reports->forEmployment($employmentId)]);
    }

    /**
     * @return array{created: int, skipped: int, enrollment_ids: list<string>}
     */
    private function applyRule(string $id, string $user): array
    {
        $r = $this->rule($id);
        $input = (array) $r;
        $input['employment_ids'] = $r->employment_id === null ? [] : [(string) $r->employment_id];
        $input['due_days'] = $r->due_days;
        $input['is_mandatory'] = (bool) $r->is_mandatory;

        return $this->enrollments->assign((string) $r->course_id, $input, $this->scopeEmployments($user, 'learning.enrollments.create'), $user, $id);
    }

    private function rule(string $id): \stdClass
    {
        abort_unless(Str::isUuid($id), 404);
        $r = DB::table('course_assignment_rules')->where('id', $id)->whereNull('deleted_at')->first();
        abort_unless($r !== null, 404);

        return $r;
    }

    /**
     * @return array<string, mixed>
     */
    private function ruleView(string $id): array
    {
        $r = $this->rule($id);
        $target = match ((string) $r->target_kind) {
            'org_unit' => DB::table('org_units')->where('id', $r->org_unit_id)->value('name'),
            'job_profile' => DB::table('job_profiles')->where('id', $r->job_profile_id)->value('name'),
            'site' => DB::table('sites')->where('id', $r->site_id)->value('name'),
            'legal_entity' => DB::table('legal_entities')->where('id', $r->legal_entity_id)->value('legal_name'),
            'individual', 'team' => $this->access->personName($r->employment_id === null ? null : (string) $r->employment_id),
            default => null,
        };

        return [
            'id' => (string) $r->id, 'course_id' => (string) $r->course_id, 'course_title' => DB::table('courses')->where('id', $r->course_id)->value('title'),
            'target_kind' => (string) $r->target_kind, 'employment_id' => $r->employment_id, 'org_unit_id' => $r->org_unit_id, 'job_profile_id' => $r->job_profile_id,
            'site_id' => $r->site_id, 'legal_entity_id' => $r->legal_entity_id, 'target_name' => $target === null ? null : (string) $target,
            'due_days' => $r->due_days === null ? null : (int) $r->due_days, 'recurrence_months' => $r->recurrence_months === null ? null : (int) $r->recurrence_months,
            'is_mandatory' => (bool) $r->is_mandatory, 'is_active' => (bool) $r->is_active,
            'created_at' => CarbonImmutable::parse($r->created_at)->toIso8601String(), 'updated_at' => CarbonImmutable::parse($r->updated_at)->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function targetInput(Request $request, bool $rule): array
    {
        $kinds = $rule ? 'individual,team,org_unit,job_profile,site,legal_entity,all,new_hires' : 'individual,team,org_unit,job_profile,site,legal_entity,all';
        $input = $request->validate([
            'course_id' => [$rule ? 'required' : 'prohibited', 'uuid'], 'target_kind' => ['required', 'in:'.$kinds],
            'employment_ids' => ['sometimes', 'array', 'max:2000'], 'employment_ids.*' => ['uuid'], 'employment_id' => ['required_if:target_kind,team', 'nullable', 'uuid'],
            'org_unit_id' => ['required_if:target_kind,org_unit', 'nullable', 'uuid'], 'job_profile_id' => ['required_if:target_kind,job_profile', 'nullable', 'uuid'],
            'site_id' => ['required_if:target_kind,site', 'nullable', 'uuid'], 'legal_entity_id' => ['required_if:target_kind,legal_entity', 'nullable', 'uuid'],
            'due_on' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'after_or_equal:today'], 'due_days' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:730'],
            'recurrence_months' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:120'], 'is_mandatory' => ['sometimes', 'boolean'],
        ]);
        if ($input['target_kind'] === 'individual' && empty($input['employment_ids']) && empty($input['employment_id'])) {
            throw new AyniException('validation_failed', 422, (string) trans('learning.enrollments.empty_population'));
        }

        return $input;
    }

    /**
     * Relaciones del alcance del permiso (null = toda la organización).
     *
     * @return list<string>|null
     */
    private function scopeEmployments(string $userId, string $permission): ?array
    {
        $scope = $this->scope->employmentScope($userId, $permission);
        if ($scope === null) {
            return null;
        }
        [$sql, $bindings] = $scope;

        return array_values(array_unique(array_merge(array_map(fn ($r): string => (string) $r->id, DB::select("SELECT x AS id FROM ({$sql}) AS t(x)", $bindings)), $this->access->ownEmployments($userId))));
    }

    private function find(Request $request, string $id, string $permission): \stdClass
    {
        $e = $this->enrollments->row($id);
        abort_unless($this->access->reaches($this->access->userId($request), $permission, (string) $e->employment_id), 404);

        return $e;
    }
}
