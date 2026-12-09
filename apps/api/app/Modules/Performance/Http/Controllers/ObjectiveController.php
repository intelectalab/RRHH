<?php

namespace App\Modules\Performance\Http\Controllers;

use App\Modules\Performance\Application\Objectives;
use App\Modules\Performance\Application\PerformanceAccess;
use App\Modules\Performance\Infrastructure\Models\Objective;
use App\Shared\Exceptions\AyniException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * OKR-1 · OKR-2 · OKR-3 · OKR-4 · Objetivos con resultados clave (esquema Objective, ME-27). Las reglas viven en
 * Objectives; aquí se validan las entradas y se aplica la visibilidad (RN-OKR-07) en la consulta.
 */
final class ObjectiveController
{
    private const STATUSES = ['draft', 'pending_approval', 'active', 'at_risk', 'closed', 'cancelled'];

    public function __construct(
        private readonly Objectives $objectives,
        private readonly PerformanceAccess $access,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $input = $request->validate([
            'q' => ['sometimes', 'nullable', 'string', 'max:100'],
            'filter' => ['sometimes', 'array'],
            'filter.status' => ['sometimes', 'string', 'max:120'],
            'filter.level' => ['sometimes', 'in:company,org_unit,individual'],
            'filter.goal_cycle_id' => ['sometimes', 'uuid'],
            'filter.owner_employment_id' => ['sometimes', 'uuid'],
            'filter.org_unit_id' => ['sometimes', 'uuid'],
            'filter.stale' => ['sometimes', 'in:0,1,true,false'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:200'],
        ]);
        $statuses = isset($input['filter']['status']) ? explode(',', (string) $input['filter']['status']) : [];
        if (array_diff($statuses, self::STATUSES) !== []) {
            throw new AyniException('invalid_filter', 400, (string) trans('performance.objectives.invalid_filter'));
        }
        $userId = $this->access->userId($request);
        $f = $input['filter'] ?? [];
        $term = trim((string) ($input['q'] ?? ''));
        $query = $this->objectives->visible($userId)
            ->when($term !== '', fn ($q) => $q->where('title', 'ilike', '%'.$term.'%'))
            ->when($statuses !== [], fn ($q) => $q->whereIn('status', $statuses))
            ->when(isset($f['level']), fn ($q) => $q->where('level', $f['level']))
            ->when(isset($f['goal_cycle_id']), fn ($q) => $q->where('goal_cycle_id', $f['goal_cycle_id']))
            ->when(isset($f['owner_employment_id']), fn ($q) => $q->where('owner_employment_id', $f['owner_employment_id']))
            ->when(isset($f['org_unit_id']), fn ($q) => $q->where('org_unit_id', $f['org_unit_id']));
        $rows = $query->orderByRaw("CASE level WHEN 'company' THEN 0 WHEN 'org_unit' THEN 1 ELSE 2 END")->orderBy('title')->get()
            ->map(fn (Objective $g): array => $this->objectives->view($userId, $g));
        if (isset($f['stale'])) {
            $want = in_array($f['stale'], ['1', 'true'], true);
            $rows = $rows->filter(fn (array $r): bool => $r['stale'] === $want);
        }
        $total = $rows->count();
        $perPage = (int) ($input['per_page'] ?? 50);
        $page = (int) ($input['page'] ?? 1);

        return response()->json(['data' => $rows->forPage($page, $perPage)->values()->all(), 'meta' => ['total' => $total, 'page' => $page, 'per_page' => $perPage]]);
    }

    public function store(Request $request): JsonResponse
    {
        $input = $request->validate($this->rules(true));
        $userId = $this->access->userId($request);
        $goal = $this->objectives->create($userId, $input);

        return response()->json(['data' => $this->objectives->view($userId, $goal, true)], 201);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $userId = $this->access->userId($request);

        return response()->json(['data' => $this->objectives->view($userId, $this->objectives->find($userId, $id), true)]);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $userId = $this->access->userId($request);
        $goal = $this->objectives->find($userId, $id);
        $input = $request->validate($this->rules(false));

        return response()->json(['data' => $this->objectives->view($userId, $this->objectives->update($userId, $goal, $input), true)]);
    }

    public function submit(Request $request, string $id): JsonResponse
    {
        $userId = $this->access->userId($request);

        return $this->ok($userId, $this->objectives->submit($userId, $this->objectives->find($userId, $id)));
    }

    public function approve(Request $request, string $id): JsonResponse
    {
        $userId = $this->access->userId($request);

        return $this->ok($userId, $this->objectives->approve($userId, $this->objectives->find($userId, $id)));
    }

    public function returnToDraft(Request $request, string $id): JsonResponse
    {
        $userId = $this->access->userId($request);
        $goal = $this->objectives->find($userId, $id);
        $input = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:1000']]);

        return $this->ok($userId, $this->objectives->returnToDraft($userId, $goal, (string) $input['reason']));
    }

    public function markAtRisk(Request $request, string $id): JsonResponse
    {
        $userId = $this->access->userId($request);
        $goal = $this->objectives->find($userId, $id);
        $input = $request->validate(['comment' => ['required', 'string', 'min:3', 'max:1000']]);

        return $this->ok($userId, $this->objectives->markAtRisk($userId, $goal, (string) $input['comment']));
    }

    public function changeTarget(Request $request, string $id): JsonResponse
    {
        $userId = $this->access->userId($request);
        $goal = $this->objectives->find($userId, $id);
        $input = $request->validate([
            'reason' => ['required', 'string', 'min:3', 'max:1000'],
            'weight' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:100'],
            'key_results' => ['sometimes', 'array', 'max:20'],
            'key_results.*.id' => ['required', 'uuid'],
            'key_results.*.target_value' => ['sometimes', 'nullable', 'numeric'],
            'key_results.*.weight' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:100'],
        ]);

        return $this->ok($userId, $this->objectives->changeTarget($userId, $goal, $input));
    }

    public function close(Request $request, string $id): JsonResponse
    {
        $userId = $this->access->userId($request);
        $goal = $this->objectives->find($userId, $id);
        $input = $request->validate([
            'final_score' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:100'],
            'closing_comment' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ]);

        return $this->ok($userId, $this->objectives->close($userId, $goal, $input));
    }

    public function cancel(Request $request, string $id): JsonResponse
    {
        $userId = $this->access->userId($request);
        $goal = $this->objectives->find($userId, $id);
        $input = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:1000']]);

        return $this->ok($userId, $this->objectives->cancel($userId, $goal, (string) $input['reason']));
    }

    public function addKeyResult(Request $request, string $id): JsonResponse
    {
        $userId = $this->access->userId($request);
        $goal = $this->objectives->find($userId, $id);
        $input = $request->validate($this->keyResultRules(true));
        $kr = $this->objectives->addKeyResult($userId, $goal, $input);

        return response()->json(['data' => $this->objectives->keyResultView($kr), 'meta' => ['objective' => $this->objectives->view($userId, $goal->refresh())]], 201);
    }

    public function updateKeyResult(Request $request, string $id, string $keyResultId): JsonResponse
    {
        $userId = $this->access->userId($request);
        $goal = $this->objectives->find($userId, $id);
        $input = $request->validate($this->keyResultRules(false));
        $kr = $this->objectives->updateKeyResult($userId, $goal, $keyResultId, $input);

        return response()->json(['data' => $this->objectives->keyResultView($kr), 'meta' => ['objective' => $this->objectives->view($userId, $goal->refresh())]]);
    }

    public function checkIns(Request $request, string $id): JsonResponse
    {
        $userId = $this->access->userId($request);

        return response()->json(['data' => $this->objectives->checkIns($this->objectives->find($userId, $id))]);
    }

    public function checkIn(Request $request, string $id): JsonResponse
    {
        $userId = $this->access->userId($request);
        $goal = $this->objectives->find($userId, $id);
        $input = $request->validate([
            'key_result_id' => ['required', 'uuid'],
            'value' => ['sometimes', 'nullable', 'numeric'],
            'milestones' => ['sometimes', 'array', 'max:50'],
            'milestones.*.title' => ['sometimes', 'string', 'max:240'],
            'milestones.*.done' => ['sometimes', 'boolean'],
            'confidence' => ['sometimes', 'nullable', 'in:low,medium,high'],
            'comment' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'evidence_url' => ['sometimes', 'nullable', 'url', 'max:500'],
            'evidence_document_id' => ['sometimes', 'nullable', 'uuid'],
        ]);
        $result = $this->objectives->checkIn($userId, $goal, $input);

        return response()->json(['data' => ['check_in_id' => $result['check_in_id'], 'objective' => $this->objectives->view($userId, $result['objective'])]], 201);
    }

    public function tree(Request $request): JsonResponse
    {
        $input = $request->validate(['cycle_id' => ['required', 'uuid']]);
        $tree = $this->objectives->tree($this->access->userId($request), (string) $input['cycle_id']);

        return response()->json(['data' => $tree['nodes'], 'meta' => ['unaligned' => $tree['unaligned']]]);
    }

    public function dashboard(Request $request): JsonResponse
    {
        $input = $request->validate(['cycle_id' => ['required', 'uuid'], 'org_unit_id' => ['sometimes', 'nullable', 'uuid']]);
        $board = $this->objectives->dashboard($this->access->userId($request), (string) $input['cycle_id'], $input['org_unit_id'] ?? null);

        return response()->json(['data' => $board['units'], 'meta' => ['totals' => $board['totals'], 'stale' => $board['stale']]]);
    }

    public function mine(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->objectives->mine($this->access->userId($request))]);
    }

    private function ok(string $userId, Objective $goal): JsonResponse
    {
        return response()->json(['data' => $this->objectives->view($userId, $goal, true)]);
    }

    /**
     * @return array<string, array<int, string>>
     */
    private function rules(bool $creating): array
    {
        $req = $creating ? 'required' : 'sometimes';

        return [
            'goal_cycle_id' => [$req, 'uuid'],
            'level' => [$req, 'in:company,org_unit,individual'],
            'owner_employment_id' => ['sometimes', 'nullable', 'uuid'],
            'org_unit_id' => ['sometimes', 'nullable', 'uuid'],
            'parent_goal_id' => ['sometimes', 'nullable', 'uuid'],
            'title' => [$req, 'string', 'min:3', 'max:240'],
            'description' => ['sometimes', 'nullable', 'string', 'max:4000'],
            'weight' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:100'],
            'visibility' => ['sometimes', 'in:public,team,private'],
            'starts_on' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'due_on' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'key_results' => ['sometimes', 'array', 'max:20'],
            'key_results.*.title' => ['required_with:key_results', 'string', 'max:240'],
            'key_results.*.metric_kind' => ['sometimes', 'in:number,percent,currency,boolean,milestone'],
            'key_results.*.start_value' => ['sometimes', 'nullable', 'numeric'],
            'key_results.*.target_value' => ['sometimes', 'nullable', 'numeric'],
            'key_results.*.unit' => ['sometimes', 'nullable', 'string', 'max:40'],
            'key_results.*.weight' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:100'],
            'key_results.*.milestones' => ['sometimes', 'array', 'max:50'],
        ];
    }

    /**
     * @return array<string, array<int, string>>
     */
    private function keyResultRules(bool $creating): array
    {
        return [
            'title' => [$creating ? 'required' : 'sometimes', 'string', 'max:240'],
            'metric_kind' => ['sometimes', 'in:number,percent,currency,boolean,milestone'],
            'start_value' => ['sometimes', 'nullable', 'numeric'],
            'target_value' => ['sometimes', 'nullable', 'numeric'],
            'unit' => ['sometimes', 'nullable', 'string', 'max:40'],
            'weight' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:100'],
            'milestones' => ['sometimes', 'array', 'max:50'],
            'milestones.*.title' => ['required_with:milestones', 'string', 'max:240'],
            'milestones.*.done' => ['sometimes', 'boolean'],
        ];
    }
}
