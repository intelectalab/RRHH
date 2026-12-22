<?php

namespace App\Modules\Scheduling\Http\Controllers;

use App\Modules\Scheduling\Application\ShiftPlanner;
use App\Modules\Scheduling\Application\ShiftSwaps;
use App\Modules\Scheduling\Domain\ShiftAssignmentStateMachine;
use App\Modules\Scheduling\Infrastructure\Models\ShiftAssignment;
use App\Modules\Scheduling\Infrastructure\Models\ShiftSwapRequest;
use App\Shared\Exceptions\AyniException;
use App\Shared\Exceptions\InvalidFilterException;
use App\Shared\Permissions\DataScope;
use App\Shared\Time\LocalDate;
use App\Shared\Time\ScheduledWork;
use App\Shared\Vigencia\EffectiveDated;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * TUR-6 · Portal «Mi horario» e intercambios de turno entre compañeros.
 *  - GET /me/schedule: lo que se espera de mí cada día (solo turnos publicados, RN-TUR-04).
 *  - GET /me/schedule/swap-candidates: compañeros de mi unidad con turno publicado distinto ese día.
 *  - Proponer, aceptar, declinar y retirar: time.shift_assignments.swap sobre lo propio. Aprobar o rechazar se
 *    hace en el centro de aprobaciones (flujo «shift_swap»).
 */
final class ShiftSwapController
{
    use ResolvesScheduling;

    public function __construct(
        private readonly ShiftSwaps $swaps,
        private readonly ShiftPlanner $planner,
        private readonly ScheduledWork $work,
        private readonly DataScope $dataScope,
    ) {}

    protected function scope(): DataScope
    {
        return $this->dataScope;
    }

    public function mySchedule(Request $request): JsonResponse
    {
        $request->query->set('from', $request->query('from', LocalDate::today()->startOfWeek()->toDateString()));
        $request->query->set('to', $request->query('to', LocalDate::today()->startOfWeek()->addDays(13)->toDateString()));
        [$from, $to] = $this->range($request);
        $employments = $this->ownEmployments($request);
        $days = [];
        foreach ($employments as $employmentId) {
            foreach (ShiftPlanner::dates($from, $to) as $date) {
                $day = $this->work->day($employmentId, $date);
                $shift = $day['shift_id'] === null ? null : $this->planner->shift($day['shift_id']);
                $days[] = [
                    'employment_id' => $employmentId, 'date' => $date, 'source' => $day['source'],
                    'shift_assignment_id' => $day['shift_assignment_id'], 'shift_id' => $day['shift_id'], 'shift_name' => $shift?->name, 'color' => $shift?->color,
                    'segments' => $day['segments'], 'expected_minutes' => $day['expected_minutes'], 'is_rest_day' => $day['is_rest_day'],
                    'is_holiday' => $day['is_holiday'], 'holiday_name' => $day['holiday_name'], 'attendance_expected' => $day['attendance_expected'],
                ];
            }
        }

        return response()->json(['data' => $days, 'meta' => ['per_page' => max(1, count($days)), 'next_cursor' => null, 'from' => $from, 'to' => $to]]);
    }

    /** Compañeros de la misma unidad con un turno publicado distinto ese día (sin datos más allá del turno). */
    public function candidates(Request $request): JsonResponse
    {
        $v = Validator::make($request->query(), ['shift_assignment_id' => ['required', 'uuid']]);
        if ($v->fails()) {
            throw new InvalidFilterException((string) trans('errors.invalid_filter'), ['shift_assignment_id']);
        }
        $mine = $this->findOr404(ShiftAssignment::class, (string) $request->query('shift_assignment_id'));
        $this->employmentInScope($request, $mine->employment_id, 'time.shift_assignments.swap');
        $unit = DB::table('employment_assignments')->where('employment_id', $mine->employment_id)->whereNull('deleted_at');
        EffectiveDated::applyAsOf($unit, $mine->work_date);
        $orgUnit = $unit->value('org_unit_id');
        $peers = DB::table('employment_assignments')->where('org_unit_id', $orgUnit)->whereNull('deleted_at')->where('employment_id', '<>', $mine->employment_id)->select('employment_id');
        EffectiveDated::applyAsOf($peers, $mine->work_date);
        $rows = ShiftAssignment::query()->whereIn('employment_id', $peers)->where('work_date', $mine->work_date)
            ->whereIn('status', ['published', 'changed'])->get()
            ->filter(fn (ShiftAssignment $a) => $a->shift_id !== $mine->shift_id)
            ->map(function (ShiftAssignment $a): array {
                $p = $this->planner->present($a);
                $person = DB::table('employments as e')->join('people as p', 'p.id', '=', 'e.person_id')->where('e.id', $a->employment_id)
                    ->first(['p.first_names', 'p.paternal_surname']);
                $name = $person === null ? null : trim($person->first_names.' '.$person->paternal_surname);

                return ['shift_assignment_id' => $a->id, 'employment_id' => $a->employment_id, 'person_name' => $name, 'date' => $a->work_date,
                    'shift_id' => $a->shift_id, 'shift_name' => $p['shift_name'], 'color' => $p['color'], 'segments' => $p['segments'], 'is_rest_day' => $a->is_rest_day];
            })->values()->all();

        return response()->json(['data' => $rows, 'meta' => ['per_page' => max(1, count($rows)), 'next_cursor' => null]]);
    }

    public function index(Request $request): JsonResponse
    {
        $v = Validator::make($request->query(), ['filter' => ['sometimes', 'array:status'], 'filter.status' => ['sometimes', Rule::in(['pending', 'accepted', 'approved', 'rejected', 'cancelled'])]]);
        if ($v->fails()) {
            throw new InvalidFilterException((string) trans('errors.invalid_filter'), ['status']);
        }
        $query = ShiftSwapRequest::query();
        if (is_string($status = $request->input('filter.status'))) {
            $query->where('status', $status);
        }
        $scope = $this->dataScope->employmentScope($this->userId($request), 'time.shift_assignments.view');
        if ($scope !== null) {
            [$sql, $bindings] = $scope;
            $query->where(fn ($q) => $q->whereRaw("requester_employment_id IN ({$sql})", $bindings)->orWhereRaw("counterpart_employment_id IN ({$sql})", $bindings));
        }
        $rows = array_map(fn (ShiftSwapRequest $s) => $this->swaps->present($s), array_values($query->orderByDesc('created_at')->limit(200)->get()->all()));

        return response()->json(['data' => $rows, 'meta' => ['per_page' => max(1, count($rows)), 'next_cursor' => null]]);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $swap = $this->findOr404(ShiftSwapRequest::class, $id);
        $this->assertSees($request, $swap);

        return response()->json(['data' => $this->swaps->present($swap)]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'requester_assignment_id' => ['required', 'uuid'],
            'counterpart_assignment_id' => ['required', 'uuid', 'different:requester_assignment_id'],
            'reason' => ['sometimes', 'nullable', 'string', 'max:500'],
        ]);
        $mine = $this->findOr404(ShiftAssignment::class, $data['requester_assignment_id']);
        if (! in_array($mine->employment_id, $this->ownEmployments($request), true)) {
            throw new AyniException('forbidden', 403, (string) trans('scheduling.not_your_shift'));
        }
        $theirs = ShiftAssignment::query()->whereKey($data['counterpart_assignment_id'])->first();
        if (! $theirs instanceof ShiftAssignment || ! ShiftAssignmentStateMachine::inForce($theirs->status)) {
            throw new AyniException('validation_failed', 422, (string) trans('scheduling.swap_not_published'),
                [['field' => 'counterpart_assignment_id', 'rule' => 'published', 'message' => (string) trans('scheduling.swap_not_published')]]);
        }

        return response()->json(['data' => $this->swaps->present($this->swaps->propose($mine, $theirs, $data['reason'] ?? null, $this->userId($request)))], 201);
    }

    public function accept(Request $request, string $id): JsonResponse
    {
        $swap = $this->asCounterpart($request, $id);

        return response()->json(['data' => $this->swaps->present($this->swaps->accept($swap, $this->userId($request)))]);
    }

    public function decline(Request $request, string $id): JsonResponse
    {
        $swap = $this->asCounterpart($request, $id);
        $data = $request->validate(['reason' => ['sometimes', 'nullable', 'string', 'max:500']]);

        return response()->json(['data' => $this->swaps->present($this->swaps->decline($swap, $data['reason'] ?? null))]);
    }

    public function cancel(Request $request, string $id): JsonResponse
    {
        $swap = $this->findOr404(ShiftSwapRequest::class, $id);
        $this->assertSees($request, $swap);
        if (! in_array($swap->requester_employment_id, $this->ownEmployments($request), true)) {
            throw new AyniException('forbidden', 403, (string) trans('scheduling.not_requester'));
        }
        $data = $request->validate(['reason' => ['sometimes', 'nullable', 'string', 'max:500']]);

        return response()->json(['data' => $this->swaps->present($this->swaps->cancel($swap, $data['reason'] ?? null))]);
    }

    private function asCounterpart(Request $request, string $id): ShiftSwapRequest
    {
        $swap = $this->findOr404(ShiftSwapRequest::class, $id);
        $this->assertSees($request, $swap);
        if (! in_array($swap->counterpart_employment_id, $this->ownEmployments($request), true)) {
            throw new AyniException('forbidden', 403, (string) trans('scheduling.not_counterpart'));
        }

        return $swap;
    }

    /** 404 si la solicitud no toca a nadie del alcance del usuario. */
    private function assertSees(Request $request, ShiftSwapRequest $swap): void
    {
        $q = DB::table('employments')->whereIn('id', [$swap->requester_employment_id, $swap->counterpart_employment_id]);
        $this->dataScope->applyEmployment($q, $request, 'time.shift_assignments.view', 'id');
        abort_unless($q->exists(), 404);
    }

    /**
     * Relaciones laborales propias del usuario.
     *
     * @return list<string>
     */
    private function ownEmployments(Request $request): array
    {
        /** @var list<string> */
        return DB::table('employments as e')->join('users as u', 'u.person_id', '=', 'e.person_id')
            ->where('u.id', $this->userId($request))->whereNull('e.deleted_at')->whereNotIn('e.status', ['cancelled'])
            ->orderByDesc('e.hire_date')->pluck('e.id')->map(fn ($id) => (string) $id)->values()->all();
    }
}
