<?php

namespace App\Modules\Offboarding\Http\Controllers;

use App\Modules\Offboarding\Application\OffboardingTemplates;
use App\Modules\Offboarding\Domain\OffboardingTemplateStateMachine;
use App\Modules\Offboarding\Infrastructure\Models\OffboardingTemplate;
use App\Shared\Exceptions\AyniException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * OFF-2 · Plantillas de salida (esquema OffboardingTemplate); publicar y retirar son acciones.
 */
final class OffboardingTemplateController
{
    public function __construct(private readonly OffboardingTemplates $templates) {}

    public function index(Request $request): JsonResponse
    {
        $input = $request->validate(['q' => ['sometimes', 'nullable', 'string', 'max:100'], 'filter' => ['sometimes', 'array'], 'filter.status' => ['sometimes', 'string', 'max:60']]);
        $statuses = isset($input['filter']['status']) ? explode(',', (string) $input['filter']['status']) : [];
        if (array_diff($statuses, ['draft', 'active', 'inactive']) !== []) {
            throw new AyniException('invalid_filter', 400, (string) trans('offboarding.process.invalid_filter'));
        }
        $term = trim((string) ($input['q'] ?? ''));
        $rows = OffboardingTemplate::query()->when($statuses !== [], fn ($q) => $q->whereIn('status', $statuses))
            ->when($term !== '', fn ($q) => $q->where('name', 'ilike', '%'.$term.'%'))->orderBy('name')->get();
        $data = $rows->map(fn (OffboardingTemplate $t): array => $this->templates->present($t))->values()->all();

        return response()->json(['data' => $data, 'meta' => ['total' => count($data), 'page' => 1, 'per_page' => max(1, count($data))]]);
    }

    public function store(Request $request): JsonResponse
    {
        $template = $this->templates->create($this->validated($request, true));

        return response()->json(['data' => $this->templates->present($template->refresh())], 201);
    }

    public function show(string $id): JsonResponse
    {
        return response()->json(['data' => $this->templates->present($this->find($id))]);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $template = $this->templates->update($this->find($id), $this->validated($request, false));

        return response()->json(['data' => $this->templates->present($template->refresh())]);
    }

    public function publish(string $id): JsonResponse
    {
        return response()->json(['data' => $this->templates->present($this->templates->transition($this->find($id), OffboardingTemplateStateMachine::PUBLISH)->refresh())]);
    }

    public function retire(string $id): JsonResponse
    {
        return response()->json(['data' => $this->templates->present($this->templates->transition($this->find($id), OffboardingTemplateStateMachine::RETIRE)->refresh())]);
    }

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request, bool $creating): array
    {
        $req = $creating ? 'required' : 'sometimes';

        return $request->validate([
            'name' => [$req, 'string', 'max:160'],
            'termination_category' => ['sometimes', 'nullable', 'in:'.implode(',', OffboardingTemplates::CATEGORIES)],
            'legal_entity_id' => ['sometimes', 'nullable', 'uuid'],
            'site_id' => ['sometimes', 'nullable', 'uuid'],
            'org_unit_id' => ['sometimes', 'nullable', 'uuid'],
            'job_profile_id' => ['sometimes', 'nullable', 'uuid'],
            'is_default' => ['sometimes', 'boolean'],
            'tasks' => [$req, 'array', 'min:1', 'max:60'],
        ]);
    }

    private function find(string $id): OffboardingTemplate
    {
        abort_unless(preg_match('/^[0-9a-f-]{36}$/i', $id) === 1, 404);
        $template = OffboardingTemplate::query()->whereKey($id)->first();
        abort_unless($template instanceof OffboardingTemplate, 404);

        return $template;
    }
}
