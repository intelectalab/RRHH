<?php

namespace App\Modules\Compensation\Http\Controllers;

use App\Modules\Compensation\Application\CompensationAccess;
use App\Modules\Compensation\Application\ReviewCycles;
use App\Shared\Permissions\SensitiveFields;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * COM-4 · COM-5 · COM-6 · Campañas de revisión salarial (esquema CompensationCycle, ME-29). Las transiciones son
 * acciones (regla 3); el presupuesto es un campo sensible (SEG-9).
 */
final class ReviewCycleController
{
    public function __construct(
        private readonly ReviewCycles $cycles,
        private readonly CompensationAccess $access,
        private readonly SensitiveFields $sensitive,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $input = $request->validate([
            'filter' => ['sometimes', 'array'],
            'filter.status' => ['sometimes', 'string', 'max:200'],
            'filter.legal_entity_id' => ['sometimes', 'uuid'],
            'filter.fiscal_year' => ['sometimes', 'integer'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:200'],
        ]);
        $userId = $this->access->userId($request);
        $f = $input['filter'] ?? [];
        $q = DB::table('compensation_review_cycles')->whereNull('deleted_at')
            ->when(isset($f['status']), fn ($w) => $w->whereIn('status', explode(',', (string) $f['status'])))
            ->when(isset($f['legal_entity_id']), fn ($w) => $w->where('legal_entity_id', $f['legal_entity_id']))
            ->when(isset($f['fiscal_year']), fn ($w) => $w->where('fiscal_year', $f['fiscal_year']));
        $total = (clone $q)->count();
        $perPage = (int) ($input['per_page'] ?? 50);
        $page = (int) ($input['page'] ?? 1);
        $rows = $q->orderByDesc('fiscal_year')->orderByDesc('created_at')->forPage($page, $perPage)->get()
            ->map(fn (\stdClass $c): array => $this->cycles->presentCycle($c))->all();

        return response()->json(['data' => $this->sensitive->presentMany('CompensationCycle', array_values($rows), $this->access->permissions($userId)),
            'meta' => ['total' => $total, 'page' => $page, 'per_page' => $perPage]]);
    }

    public function store(Request $request): JsonResponse
    {
        $input = $request->validate($this->rules(true));
        $userId = $this->access->userId($request);

        return $this->one($userId, $this->cycles->create($input, $userId), 201);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        return $this->one($this->access->userId($request), $this->cycles->find($id));
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $userId = $this->access->userId($request);
        $cycle = $this->cycles->find($id);
        $input = $request->validate($this->rules(false));
        unset($input['status']);

        return $this->one($userId, $this->cycles->update($cycle, $input));
    }

    public function budgets(Request $request, string $id): JsonResponse
    {
        $userId = $this->access->userId($request);
        $cycle = $this->cycles->find($id);
        $input = $request->validate([
            'budgets' => ['required', 'array', 'min:1', 'max:500'],
            'budgets.*.org_unit_id' => ['required', 'uuid', 'distinct'],
            'budgets.*.budget' => ['required', 'array'],
            'budgets.*.budget.amount' => ['required', 'numeric', 'min:0'],
            'budgets.*.budget.currency' => ['sometimes', 'string', 'size:3'],
            'budgets.*.manager_user_id' => ['sometimes', 'nullable', 'uuid'],
        ]);
        $this->cycles->setBudgets($cycle, array_values($input['budgets']));

        return $this->status($userId, $cycle);
    }

    public function budgetStatus(Request $request, string $id): JsonResponse
    {
        return $this->status($this->access->userId($request), $this->cycles->find($id));
    }

    /** COM-4 · El equipo del jefe en la campaña (o todo el alcance de RRHH) con desempeño, banda y presupuesto. */
    public function team(Request $request, string $id): JsonResponse
    {
        $userId = $this->access->userId($request);
        $cycle = $this->cycles->find($id);
        $input = $request->validate(['org_unit_id' => ['sometimes', 'uuid']]);
        $q = DB::table('compensation_review_proposals')->where('compensation_review_cycle_id', $cycle->id)
            ->when(isset($input['org_unit_id']), fn ($w) => $w->where('org_unit_id', $input['org_unit_id']));
        if (! $this->access->organizationWide($userId, 'compensation.proposals.view')) {
            $q->where(function ($w) use ($userId): void {
                $w->where('manager_user_id', $userId);
                $scope = DB::table('employments')->select('id');
                $this->access->applyScope($scope, $userId, 'compensation.proposals.view', 'id');
                $w->orWhereIn('employment_id', $scope);
            });
        }
        $own = $this->access->ownEmployments($userId);
        $rows = $q->whereNotIn('employment_id', $own)->get()->map(fn (\stdClass $p): array => $this->cycles->presentProposal($p))->all();
        $budget = $this->cycles->budgetStatus($cycle);
        $units = array_values(array_unique(array_filter(array_column($rows, 'org_unit_id'))));
        $budget['units'] = array_values(array_filter($budget['units'], fn (array $u): bool => in_array($u['org_unit_id'], $units, true)));
        $perms = $this->access->permissions($userId);

        return response()->json(['data' => [
            'cycle' => $this->sensitive->present('CompensationCycle', $this->cycles->presentCycle($cycle), $perms),
            'proposals' => $this->sensitive->presentMany('CompensationProposal', array_values($rows), $perms),
            'budget' => $perms->has('compensation.proposals.view') ? $budget['units'] : [],
        ]]);
    }

    public function launch(Request $request, string $id): JsonResponse
    {
        $userId = $this->access->userId($request);

        return $this->one($userId, $this->cycles->launch($this->cycles->find($id), $userId));
    }

    public function closeProposals(Request $request, string $id): JsonResponse
    {
        $userId = $this->access->userId($request);

        return $this->one($userId, $this->cycles->closeProposals($this->cycles->find($id), $userId));
    }

    public function sendToFinance(Request $request, string $id): JsonResponse
    {
        $userId = $this->access->userId($request);
        $input = $request->validate(['comment' => ['sometimes', 'nullable', 'string', 'max:1000']]);

        return $this->one($userId, $this->cycles->sendToFinance($this->cycles->find($id), $userId, $input['comment'] ?? null));
    }

    public function approve(Request $request, string $id): JsonResponse
    {
        $userId = $this->access->userId($request);
        $input = $request->validate([
            'comment' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'confirm_out_of_band' => ['sometimes', 'boolean'],
        ]);

        return $this->one($userId, $this->cycles->approve($this->cycles->find($id), $userId, $input['comment'] ?? null, (bool) ($input['confirm_out_of_band'] ?? false)));
    }

    public function returnToProposals(Request $request, string $id): JsonResponse
    {
        $userId = $this->access->userId($request);
        // Primero el recurso (404 si es de otra organización), luego la validación.
        $cycle = $this->cycles->find($id);
        $input = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:1000']]);

        return $this->one($userId, $this->cycles->returnToProposals($cycle, $userId, (string) $input['reason']));
    }

    public function apply(Request $request, string $id): JsonResponse
    {
        $userId = $this->access->userId($request);

        return $this->one($userId, $this->cycles->apply($this->cycles->find($id), $userId));
    }

    public function cancel(Request $request, string $id): JsonResponse
    {
        $userId = $this->access->userId($request);
        $cycle = $this->cycles->find($id);
        $input = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:1000']]);

        return $this->one($userId, $this->cycles->cancel($cycle, $userId, (string) $input['reason']));
    }

    private function status(string $userId, \stdClass $cycle): JsonResponse
    {
        $data = $this->cycles->budgetStatus($cycle);
        if (! $this->access->has($userId, 'compensation.proposals.view')) {
            // Los montos del presupuesto revelan aumentos: sin permiso sobre las propuestas solo se ve si hay exceso.
            $data['units'] = array_map(fn (array $u): array => array_intersect_key($u, array_flip(['org_unit_id', 'org_unit_name', 'exceeded', 'proposals_over_budget'])), $data['units']);
            $data['total'] = ['exceeded' => $data['total']['exceeded']];
        } else {
            $this->access->logAccess($userId, 'CompensationBudgetStatus', (string) $cycle->id, null, ['budget', 'proposed']);
        }

        return response()->json(['data' => $data]);
    }

    private function one(string $userId, \stdClass $cycle, int $status = 200): JsonResponse
    {
        return response()->json(['data' => $this->sensitive->present('CompensationCycle', $this->cycles->presentCycle($cycle), $this->access->permissions($userId))], $status);
    }

    /**
     * @return array<string, mixed>
     */
    private function rules(bool $creating): array
    {
        $req = $creating ? 'required' : 'sometimes';

        return [
            'name' => [$req, 'string', 'min:3', 'max:150'],
            'fiscal_year' => [$req, 'integer', 'min:2000', 'max:2100'],
            'legal_entity_id' => [$creating ? 'required' : 'prohibited', 'uuid'],
            'effective_on' => [$req, 'date_format:Y-m-d'],
            'proposals_due_on' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'budget' => ['sometimes', 'nullable', 'array'],
            'budget.amount' => ['required_with:budget', 'numeric', 'min:0'],
            'budget.currency' => ['required_with:budget', 'string', 'size:3'],
            'budget_pct' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:100'],
            'guidelines' => ['sometimes', 'nullable', 'array'],
            'population_filters' => ['sometimes', 'nullable', 'array'],
            'population_filters.org_unit_ids' => ['sometimes', 'array'],
            'population_filters.org_unit_ids.*' => ['uuid'],
            'population_filters.site_ids' => ['sometimes', 'array'],
            'population_filters.site_ids.*' => ['uuid'],
            'population_filters.job_level_ids' => ['sometimes', 'array'],
            'population_filters.job_level_ids.*' => ['uuid'],
            'population_filters.min_tenure_days' => ['sometimes', 'integer', 'min:0', 'max:36500'],
            'status' => ['sometimes'],
        ];
    }
}
