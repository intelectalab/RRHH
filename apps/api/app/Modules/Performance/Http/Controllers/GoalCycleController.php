<?php

namespace App\Modules\Performance\Http\Controllers;

use App\Modules\Performance\Application\Objectives;
use App\Modules\Performance\Application\PerformanceAccess;
use App\Modules\Performance\Infrastructure\Models\GoalCycle;
use App\Shared\Audit\AuditLogger;
use App\Shared\Exceptions\AyniException;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * OKR-1 · Ciclos de objetivos: fechas de definición, seguimiento y cierre; frecuencia de actualización (OKR-4),
 * aprobación del jefe y uso de pesos. Abrir y cerrar son acciones (regla 3); el cierre cierra los objetivos abiertos
 * y ya no admite avances (RN-OKR-05).
 */
final class GoalCycleController
{
    private const STATUSES = ['draft', 'active', 'closed'];

    public function __construct(
        private readonly Objectives $objectives,
        private readonly PerformanceAccess $access,
        private readonly AuditLogger $audit,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $input = $request->validate(['filter' => ['sometimes', 'array'], 'filter.status' => ['sometimes', 'string', 'max:40']]);
        $statuses = isset($input['filter']['status']) ? explode(',', (string) $input['filter']['status']) : [];
        if (array_diff($statuses, self::STATUSES) !== []) {
            throw new AyniException('invalid_filter', 400, (string) trans('performance.cycles.invalid_filter'));
        }
        $rows = GoalCycle::query()->when($statuses !== [], fn ($q) => $q->whereIn('status', $statuses))->orderByDesc('starts_on')->get();

        return response()->json(['data' => $rows->map(fn (GoalCycle $c): array => $this->view($c))->values()->all(), 'meta' => ['total' => $rows->count()]]);
    }

    public function store(Request $request): JsonResponse
    {
        $input = $this->validated($request, true);
        $cycle = new GoalCycle;
        $cycle->fill($input + ['status' => 'draft'])->save();
        $this->audit->record('performance.goal_cycle.created', 'goal_cycle', (string) $cycle->id, null, $this->view($cycle));

        return response()->json(['data' => $this->view($cycle->refresh())], 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $cycle = $this->find($id);
        if ($cycle->status === 'closed') {
            throw new AyniException('invalid_transition', 409, (string) trans('performance.cycles.closed'));
        }
        $input = $this->validated($request, false);
        $before = $this->view($cycle);
        $cycle->fill($input);
        $this->assertDates((string) $cycle->starts_on, (string) $cycle->ends_on, $cycle->definition_ends_on === null ? null : (string) $cycle->definition_ends_on);
        $cycle->save();
        $this->audit->record('performance.goal_cycle.updated', 'goal_cycle', (string) $cycle->id, $before, $this->view($cycle));

        return response()->json(['data' => $this->view($cycle->refresh())]);
    }

    public function activate(Request $request, string $id): JsonResponse
    {
        $cycle = $this->find($id);
        if ($cycle->status !== 'draft') {
            throw new AyniException('invalid_transition', 409, (string) trans('performance.cycles.not_draft'));
        }
        $cycle->status = 'active';
        $cycle->save();
        $this->audit->record('performance.goal_cycle.activate', 'goal_cycle', (string) $cycle->id, ['status' => 'draft'], ['status' => 'active']);

        return response()->json(['data' => $this->view($cycle->refresh())]);
    }

    public function close(Request $request, string $id): JsonResponse
    {
        $cycle = $this->find($id);
        if ($cycle->status !== 'active') {
            throw new AyniException('invalid_transition', 409, (string) trans('performance.cycles.not_active'));
        }
        $userId = $this->access->userId($request);
        DB::transaction(fn () => $this->objectives->closeCycle($userId, $cycle));
        $this->audit->record('performance.goal_cycle.close', 'goal_cycle', (string) $cycle->id, ['status' => 'active'], ['status' => 'closed']);

        return response()->json(['data' => $this->view($cycle->refresh())]);
    }

    private function find(string $id): GoalCycle
    {
        abort_unless(preg_match('/^[0-9a-f-]{36}$/i', $id) === 1, 404);
        $cycle = GoalCycle::query()->whereKey($id)->first();
        abort_unless($cycle instanceof GoalCycle, 404);

        return $cycle;
    }

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request, bool $creating): array
    {
        $req = $creating ? 'required' : 'sometimes';
        $input = $request->validate([
            'name' => [$req, 'string', 'max:120'],
            'starts_on' => [$req, 'date_format:Y-m-d'],
            'ends_on' => [$req, 'date_format:Y-m-d'],
            'definition_ends_on' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'checkin_frequency_days' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:180'],
            'requires_approval' => ['sometimes', 'boolean'],
            'uses_weights' => ['sometimes', 'boolean'],
        ]);
        if ($creating) {
            $this->assertDates((string) $input['starts_on'], (string) $input['ends_on'], $input['definition_ends_on'] ?? null);
        }

        return $input;
    }

    private function assertDates(string $from, string $to, ?string $definition): void
    {
        $from = substr($from, 0, 10);
        $to = substr($to, 0, 10);
        if ($to < $from || ($definition !== null && (substr($definition, 0, 10) < $from || substr($definition, 0, 10) > $to))) {
            throw new AyniException('validation_failed', 422, (string) trans('performance.cycles.invalid_dates'));
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function view(GoalCycle $c): array
    {
        $stats = DB::table('goals')->where('goal_cycle_id', $c->id)->whereNull('deleted_at')->where('status', '!=', 'cancelled')
            ->selectRaw('count(*) as n, coalesce(round(avg(progress_pct), 2), 0) as avg')->first();

        return [
            'id' => (string) $c->id,
            'name' => (string) $c->name,
            'starts_on' => substr((string) $c->starts_on, 0, 10),
            'ends_on' => substr((string) $c->ends_on, 0, 10),
            'definition_ends_on' => $c->definition_ends_on === null ? null : substr((string) $c->definition_ends_on, 0, 10),
            'checkin_frequency_days' => $c->checkin_frequency_days === null ? null : (int) $c->checkin_frequency_days,
            'effective_checkin_frequency_days' => $this->objectives->frequency($c, null),
            'requires_approval' => (bool) $c->requires_approval,
            'uses_weights' => (bool) $c->uses_weights,
            'status' => (string) $c->status,
            'objectives' => (int) ($stats->n ?? 0),
            'avg_progress_pct' => (string) ($stats->avg ?? '0'),
            'closed_at' => $c->closed_at === null ? null : CarbonImmutable::parse($c->closed_at)->toIso8601String(),
            'created_at' => $c->created_at === null ? null : CarbonImmutable::parse($c->created_at)->toIso8601String(),
        ];
    }
}
