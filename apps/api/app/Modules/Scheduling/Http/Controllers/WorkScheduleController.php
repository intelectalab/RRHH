<?php

namespace App\Modules\Scheduling\Http\Controllers;

use App\Modules\Scheduling\Application\ShiftPlanner;
use App\Modules\Scheduling\Application\TimePolicyCatalog;
use App\Modules\Scheduling\Application\WorkScheduleCatalog;
use App\Modules\Scheduling\Domain\CatalogItemStateMachine;
use App\Modules\Scheduling\Infrastructure\Models\WorkSchedule;
use App\Shared\Exceptions\AyniException;
use App\Shared\Exceptions\BusinessRuleViolatedException;
use App\Shared\Exceptions\InvalidFilterException;
use App\Shared\Permissions\DataScope;
use App\Shared\Time\LocalDate;
use App\Shared\Time\ScheduledWork;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * TUR-1 · Jornadas y horarios, y su asignación con vigencia a cada trabajador.
 * Leer: time.schedules.view (el trabajador, lo propio). Crear: time.schedules.create. Editar y asignar:
 * time.schedules.update. Archivar y restaurar: time.schedules.archive.
 */
final class WorkScheduleController
{
    use ResolvesScheduling;

    public function __construct(
        private readonly WorkScheduleCatalog $catalog,
        private readonly TimePolicyCatalog $policies,
        private readonly ScheduledWork $work,
        private readonly DataScope $dataScope,
    ) {}

    protected function scope(): DataScope
    {
        return $this->dataScope;
    }

    public function index(Request $request): JsonResponse
    {
        $v = Validator::make($request->query(), [
            'filter' => ['sometimes', 'array:status,kind'],
            'filter.status' => ['sometimes', Rule::in(['active', 'archived'])],
            'filter.kind' => ['sometimes', Rule::in(['fixed', 'flexible', 'rotating', 'shift_based', 'atypical'])],
            'q' => ['sometimes', 'string', 'max:100'],
        ]);
        if ($v->fails()) {
            throw new InvalidFilterException((string) trans('errors.invalid_filter'), ['status', 'kind', 'q']);
        }
        $query = WorkSchedule::query();
        foreach (['status', 'kind'] as $f) {
            if (is_string($value = $request->input('filter.'.$f))) {
                $query->where($f, $value);
            }
        }
        if (is_string($q = $request->query('q')) && $q !== '') {
            $query->where(fn ($w) => $w->where('name', 'ilike', '%'.$q.'%')->orWhere('code', 'ilike', '%'.$q.'%'));
        }
        $rows = array_map(fn (WorkSchedule $s) => $this->catalog->present($s), array_values($query->orderBy('status')->orderBy('name')->get()->all()));

        return response()->json(['data' => $rows, 'meta' => ['per_page' => max(1, count($rows)), 'next_cursor' => null, 'legal' => $this->catalog->legalLimits(LocalDate::string())]]);
    }

    public function show(string $id): JsonResponse
    {
        return response()->json(['data' => $this->catalog->present($this->findOr404(WorkSchedule::class, $id))]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:60', 'regex:/^[A-Za-z0-9_\-]+$/'],
            'name' => ['required', 'string', 'max:160'],
            'kind' => ['required', Rule::in(['fixed', 'flexible', 'rotating', 'shift_based', 'atypical'])],
        ] + $this->rules());
        if (WorkSchedule::query()->where('code', $data['code'])->exists()) {
            throw new AyniException('duplicate', 409, (string) trans('scheduling.code_exists'));
        }
        $result = $this->catalog->create($data);

        return response()->json(['data' => $this->catalog->present($result['schedule']), 'meta' => ['warnings' => $result['warnings']]], 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $schedule = $this->findOr404(WorkSchedule::class, $id);
        if ($schedule->status === 'archived') {
            throw new BusinessRuleViolatedException('work_schedule_archived', (string) trans('scheduling.schedule_archived'));
        }
        // El estado no se cambia por PATCH (regla 3): se ignora; se usa archive/restore.
        $data = $request->validate(['name' => ['sometimes', 'string', 'max:160'], 'kind' => ['sometimes', Rule::in(['fixed', 'flexible', 'rotating', 'shift_based', 'atypical'])]] + $this->rules());
        $result = $this->catalog->update($schedule, $data);

        return response()->json(['data' => $this->catalog->present($result['schedule']), 'meta' => ['warnings' => $result['warnings']]]);
    }

    public function archive(Request $request, string $id): JsonResponse
    {
        return $this->transition($request, $id, CatalogItemStateMachine::ARCHIVE);
    }

    public function restore(Request $request, string $id): JsonResponse
    {
        return $this->transition($request, $id, CatalogItemStateMachine::RESTORE);
    }

    /** Límites legales de jornada y descanso a una fecha (y régimen, si se indica), con su estado de validación. */
    public function legal(Request $request): JsonResponse
    {
        $v = Validator::make($request->query(), ['labor_regime_code' => ['sometimes', 'string', Rule::exists('labor_regimes', 'code')], 'as_of' => ['sometimes']]);
        if ($v->fails()) {
            throw new InvalidFilterException((string) trans('errors.invalid_filter'), ['labor_regime_code', 'as_of']);
        }
        $regime = $request->query('labor_regime_code');

        return response()->json(['data' => $this->catalog->legalLimits($this->asOf($request), is_string($regime) ? $regime : null)]);
    }

    // ------------------------------------------------------------------ Por trabajador

    public function employmentIndex(Request $request, string $employmentId): JsonResponse
    {
        $employmentId = $this->employmentInScope($request, $employmentId, 'time.schedules.view');
        $rows = $this->catalog->employmentHistory($employmentId);

        return response()->json(['data' => $rows, 'meta' => ['per_page' => max(1, count($rows)), 'next_cursor' => null]]);
    }

    public function employmentAssign(Request $request, string $employmentId): JsonResponse
    {
        $employmentId = $this->employmentInScope($request, $employmentId, 'time.schedules.update');
        $data = $request->validate([
            'work_schedule_id' => ['nullable', 'required_without:attendance_exempt', 'uuid', Rule::exists('work_schedules', 'id')->whereNull('deleted_at')],
            'attendance_exempt' => ['sometimes', 'boolean'],
            'effective_from' => ['required', 'date_format:Y-m-d'],
            'reason' => ['sometimes', 'nullable', 'string', 'max:500'],
        ]);
        /** @var array{work_schedule_id?: string|null, shift_pattern_id?: string|null, attendance_exempt?: bool, effective_from: string, reason?: string|null} $data */
        $id = $this->catalog->assign($employmentId, $data);
        $row = collect($this->catalog->employmentHistory($employmentId))->firstWhere('id', $id);

        return response()->json(['data' => $row], 201);
    }

    /** Política de tiempo aplicable a la fecha, con el nivel del que se hereda (TUR-2). */
    public function employmentPolicy(Request $request, string $employmentId): JsonResponse
    {
        $employmentId = $this->employmentInScope($request, $employmentId, 'time.schedules.view');
        $date = $this->asOf($request, 'date');
        $resolved = $this->policies->resolve($employmentId, $date);

        return response()->json(['data' => [
            'employment_id' => $employmentId,
            'date' => $date,
            'level' => $resolved['level'],
            'policy' => $resolved['policy'] === null ? null : $this->policies->present($resolved['policy'], $resolved['level']),
            'chain' => $resolved['chain'],
        ]]);
    }

    /** Lo que se espera del trabajador cada día del rango (el mismo puerto que usa asistencia). */
    public function expectedDays(Request $request, string $employmentId): JsonResponse
    {
        $employmentId = $this->employmentInScope($request, $employmentId, 'time.schedules.view');
        [$from, $to] = $this->range($request);
        $days = [];
        foreach (ShiftPlanner::dates($from, $to) as $date) {
            $day = $this->work->day($employmentId, $date);
            unset($day['policy']);
            $days[] = $day;
        }

        return response()->json(['data' => $days, 'meta' => ['per_page' => max(1, count($days)), 'next_cursor' => null,
            'policy' => $this->work->policy($employmentId, $from)]]);
    }

    private function transition(Request $request, string $id, string $action): JsonResponse
    {
        $schedule = $this->findOr404(WorkSchedule::class, $id);
        $data = $request->validate(['reason' => ['sometimes', 'nullable', 'string', 'max:500']]);

        return response()->json(['data' => $this->catalog->present($this->catalog->transition($schedule, $action, $data['reason'] ?? null))]);
    }

    /**
     * @return array<string, mixed>
     */
    private function rules(): array
    {
        $time = ['nullable', 'date_format:H:i'];

        return [
            'weekly_hours' => ['sometimes', 'nullable', 'regex:/^\d{1,3}(\.\d{1,2})?$/'],
            'tolerance_minutes' => ['sometimes', 'integer', 'min:0', 'max:240'],
            'break_minutes' => ['sometimes', 'integer', 'min:0', 'max:480'],
            'break_is_paid' => ['sometimes', 'boolean'],
            'flex_window_minutes' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:720'],
            'holiday_calendar_id' => ['sometimes', 'nullable', 'uuid', Rule::exists('holiday_calendars', 'id')->whereNull('deleted_at')],
            'is_night' => ['sometimes', 'boolean'],
            'cycle_days' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:366'],
            'days' => ['sometimes', 'array', 'max:366'],
            'days.*.day_index' => ['required_with:days', 'integer', 'min:1'],
            'days.*.is_working' => ['sometimes', 'boolean'],
            'days.*.start_time' => $time,
            'days.*.end_time' => $time,
            'days.*.break_start' => $time,
            'days.*.break_end' => $time,
        ];
    }
}
