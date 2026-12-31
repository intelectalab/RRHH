<?php

namespace App\Modules\Onboarding\Http\Controllers;

use App\Modules\Onboarding\Application\TemplateService;
use App\Modules\Onboarding\Infrastructure\Models\OnboardingTemplate;
use App\Shared\Exceptions\AyniException;
use App\Shared\Permissions\DataScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * ONB-3 · Plantillas de onboarding (esquema OnboardingTemplate). Publicar, retirar y crear una versión nueva son
 * acciones (regla 3); solo un borrador se edita. La prueba con un ingreso de ejemplo no guarda nada.
 */
final class OnboardingTemplateController
{
    public function __construct(private readonly TemplateService $templates, private readonly DataScope $scope) {}

    public function index(Request $request): JsonResponse
    {
        $input = $request->validate([
            'q' => ['sometimes', 'nullable', 'string', 'max:100'],
            'filter' => ['sometimes', 'array'],
            'filter.status' => ['sometimes', 'string', 'max:40'],
            'filter.kind' => ['sometimes', Rule::in(['onboarding', 'offboarding'])],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:200'],
        ]);
        $statuses = isset($input['filter']['status']) ? explode(',', (string) $input['filter']['status']) : [];
        if (array_diff($statuses, ['draft', 'active', 'inactive']) !== []) {
            throw new AyniException('invalid_filter', 400, (string) trans('onboarding.templates.invalid_filter'));
        }
        $query = $this->scoped($request, 'onboarding.templates.view')
            ->when($statuses !== [], fn ($q) => $q->whereIn('status', $statuses))
            ->when(isset($input['filter']['kind']), fn ($q) => $q->where('kind', $input['filter']['kind']))
            ->when(trim((string) ($input['q'] ?? '')) !== '', fn ($q) => $q->where('name', 'ilike', '%'.trim((string) $input['q']).'%'));
        $total = (clone $query)->count();
        $perPage = (int) ($input['per_page'] ?? 50);
        $page = (int) ($input['page'] ?? 1);
        $rows = $query->orderBy('name')->orderByDesc('version')->forPage($page, $perPage)->get();

        return response()->json(['data' => $rows->map(fn (OnboardingTemplate $t): array => $this->templates->present($t, false))->values()->all(),
            'meta' => ['total' => $total, 'page' => $page, 'per_page' => $perPage]]);
    }

    public function store(Request $request): JsonResponse
    {
        $input = $request->validate($this->rules(true));
        $this->assertCriteria($request, $input);
        $template = $this->templates->create($input, $this->userId($request));

        return response()->json(['data' => $this->templates->present($template)], 201);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        return response()->json(['data' => $this->templates->present($this->find($request, $id, 'onboarding.templates.view'))]);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $template = $this->find($request, $id, 'onboarding.templates.update');
        if ($request->has('status')) {
            throw new AyniException('validation_failed', 422, (string) trans('onboarding.status_by_action'));
        }
        $input = $request->validate($this->rules(false) + ['compliance_removal_reason' => ['sometimes', 'nullable', 'string', 'max:500']]);
        $this->assertCriteria($request, $input);

        return response()->json(['data' => $this->templates->present($this->templates->update($template, $input))]);
    }

    public function publish(Request $request, string $id): JsonResponse
    {
        return response()->json(['data' => $this->templates->present($this->templates->publish($this->find($request, $id, 'onboarding.templates.publish')))]);
    }

    public function retire(Request $request, string $id): JsonResponse
    {
        return response()->json(['data' => $this->templates->present($this->templates->retire($this->find($request, $id, 'onboarding.templates.retire')))]);
    }

    public function newVersion(Request $request, string $id): JsonResponse
    {
        $copy = $this->templates->newVersion($this->find($request, $id, 'onboarding.templates.create'));

        return response()->json(['data' => $this->templates->present($copy)], 201);
    }

    public function preview(Request $request, string $id): JsonResponse
    {
        $template = $this->find($request, $id, 'onboarding.templates.view');
        $input = $request->validate([
            'hire_date' => ['required', 'date_format:Y-m-d'],
            'manager_employment_id' => ['sometimes', 'nullable', 'uuid', Rule::exists('employments', 'id')],
            'buddy_employment_id' => ['sometimes', 'nullable', 'uuid', Rule::exists('employments', 'id')],
        ]);

        /** @var array{hire_date: string, manager_employment_id?: string|null, buddy_employment_id?: string|null} $input */
        return response()->json(['data' => ['template_id' => $template->id, 'hire_date' => $input['hire_date'], 'tasks' => $this->templates->preview($template, $input)]]);
    }

    /**
     * @return array<string, mixed>
     */
    private function rules(bool $creating): array
    {
        $req = $creating ? 'required' : 'sometimes';

        return [
            'name' => [$req, 'string', 'min:2', 'max:150'],
            'kind' => ['sometimes', Rule::in(['onboarding', 'offboarding'])],
            'description' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'legal_entity_id' => ['sometimes', 'nullable', 'uuid', Rule::exists('legal_entities', 'id')],
            'site_id' => ['sometimes', 'nullable', 'uuid', Rule::exists('sites', 'id')],
            'org_unit_id' => ['sometimes', 'nullable', 'uuid', Rule::exists('org_units', 'id')],
            'job_profile_id' => ['sometimes', 'nullable', 'uuid', Rule::exists('job_profiles', 'id')],
            'is_default' => ['sometimes', 'boolean'],
            'probation_review_template_id' => ['sometimes', 'nullable', 'uuid', Rule::exists('review_templates', 'id')->whereNull('deleted_at')],
            'tasks' => [$creating ? 'sometimes' : 'sometimes', 'array', 'max:150'],
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function assertCriteria(Request $request, array $input): void
    {
        if (! empty($input['legal_entity_id'])) {
            $allowed = $this->scope->legalEntityIds($this->userId($request) ?? '', 'onboarding.templates.update');
            if ($allowed !== null && ! in_array($input['legal_entity_id'], $allowed, true)) {
                abort(404);
            }
        }
    }

    /**
     * @return Builder<OnboardingTemplate>
     */
    private function scoped(Request $request, string $permission): Builder
    {
        $query = OnboardingTemplate::query();
        $allowed = $this->scope->legalEntityIds($this->userId($request) ?? '', $permission);
        if ($allowed !== null) {
            $query->where(fn ($q) => $q->whereNull('legal_entity_id')->orWhereIn('legal_entity_id', $allowed));
        }

        return $query;
    }

    private function find(Request $request, string $id, string $permission): OnboardingTemplate
    {
        abort_unless(preg_match('/^[0-9a-f-]{36}$/i', $id) === 1, 404);
        $template = $this->scoped($request, $permission)->whereKey($id)->first();
        abort_unless($template instanceof OnboardingTemplate, 404);

        return $template;
    }

    private function userId(Request $request): ?string
    {
        $user = $request->user();

        return $user === null ? null : (string) $user->getAuthIdentifier();
    }
}
