<?php

namespace App\Modules\Scheduling\Http\Controllers;

use App\Modules\Scheduling\Application\ScheduleResolver;
use App\Modules\Scheduling\Application\ShiftPlanner;
use App\Modules\Scheduling\Domain\ShiftAssignmentStateMachine;
use App\Modules\Scheduling\Infrastructure\Models\ShiftAssignment;
use App\Shared\Exceptions\AyniException;
use App\Shared\Exceptions\InvalidFilterException;
use App\Shared\Exceptions\InvalidTransitionException;
use App\Shared\Permissions\DataScope;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * TUR-4 · TUR-5 · TUR-6 · Planificación de turnos: planificador, asignación uno a uno, en bloque y copia de un
 * periodo (borradores), publicación con aviso y cambios posteriores con historial. Todo con el alcance del
 * permiso de quien planifica (el jefe, su equipo).
 */
final class ShiftAssignmentController
{
    use ResolvesScheduling;

    public function __construct(
        private readonly ShiftPlanner $planner,
        private readonly ScheduleResolver $resolver,
        private readonly ShiftAssignmentStateMachine $machine,
        private readonly DataScope $dataScope,
    ) {}

    protected function scope(): DataScope
    {
        return $this->dataScope;
    }

    public function index(Request $request): JsonResponse
    {
        $v = Validator::make($request->query(), [
            'filter' => ['sometimes', 'array:employment_id,status,shift_id'],
            'filter.employment_id' => ['sometimes', 'uuid'],
            'filter.status' => ['sometimes', Rule::in(['planned', 'published', 'changed', 'cancelled'])],
            'filter.shift_id' => ['sometimes', 'uuid'],
            'from' => ['required'], 'to' => ['required'],
        ]);
        if ($v->fails()) {
            throw new InvalidFilterException((string) trans('errors.invalid_filter'), ['from', 'to', 'employment_id', 'status', 'shift_id']);
        }
        [$from, $to] = $this->range($request);
        $query = ShiftAssignment::query()->whereBetween('work_date', [$from, $to]);
        foreach (['employment_id', 'status', 'shift_id'] as $f) {
            if (is_string($value = $request->input('filter.'.$f))) {
                $query->where($f, $value);
            }
        }
        $this->dataScope->applyEmployment($query, $request, 'time.shift_assignments.view');
        $rows = array_map(fn (ShiftAssignment $a) => $this->planner->present($a), array_values($query->orderBy('work_date')->limit(5000)->get()->all()));

        return response()->json(['data' => $rows, 'meta' => ['per_page' => max(1, count($rows)), 'next_cursor' => null]]);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        return response()->json(['data' => $this->planner->present($this->find($request, $id, 'time.shift_assignments.view'))]);
    }

    /** Planifica un día (borrador). Si ese día ya tiene un turno publicado, 409: se cambia desde ese turno. */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'employment_id' => ['required', 'uuid'],
            'date' => ['required', 'date_format:Y-m-d'],
            'shift_id' => ['nullable', 'required_without:is_rest_day', 'uuid'],
            'is_rest_day' => ['sometimes', 'boolean'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:500'],
        ]);
        $employmentId = $this->employmentInScope($request, $data['employment_id'], 'time.shift_assignments.create');
        $shiftId = ($data['is_rest_day'] ?? false) ? null : ($data['shift_id'] ?? null);
        $existing = ShiftAssignment::query()->where('employment_id', $employmentId)->where('work_date', $data['date'])->first();
        if ($existing !== null && ShiftAssignmentStateMachine::inForce($existing->status)) {
            throw new AyniException('conflict', 409, (string) trans('scheduling.assignment_published'), [], ['reason' => 'assignment_published', 'shift_assignment_id' => $existing->id]);
        }
        $result = $this->planner->plan([['employment_id' => $employmentId, 'date' => $data['date'], 'shift_id' => $shiftId]], true, $this->userId($request), $data['notes'] ?? null);
        if ($result['blocked'] !== []) {
            throw ShiftPlanner::blocked($result['blocked']);
        }
        $assignment = ShiftAssignment::query()->findOrFail($result['ids'][0]);

        return response()->json(['data' => $this->planner->present($assignment), 'meta' => ['warnings' => $result['warnings']]], 201);
    }

    /** Cambia el turno: borrador se edita; publicado queda «changed» con aviso y auditoría (RN-TUR-05). */
    public function update(Request $request, string $id): JsonResponse
    {
        $assignment = $this->find($request, $id, 'time.shift_assignments.update');
        // El estado no se cambia por PATCH (regla 3): status se ignora.
        $data = $request->validate([
            'shift_id' => ['nullable', 'required_without:is_rest_day', 'uuid'],
            'is_rest_day' => ['sometimes', 'boolean'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:500'],
            'reason' => ['sometimes', 'nullable', 'string', 'max:500'],
        ]);
        if ($assignment->status === 'cancelled') {
            throw new InvalidTransitionException($assignment->status, $this->machine->allowedActions($assignment->status));
        }
        $shiftId = ($data['is_rest_day'] ?? false) ? null : ($data['shift_id'] ?? null);
        $result = $this->planner->change($assignment, $shiftId, $data['notes'] ?? null, $data['reason'] ?? null, $this->userId($request));

        return response()->json(['data' => $this->planner->present($result['assignment']), 'meta' => ['warnings' => $result['warnings']]]);
    }

    /** Retira el turno (cancelado; nunca se borra). Si estaba publicado, se avisa al trabajador. */
    public function destroy(Request $request, string $id): Response
    {
        $assignment = $this->find($request, $id, 'time.shift_assignments.delete');
        $this->planner->cancel($assignment, is_string($r = $request->input('reason')) ? $r : null);

        return response()->noContent();
    }

    public function publish(Request $request, string $id): JsonResponse
    {
        $assignment = $this->find($request, $id, 'time.shift_assignments.publish');
        $this->machine->getNextState($assignment->status, ShiftAssignmentStateMachine::PUBLISH);
        $this->planner->publish(collect([$assignment]), $this->userId($request));

        return response()->json(['data' => $this->planner->present($assignment->refresh())]);
    }

    /** Publica todos los borradores del rango para las personas indicadas (o de la unidad o sede). */
    public function publishRange(Request $request): JsonResponse
    {
        $data = $this->targetRules($request);
        [$from, $to] = $this->range($request);
        $people = $this->targetEmployments($request, $data, 'time.shift_assignments.publish', $from);
        $drafts = ShiftAssignment::query()->whereIn('employment_id', $people)->whereBetween('work_date', [$from, $to])->where('status', 'planned')->orderBy('work_date')->get();
        $result = $this->planner->publish($drafts, $this->userId($request));

        return response()->json(['data' => $result + ['from' => $from, 'to' => $to]]);
    }

    /**
     * Asignación masiva (TUR-5): un turno (o descanso) a un grupo en un rango, opcionalmente solo ciertos días de
     * la semana. Sin confirm informa personas, días y conflictos; con confirm=true lo deja en borrador.
     */
    public function bulk(Request $request): JsonResponse
    {
        $data = $this->targetRules($request) + $request->validate([
            'shift_id' => ['nullable', 'required_without:is_rest_day', 'uuid'],
            'is_rest_day' => ['sometimes', 'boolean'],
            'weekdays' => ['sometimes', 'array'],
            'weekdays.*' => ['integer', 'min:1', 'max:7'],
            'confirm' => ['sometimes', 'boolean'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:500'],
        ]);
        [$from, $to] = $this->range($request);
        $people = $this->targetEmployments($request, $data, 'time.shift_assignments.create', $from);
        $shiftId = ($data['is_rest_day'] ?? false) ? null : ($data['shift_id'] ?? null);
        $weekdays = array_map('intval', (array) ($data['weekdays'] ?? []));
        $items = [];
        foreach ($people as $employmentId) {
            foreach (ShiftPlanner::dates($from, $to) as $date) {
                if ($weekdays === [] || in_array(CarbonImmutable::parse($date)->dayOfWeekIso, $weekdays, true)) {
                    $items[] = ['employment_id' => $employmentId, 'date' => $date, 'shift_id' => $shiftId];
                }
            }
        }
        $confirm = (bool) ($data['confirm'] ?? false);
        $result = $this->planner->plan($items, $confirm, $this->userId($request), $data['notes'] ?? null);

        return response()->json(['data' => $result + ['confirmed' => $confirm]]);
    }

    /** Copia lo planificado de un periodo anterior al periodo destino (en borrador), con la misma vista previa. */
    public function copy(Request $request): JsonResponse
    {
        $data = $this->targetRules($request, ['source_from', 'source_to']) + $request->validate([
            'target_from' => ['required', 'date_format:Y-m-d'],
            'confirm' => ['sometimes', 'boolean'],
        ]);
        [$sourceFrom, $sourceTo] = $this->range($request, 'source_from', 'source_to');
        $offset = (int) CarbonImmutable::parse($sourceFrom)->diffInDays(CarbonImmutable::parse($data['target_from']), false);
        if ($offset <= 0) {
            throw new AyniException('validation_failed', 422, (string) trans('validation.after', ['attribute' => 'target_from', 'date' => 'source_from']),
                [['field' => 'target_from', 'rule' => 'after', 'message' => (string) trans('validation.after', ['attribute' => 'target_from', 'date' => 'source_from'])]]);
        }
        $people = $this->targetEmployments($request, $data, 'time.shift_assignments.create', $data['target_from']);
        $source = ShiftAssignment::query()->whereIn('employment_id', $people)->whereBetween('work_date', [$sourceFrom, $sourceTo])
            ->where('status', '<>', 'cancelled')->orderBy('work_date')->get();
        $items = array_values($source->map(fn (ShiftAssignment $a): array => [
            'employment_id' => $a->employment_id,
            'date' => CarbonImmutable::parse($a->work_date)->addDays($offset)->toDateString(),
            'shift_id' => $a->shift_id,
            'shift_pattern_id' => $a->shift_pattern_id,
        ])->all());
        $confirm = (bool) ($data['confirm'] ?? false);
        $result = $this->planner->plan($items, $confirm, $this->userId($request));

        return response()->json(['data' => $result + ['confirmed' => $confirm]]);
    }

    /** Planificador (TUR-4): personas × días con turnos, ausencias, feriados, alertas, horas y cobertura. */
    public function board(Request $request): JsonResponse
    {
        $v = Validator::make($request->query(), [
            'from' => ['required'], 'to' => ['required'],
            'filter' => ['sometimes', 'array:org_unit_id,site_id,employment_id'],
            'filter.org_unit_id' => ['sometimes', 'uuid'],
            'filter.site_id' => ['sometimes', 'uuid'],
            'filter.employment_id' => ['sometimes', 'uuid'],
        ]);
        if ($v->fails()) {
            throw new InvalidFilterException((string) trans('errors.invalid_filter'), ['from', 'to', 'org_unit_id', 'site_id', 'employment_id']);
        }
        [$from, $to] = $this->range($request);
        $unit = $request->input('filter.org_unit_id');
        $target = ['org_unit_id' => $unit, 'site_id' => $request->input('filter.site_id')];
        if (is_string($e = $request->input('filter.employment_id'))) {
            $target = ['employment_ids' => [$e]];
        }
        $people = array_filter($target) === [] ? $this->allInScope($request, $from) : $this->targetEmployments($request, $target, 'time.shift_assignments.view', $from);
        $board = $this->planner->board(array_slice($people, 0, 300), $from, $to, is_string($unit) ? $unit : null, $this->resolver);

        return response()->json(['data' => $board['rows'], 'meta' => ['per_page' => max(1, count($board['rows'])), 'next_cursor' => null,
            'from' => $from, 'to' => $to, 'coverage' => $board['coverage'], 'warnings' => $board['warnings'], 'truncated' => count($people) > 300]]);
    }

    /**
     * @param  list<string>  $range
     * @return array<string, mixed>
     */
    private function targetRules(Request $request, array $range = ['from', 'to']): array
    {
        return $request->validate([
            $range[0] => ['required', 'date_format:Y-m-d'],
            $range[1] => ['required', 'date_format:Y-m-d'],
            'employment_ids' => ['sometimes', 'array', 'max:500'],
            'employment_ids.*' => ['uuid'],
            'org_unit_id' => ['sometimes', 'nullable', 'uuid'],
            'site_id' => ['sometimes', 'nullable', 'uuid'],
        ]);
    }

    /**
     * Sin filtro: las relaciones vigentes del alcance del usuario.
     *
     * @return list<string>
     */
    private function allInScope(Request $request, string $date): array
    {
        $q = DB::table('employments as e')->whereNull('e.deleted_at')->whereIn('e.status', ['active', 'suspended', 'terminating'])
            ->where('e.hire_date', '<=', $date);
        $this->dataScope->applyEmployment($q, $request, 'time.shift_assignments.view', 'e.id');

        /** @var list<string> */
        return $q->orderBy('e.employee_code')->limit(301)->pluck('e.id')->map(fn ($id) => (string) $id)->values()->all();
    }

    private function find(Request $request, string $id, string $permission): ShiftAssignment
    {
        $assignment = $this->findOr404(ShiftAssignment::class, $id);
        $this->employmentInScope($request, $assignment->employment_id, $permission);

        return $assignment;
    }
}
