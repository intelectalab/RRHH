<?php

namespace App\Modules\Compensation\Http\Controllers;

use App\Modules\Compensation\Application\CompensationAccess;
use App\Modules\Compensation\Application\ReviewCycles;
use App\Modules\Compensation\Domain\ProposalStateMachine;
use App\Shared\Exceptions\AyniException;
use App\Shared\Permissions\SensitiveFields;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * COM-4 · COM-5 · Propuestas de incremento (esquema CompensationProposal). El jefe solo ve y propone sobre su equipo
 * (alcance en la consulta); sueldos, compa-ratio y desempeño son campos sensibles con registro de accesos.
 */
final class ProposalController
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
            'filter.cycle_id' => ['sometimes', 'uuid'],
            'filter.status' => ['sometimes', 'string', 'max:200'],
            'filter.org_unit_id' => ['sometimes', 'uuid'],
            'filter.exceeds_budget' => ['sometimes', 'in:0,1,true,false'],
            'filter.out_of_band' => ['sometimes', 'in:0,1,true,false'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:200'],
        ]);
        $userId = $this->access->userId($request);
        $perms = $this->access->permissions($userId);
        $this->sensitive->guardQuery('CompensationProposal', $request, $perms);
        $f = $input['filter'] ?? [];
        $q = $this->visible($userId)
            ->when(isset($f['cycle_id']), fn ($w) => $w->where('compensation_review_cycle_id', $f['cycle_id']))
            ->when(isset($f['status']), fn ($w) => $w->whereIn('status', explode(',', (string) $f['status'])))
            ->when(isset($f['org_unit_id']), fn ($w) => $w->where('org_unit_id', $f['org_unit_id']))
            ->when(isset($f['exceeds_budget']), fn ($w) => $w->where('exceeds_budget', in_array($f['exceeds_budget'], ['1', 'true'], true)))
            ->when(isset($f['out_of_band']), fn ($w) => $w->where('out_of_band', in_array($f['out_of_band'], ['1', 'true'], true)));
        $total = (clone $q)->count();
        $perPage = (int) ($input['per_page'] ?? 50);
        $page = (int) ($input['page'] ?? 1);
        $rows = $q->orderBy('created_at')->forPage($page, $perPage)->get()->map(fn (\stdClass $p): array => $this->cycles->presentProposal($p))->all();

        return response()->json(['data' => $this->sensitive->presentMany('CompensationProposal', array_values($rows), $perms, 'api', $this->persons($rows)),
            'meta' => ['total' => $total, 'page' => $page, 'per_page' => $perPage]]);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $userId = $this->access->userId($request);

        return $this->one($userId, $this->find($userId, $id));
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $userId = $this->access->userId($request);
        $p = $this->find($userId, $id);
        $input = $request->validate([
            'proposed' => ['sometimes', 'array'],
            'proposed.amount' => ['required_with:proposed', 'numeric', 'min:0'],
            'proposed.currency' => ['required_with:proposed', 'string', 'size:3'],
            'increase_pct' => ['sometimes', 'numeric', 'min:0', 'max:1000'],
            'reason' => ['sometimes', 'in:merit,promotion,market,equity,other'],
            'justification' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'comment' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'status' => ['prohibited'],
        ]);

        return $this->one($userId, $this->cycles->updateProposal($p, $input, $userId));
    }

    public function submit(Request $request, string $id): JsonResponse
    {
        $userId = $this->access->userId($request);
        $input = $request->validate(['comment' => ['sometimes', 'nullable', 'string', 'max:1000']]);

        return $this->one($userId, $this->cycles->submitProposal($this->find($userId, $id), $userId, $input['comment'] ?? null));
    }

    public function approve(Request $request, string $id): JsonResponse
    {
        $userId = $this->access->userId($request);
        $input = $request->validate(['comment' => ['sometimes', 'nullable', 'string', 'max:1000']]);

        return $this->one($userId, $this->cycles->decide($this->find($userId, $id), ProposalStateMachine::APPROVE, $userId, $input['comment'] ?? null));
    }

    public function reject(Request $request, string $id): JsonResponse
    {
        $userId = $this->access->userId($request);
        $proposal = $this->find($userId, $id);
        $input = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:1000']]);

        return $this->one($userId, $this->cycles->decide($proposal, ProposalStateMachine::REJECT, $userId, (string) $input['reason']));
    }

    public function events(Request $request, string $id): JsonResponse
    {
        $userId = $this->access->userId($request);

        return response()->json(['data' => $this->cycles->events($this->find($userId, $id))]);
    }

    public function comment(Request $request, string $id): JsonResponse
    {
        $userId = $this->access->userId($request);
        $p = $this->find($userId, $id);
        $input = $request->validate(['comment' => ['required', 'string', 'min:2', 'max:1000']]);
        $this->cycles->comment($p, $userId, (string) $input['comment']);

        return response()->json(['data' => $this->cycles->events($p)], 201);
    }

    private function visible(string $userId): Builder
    {
        $q = DB::table('compensation_review_proposals');
        if (! $this->access->organizationWide($userId, 'compensation.proposals.view')) {
            $q->where(function ($w) use ($userId): void {
                $w->where('manager_user_id', $userId);
                $scope = DB::table('employments')->select('id');
                $this->access->applyScope($scope, $userId, 'compensation.proposals.view', 'id');
                $w->orWhereIn('employment_id', $scope);
            });
        }
        // Nadie ve su propia propuesta en la campaña (RN-COM-06).
        $own = $this->access->ownEmployments($userId);
        if ($own !== []) {
            $q->whereNotIn('employment_id', $own);
        }

        return $q;
    }

    private function find(string $userId, string $id): \stdClass
    {
        $p = $this->visible($userId)->where('id', $id)->first();
        if ($p === null) {
            throw new AyniException('not_found', 404, (string) trans('compensation.proposals.not_found'));
        }

        return $p;
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<int, string|null>
     */
    private function persons(array $rows): array
    {
        $map = DB::table('employments')->whereIn('id', array_column($rows, 'employment_id'))->pluck('person_id', 'id');

        return array_map(fn (array $r): ?string => isset($map[$r['employment_id']]) ? (string) $map[$r['employment_id']] : null, array_values($rows));
    }

    private function one(string $userId, \stdClass $p): JsonResponse
    {
        $data = $this->cycles->presentProposal($p);

        return response()->json(['data' => $this->sensitive->present('CompensationProposal', $data, $this->access->permissions($userId), 'api', $this->access->personOfEmployment((string) $p->employment_id))]);
    }
}
