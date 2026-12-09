<?php

namespace App\Modules\Performance\Http\Controllers;

use App\Modules\Performance\Application\CompetencyGaps;
use App\Modules\Performance\Application\PerformanceAccess;
use App\Shared\Exceptions\AyniException;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * CMP-4 · Niveles observados de competencia y brechas frente al perfil del puesto (RN-CMP-02, RN-CMP-03). El jefe
 * registra niveles de su equipo (fuente «manager» o «assessment»); la evaluación de desempeño los registra por el puerto
 * CompetencyLevels con fuente «review». Ver niveles de otras personas exige performance.competencies.view_levels.
 */
final class CompetencyLevelController
{
    public function __construct(
        private readonly CompetencyGaps $gaps,
        private readonly PerformanceAccess $access,
    ) {}

    public function record(Request $request, string $employmentId): JsonResponse
    {
        $userId = $this->access->userId($request);
        $this->assertEmployment($employmentId);
        if (in_array($employmentId, $this->access->ownEmployments($userId), true) || ! $this->access->reaches($userId, 'performance.skills.validate', $employmentId, false)) {
            abort(404);
        }
        $input = $request->validate([
            'competency_id' => ['required', 'uuid'],
            'level' => ['required', 'numeric', 'min:0.5', 'max:20'],
            'assessed_on' => ['sometimes', 'date_format:Y-m-d'],
            'source' => ['sometimes', 'in:manager,assessment'],
            'comment' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ]);
        $assessedOn = (string) ($input['assessed_on'] ?? CarbonImmutable::now()->toDateString());
        if ($assessedOn > CarbonImmutable::now()->toDateString()) {
            throw new AyniException('validation_failed', 422, (string) trans('performance.competencies.future_date'));
        }
        $id = $this->gaps->record($employmentId, (string) $input['competency_id'], (string) $input['level'], (string) ($input['source'] ?? 'manager'), $assessedOn, $userId, null, $input['comment'] ?? null);

        return response()->json(['data' => ['id' => $id] + $this->gaps->forEmployment($employmentId)], 201);
    }

    public function forEmployment(Request $request, string $employmentId): JsonResponse
    {
        $userId = $this->access->userId($request);
        $this->assertEmployment($employmentId);
        abort_unless($this->access->reaches($userId, 'performance.competencies.view_levels', $employmentId), 404);

        return response()->json(['data' => $this->gaps->forEmployment($employmentId) + ['employment_id' => $employmentId, 'person_name' => $this->access->personName($employmentId)]]);
    }

    /**
     * CMP-4 · Brechas por competencia del equipo (alcance del usuario) o de una unidad.
     */
    public function aggregate(Request $request): JsonResponse
    {
        $input = $request->validate(['org_unit_id' => ['sometimes', 'nullable', 'uuid']]);
        $userId = $this->access->userId($request);
        $today = now()->toDateString();
        $query = DB::table('employments as e')->whereNull('e.deleted_at')->whereIn('e.status', ['active', 'suspended']);
        $scope = $this->access->scope($userId, 'performance.competencies.view_levels');
        if ($scope !== null) {
            [$sql, $bindings] = $scope;
            $query->whereRaw("e.id IN ({$sql})", $bindings);
        }
        if (isset($input['org_unit_id'])) {
            $query->whereIn('e.id', DB::table('employment_assignments')->where('org_unit_id', $input['org_unit_id'])->where('valid_from', '<=', $today)
                ->where(fn ($q) => $q->whereNull('valid_to')->orWhere('valid_to', '>=', $today))->select('employment_id'));
        }
        $employments = array_values($query->limit(500)->pluck('e.id')->map(fn ($id): string => (string) $id)->all());

        return response()->json(['data' => $this->gaps->aggregate($employments), 'meta' => ['people' => count($employments)]]);
    }

    private function assertEmployment(string $employmentId): void
    {
        abort_unless(preg_match('/^[0-9a-f-]{36}$/i', $employmentId) === 1, 404);
        abort_unless(DB::table('employments')->where('id', $employmentId)->whereNull('deleted_at')->exists(), 404);
    }
}
