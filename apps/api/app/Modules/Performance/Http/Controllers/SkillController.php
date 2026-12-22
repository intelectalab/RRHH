<?php

namespace App\Modules\Performance\Http\Controllers;

use App\Modules\Performance\Application\PerformanceAccess;
use App\Modules\Performance\Application\Skills;
use App\Modules\Performance\Infrastructure\Models\EmploymentSkill;
use App\Modules\Performance\Infrastructure\Models\Skill;
use App\Shared\Audit\AuditLogger;
use App\Shared\Exceptions\AyniException;
use App\Shared\Settings\ParameterResolver;
use App\Shared\Time\LocalDate;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * CMP-3 · Catálogo de habilidades y certificaciones (separado del de competencias), declaración propia, validación del
 * jefe y matriz por equipo con búsqueda de quién tiene una habilidad. El alcance se aplica en la consulta (regla 6).
 */
final class SkillController
{
    private const MATRIX_STATUSES = ['declared', 'validated', 'rejected', 'expired'];

    public function __construct(
        private readonly Skills $skills,
        private readonly PerformanceAccess $access,
        private readonly AuditLogger $audit,
        private readonly ParameterResolver $parameters,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $input = $request->validate([
            'q' => ['sometimes', 'nullable', 'string', 'max:100'],
            'filter' => ['sometimes', 'array'],
            'filter.status' => ['sometimes', 'in:active,archived'],
            'filter.kind' => ['sometimes', 'in:skill,certification'],
            'filter.category' => ['sometimes', 'string', 'max:120'],
        ]);
        $f = $input['filter'] ?? [];
        $term = trim((string) ($input['q'] ?? ''));
        $rows = Skill::query()->where('status', $f['status'] ?? 'active')
            ->when($term !== '', fn ($q) => $q->where(fn ($w) => $w->where('name', 'ilike', '%'.$term.'%')->orWhere('code', 'ilike', '%'.$term.'%')))
            ->when(isset($f['kind']), fn ($q) => $q->where('kind', $f['kind']))
            ->when(isset($f['category']), fn ($q) => $q->where('category', $f['category']))
            ->orderBy('category')->orderBy('name')->get();

        return response()->json(['data' => $rows->map(fn (Skill $s): array => $this->catalogView($s))->values()->all(), 'meta' => ['total' => $rows->count()]]);
    }

    public function store(Request $request): JsonResponse
    {
        $input = $request->validate($this->rules(true));
        if (Skill::query()->where('code', $input['code'])->exists()) {
            throw new AyniException('validation_failed', 422, (string) trans('performance.skills.code_taken'));
        }
        $skill = new Skill;
        $skill->fill($input + ['status' => 'active'])->save();
        $this->audit->record('performance.skill_catalog.created', 'skill', (string) $skill->id, null, $this->catalogView($skill));

        return response()->json(['data' => $this->catalogView($skill->refresh())], 201);
    }

    public function show(string $id): JsonResponse
    {
        return response()->json(['data' => $this->catalogView($this->findSkill($id))]);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $skill = $this->findSkill($id);
        $input = $request->validate($this->rules(false));
        if (isset($input['code']) && Skill::query()->where('code', $input['code'])->whereKeyNot($skill->id)->exists()) {
            throw new AyniException('validation_failed', 422, (string) trans('performance.skills.code_taken'));
        }
        if (isset($input['max_level']) && (int) $input['max_level'] < (int) EmploymentSkill::query()->where('skill_id', $skill->id)->max(DB::raw('greatest(coalesce(level,0), coalesce(declared_level,0))'))) {
            throw new AyniException('validation_failed', 422, (string) trans('performance.skills.scale_in_use'));
        }
        $before = $this->catalogView($skill);
        $skill->fill($input)->save();
        $this->audit->record('performance.skill_catalog.updated', 'skill', (string) $skill->id, $before, $this->catalogView($skill));

        return response()->json(['data' => $this->catalogView($skill->refresh())]);
    }

    public function archive(string $id): JsonResponse
    {
        $skill = $this->findSkill($id);
        if ($skill->status === 'archived') {
            throw new AyniException('invalid_transition', 409, (string) trans('performance.skills.already_archived'));
        }
        $skill->fill(['status' => 'archived', 'archived_at' => now()])->save();
        $this->audit->record('performance.skill_catalog.archive', 'skill', (string) $skill->id, ['status' => 'active'], ['status' => 'archived']);

        return response()->json(['data' => $this->catalogView($skill->refresh())]);
    }

    public function restore(string $id): JsonResponse
    {
        $skill = $this->findSkill($id);
        if ($skill->status !== 'archived') {
            throw new AyniException('invalid_transition', 409, (string) trans('performance.skills.not_archived'));
        }
        $skill->fill(['status' => 'active', 'archived_at' => null])->save();
        $this->audit->record('performance.skill_catalog.restore', 'skill', (string) $skill->id, ['status' => 'archived'], ['status' => 'active']);

        return response()->json(['data' => $this->catalogView($skill->refresh())]);
    }

    public function mine(Request $request): JsonResponse
    {
        $own = $this->access->ownEmployments($this->access->userId($request));
        $rows = EmploymentSkill::query()->whereIn('employment_id', $own === [] ? ['00000000-0000-0000-0000-000000000000'] : $own)->orderBy('created_at')->get();

        return response()->json(['data' => $rows->map(fn (EmploymentSkill $r): array => $this->skills->view($r))->values()->all()]);
    }

    public function declare(Request $request): JsonResponse
    {
        $userId = $this->access->userId($request);
        $input = $request->validate([
            'skill_id' => ['required', 'uuid'],
            'employment_id' => ['sometimes', 'uuid'],
            'declared_level' => ['required', 'integer', 'min:1', 'max:20'],
            'expires_on' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'certificate_number' => ['sometimes', 'nullable', 'string', 'max:80'],
            'issuer' => ['sometimes', 'nullable', 'string', 'max:160'],
            'evidence_note' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ]);
        $own = $this->access->ownEmployments($userId);
        $employment = $input['employment_id'] ?? ($own[0] ?? null);
        if ($employment === null || ! in_array($employment, $own, true)) {
            throw new AyniException('validation_failed', 422, (string) trans('performance.skills.own_only'));
        }
        $row = $this->skills->declare($userId, (string) $employment, $input);

        return response()->json(['data' => $this->skills->view($row)], 201);
    }

    public function redeclare(Request $request, string $id): JsonResponse
    {
        $userId = $this->access->userId($request);
        abort_unless(preg_match('/^[0-9a-f-]{36}$/i', $id) === 1, 404);
        $row = EmploymentSkill::query()->whereKey($id)->whereIn('employment_id', $this->access->ownEmployments($userId) ?: ['00000000-0000-0000-0000-000000000000'])->first();
        abort_unless($row instanceof EmploymentSkill, 404);
        $input = $request->validate([
            'declared_level' => ['sometimes', 'integer', 'min:1', 'max:20'],
            'expires_on' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'certificate_number' => ['sometimes', 'nullable', 'string', 'max:80'],
            'issuer' => ['sometimes', 'nullable', 'string', 'max:160'],
            'evidence_note' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ]);

        return response()->json(['data' => $this->skills->view($this->skills->redeclare($userId, $row, $input))]);
    }

    public function ofEmployment(Request $request, string $employmentId): JsonResponse
    {
        $userId = $this->access->userId($request);
        abort_unless(preg_match('/^[0-9a-f-]{36}$/i', $employmentId) === 1, 404);
        abort_unless(DB::table('employments')->where('id', $employmentId)->whereNull('deleted_at')->exists(), 404);
        abort_unless($this->access->reaches($userId, 'performance.skills.view', $employmentId), 404);
        $rows = EmploymentSkill::query()->where('employment_id', $employmentId)->orderBy('created_at')->get();

        return response()->json(['data' => $rows->map(fn (EmploymentSkill $r): array => $this->skills->view($r) + ['can_validate' => $this->skills->canValidate($userId, $r)])->values()->all()]);
    }

    public function validateSkill(Request $request, string $id): JsonResponse
    {
        $userId = $this->access->userId($request);
        $row = $this->findInScope($userId, $id, 'performance.skills.validate');
        $input = $request->validate(['level' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:20'], 'comment' => ['sometimes', 'nullable', 'string', 'max:1000']]);

        return response()->json(['data' => $this->skills->view($this->skills->validate($userId, $row, isset($input['level']) ? (int) $input['level'] : null, $input['comment'] ?? null))]);
    }

    public function reject(Request $request, string $id): JsonResponse
    {
        $userId = $this->access->userId($request);
        $row = $this->findInScope($userId, $id, 'performance.skills.validate');
        $input = $request->validate(['comment' => ['required', 'string', 'min:3', 'max:1000']]);

        return response()->json(['data' => $this->skills->view($this->skills->reject($userId, $row, (string) $input['comment']))]);
    }

    /**
     * CMP-3 · Matriz personas × habilidades de su alcance; con skill_id y min_level responde quién tiene una habilidad y con
     * qué nivel (validado, o declarado si se pide).
     */
    public function matrix(Request $request): JsonResponse
    {
        $input = $request->validate([
            'org_unit_id' => ['sometimes', 'nullable', 'uuid'],
            'skill_id' => ['sometimes', 'nullable', 'uuid'],
            'min_level' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:20'],
            'status' => ['sometimes', 'string', 'max:60'],
        ]);
        $statuses = isset($input['status']) ? explode(',', (string) $input['status']) : ['declared', 'validated', 'expired'];
        if (array_diff($statuses, self::MATRIX_STATUSES) !== []) {
            throw new AyniException('invalid_filter', 400, (string) trans('performance.skills.invalid_filter'));
        }
        $userId = $this->access->userId($request);
        $query = DB::table('employment_skills as es')->join('employments as e', 'e.id', '=', 'es.employment_id')->join('skills as s', 's.id', '=', 'es.skill_id')
            ->whereNull('e.deleted_at')->whereIn('e.status', ['active', 'suspended', 'terminating'])->whereNull('s.deleted_at')->whereIn('es.status', $statuses);
        $scope = $this->access->scope($userId, 'performance.skills.view');
        if ($scope !== null) {
            [$sql, $bindings] = $scope;
            $own = $this->access->ownEmployments($userId);
            $query->where(fn ($w) => $w->whereRaw("es.employment_id IN ({$sql})", $bindings)->orWhereIn('es.employment_id', $own === [] ? ['00000000-0000-0000-0000-000000000000'] : $own));
        }
        if (isset($input['skill_id'])) {
            $query->where('es.skill_id', $input['skill_id']);
        }
        if (isset($input['min_level'])) {
            $query->whereRaw('coalesce(es.level, es.declared_level) >= ?', [(int) $input['min_level']]);
        }
        if (isset($input['org_unit_id'])) {
            $today = LocalDate::string();
            $query->whereIn('es.employment_id', DB::table('employment_assignments')->where('org_unit_id', $input['org_unit_id'])->where('valid_from', '<=', $today)
                ->where(fn ($q) => $q->whereNull('valid_to')->orWhere('valid_to', '>=', $today))->select('employment_id'));
        }
        $rows = $query->orderBy('s.name')->limit(2000)->get(['es.id', 'es.employment_id', 'es.skill_id', 'es.level', 'es.declared_level', 'es.status', 'es.expires_on', 'es.revalidate_on', 's.name as skill_name', 's.kind']);
        $people = [];
        $skills = [];
        $today = LocalDate::string();
        foreach ($rows as $r) {
            $emp = (string) $r->employment_id;
            $people[$emp] ??= ['employment_id' => $emp, 'person_name' => $this->access->personName($emp), 'org_unit_name' => null, 'skills' => []];
            $skills[(string) $r->skill_id] = ['skill_id' => (string) $r->skill_id, 'name' => (string) $r->skill_name, 'kind' => (string) $r->kind];
            $people[$emp]['skills'][(string) $r->skill_id] = [
                'employment_skill_id' => (string) $r->id, 'level' => $r->level === null ? null : (int) $r->level,
                'declared_level' => $r->declared_level === null ? null : (int) $r->declared_level, 'status' => (string) $r->status,
                'expires_on' => $r->expires_on === null ? null : substr((string) $r->expires_on, 0, 10),
                'needs_revalidation' => $r->status === 'validated' && $r->revalidate_on !== null && substr((string) $r->revalidate_on, 0, 10) < $today,
            ];
        }
        foreach ($people as $emp => $p) {
            $unit = $this->access->currentUnit($emp);
            $people[$emp]['org_unit_name'] = $unit === null ? null : DB::table('org_units')->where('id', $unit)->value('name');
        }
        usort($skills, fn (array $a, array $b): int => strcmp($a['name'], $b['name']));

        return response()->json(['data' => array_values($people), 'meta' => ['skills' => $skills, 'total' => count($people)]]);
    }

    /**
     * CMP-3 · Certificaciones vencidas o por vencer y validaciones por revalidar de su alcance.
     */
    public function alerts(Request $request): JsonResponse
    {
        $userId = $this->access->userId($request);
        $notice = (int) ($this->parameters->value('habilidades.aviso_vencimiento_dias') ?? 30);
        $today = CarbonImmutable::now();
        $limit = $today->addDays($notice)->toDateString();
        $query = EmploymentSkill::query()->whereIn('status', ['declared', 'validated', 'expired'])
            ->where(fn ($q) => $q->where(fn ($w) => $w->whereNotNull('expires_on')->where('expires_on', '<=', $limit))
                ->orWhere(fn ($w) => $w->whereNotNull('revalidate_on')->where('revalidate_on', '<=', $limit)));
        $scope = $this->access->scope($userId, 'performance.skills.view');
        if ($scope !== null) {
            [$sql, $bindings] = $scope;
            $own = $this->access->ownEmployments($userId);
            $query->where(fn ($w) => $w->whereRaw("employment_id IN ({$sql})", $bindings)->orWhereIn('employment_id', $own === [] ? ['00000000-0000-0000-0000-000000000000'] : $own));
        }
        $rows = $query->orderBy('expires_on')->limit(500)->get()->map(function (EmploymentSkill $r) use ($today): array {
            $date = collect([$r->expires_on, $r->revalidate_on])->filter()->map(fn ($d): string => substr((string) $d, 0, 10))->sort()->first();

            return $this->skills->view($r) + ['alert_on' => $date, 'days_left' => $date === null ? null : (int) $today->startOfDay()->diffInDays(CarbonImmutable::parse((string) $date), false)];
        })->sortBy('alert_on')->values()->all();

        return response()->json(['data' => $rows, 'meta' => ['notice_days' => $notice]]);
    }

    private function findInScope(string $userId, string $id, string $permission): EmploymentSkill
    {
        abort_unless(preg_match('/^[0-9a-f-]{36}$/i', $id) === 1, 404);
        $row = EmploymentSkill::query()->whereKey($id)->first();
        abort_unless($row instanceof EmploymentSkill, 404);
        abort_unless($this->access->reaches($userId, 'performance.skills.view', (string) $row->employment_id) || $this->access->reaches($userId, $permission, (string) $row->employment_id), 404);

        return $row;
    }

    private function findSkill(string $id): Skill
    {
        abort_unless(preg_match('/^[0-9a-f-]{36}$/i', $id) === 1, 404);
        $skill = Skill::query()->whereKey($id)->first();
        abort_unless($skill instanceof Skill, 404);

        return $skill;
    }

    /**
     * @return array<string, array<int, string>>
     */
    private function rules(bool $creating): array
    {
        $req = $creating ? 'required' : 'sometimes';

        return [
            'code' => [$req, 'string', 'max:40'],
            'name' => [$req, 'string', 'max:160'],
            'category' => ['sometimes', 'nullable', 'string', 'max:120'],
            'description' => ['sometimes', 'nullable', 'string', 'max:4000'],
            'kind' => ['sometimes', 'in:skill,certification'],
            'max_level' => ['sometimes', 'integer', 'min:2', 'max:10'],
            'validity_months' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:120'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function catalogView(Skill $s): array
    {
        return [
            'id' => (string) $s->id, 'code' => (string) $s->code, 'name' => (string) $s->name, 'category' => $s->category, 'description' => $s->description,
            'kind' => (string) $s->kind, 'max_level' => (int) $s->max_level, 'validity_months' => $s->validity_months === null ? null : (int) $s->validity_months,
            'status' => (string) $s->status, 'holders' => EmploymentSkill::query()->where('skill_id', $s->id)->whereIn('status', ['validated', 'declared'])->count(),
            'archived_at' => $s->archived_at === null ? null : CarbonImmutable::parse($s->archived_at)->toIso8601String(),
            'created_at' => $s->created_at === null ? null : CarbonImmutable::parse($s->created_at)->toIso8601String(),
            'updated_at' => $s->updated_at === null ? null : CarbonImmutable::parse($s->updated_at)->toIso8601String(),
        ];
    }
}
