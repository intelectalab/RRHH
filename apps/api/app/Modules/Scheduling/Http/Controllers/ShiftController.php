<?php

namespace App\Modules\Scheduling\Http\Controllers;

use App\Modules\Scheduling\Application\ScheduleResolver;
use App\Modules\Scheduling\Application\ShiftCatalog;
use App\Modules\Scheduling\Application\ShiftPlanner;
use App\Modules\Scheduling\Domain\CatalogItemStateMachine;
use App\Modules\Scheduling\Infrastructure\Models\Shift;
use App\Modules\Scheduling\Infrastructure\Models\ShiftPattern;
use App\Shared\Exceptions\AyniException;
use App\Shared\Exceptions\BusinessRuleViolatedException;
use App\Shared\Exceptions\InvalidFilterException;
use App\Shared\Permissions\DataScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * TUR-3 · Catálogo de turnos por sede y TUR-5 · patrones rotativos (plantillas) que se aplican a un grupo.
 * Leer: time.shifts.view. Crear: time.shifts.create. Editar: time.shifts.update. Archivar y restaurar:
 * time.shifts.archive. Aplicar un patrón es planificar: time.shift_assignments.create.
 */
final class ShiftController
{
    use ResolvesScheduling;

    private const KINDS = ['morning', 'afternoon', 'night', 'split', 'rotating', 'custom'];

    public function __construct(
        private readonly ShiftCatalog $catalog,
        private readonly ShiftPlanner $planner,
        private readonly DataScope $dataScope,
    ) {}

    protected function scope(): DataScope
    {
        return $this->dataScope;
    }

    public function index(Request $request): JsonResponse
    {
        $v = Validator::make($request->query(), [
            'filter' => ['sometimes', 'array:status,site_id,kind'],
            'filter.status' => ['sometimes', Rule::in(['active', 'archived'])],
            'filter.site_id' => ['sometimes', 'uuid'],
            'filter.kind' => ['sometimes', Rule::in(self::KINDS)],
            'q' => ['sometimes', 'string', 'max:100'],
        ]);
        if ($v->fails()) {
            throw new InvalidFilterException((string) trans('errors.invalid_filter'), ['status', 'site_id', 'kind', 'q']);
        }
        $query = Shift::query();
        foreach (['status', 'kind'] as $f) {
            if (is_string($value = $request->input('filter.'.$f))) {
                $query->where($f, $value);
            }
        }
        // Los turnos de una sede se ofrecen junto con los comunes (sin sede).
        if (is_string($site = $request->input('filter.site_id'))) {
            $query->where(fn ($q) => $q->whereNull('site_id')->orWhere('site_id', $site));
        }
        if (is_string($q = $request->query('q')) && $q !== '') {
            $query->where(fn ($w) => $w->where('name', 'ilike', '%'.$q.'%')->orWhere('code', 'ilike', '%'.$q.'%'));
        }
        $rows = array_map(fn (Shift $s) => $this->catalog->presentShift($s), array_values($query->orderBy('status')->orderBy('start_time')->orderBy('name')->get()->all()));

        return response()->json(['data' => $rows, 'meta' => ['per_page' => max(1, count($rows)), 'next_cursor' => null]]);
    }

    public function show(string $id): JsonResponse
    {
        return response()->json(['data' => $this->catalog->presentShift($this->findOr404(Shift::class, $id))]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:60', 'regex:/^[A-Za-z0-9_\-]+$/'],
            'name' => ['required', 'string', 'max:160'],
            'kind' => ['required', Rule::in(self::KINDS)],
            'start_time' => ['required', 'date_format:H:i'],
            'end_time' => ['required', 'date_format:H:i'],
        ] + $this->rules());
        if (Shift::query()->where('code', $data['code'])->exists()) {
            throw new AyniException('duplicate', 409, (string) trans('scheduling.code_exists'));
        }

        return response()->json(['data' => $this->catalog->presentShift($this->catalog->createShift($data))], 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $shift = $this->findOr404(Shift::class, $id);
        if ($shift->status === 'archived') {
            throw new BusinessRuleViolatedException('shift_archived', (string) trans('scheduling.shift_not_active'));
        }
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:160'],
            'kind' => ['sometimes', Rule::in(self::KINDS)],
            'start_time' => ['sometimes', 'date_format:H:i'],
            'end_time' => ['sometimes', 'date_format:H:i'],
        ] + $this->rules());

        return response()->json(['data' => $this->catalog->presentShift($this->catalog->updateShift($shift, $data))]);
    }

    public function archive(Request $request, string $id): JsonResponse
    {
        return $this->transitionShift($request, $id, CatalogItemStateMachine::ARCHIVE);
    }

    public function restore(Request $request, string $id): JsonResponse
    {
        return $this->transitionShift($request, $id, CatalogItemStateMachine::RESTORE);
    }

    // ------------------------------------------------------------------ Patrones rotativos (TUR-5)

    public function patterns(Request $request): JsonResponse
    {
        $v = Validator::make($request->query(), ['filter' => ['sometimes', 'array:status'], 'filter.status' => ['sometimes', Rule::in(['active', 'archived'])]]);
        if ($v->fails()) {
            throw new InvalidFilterException((string) trans('errors.invalid_filter'), ['status']);
        }
        $query = ShiftPattern::query();
        if (is_string($status = $request->input('filter.status'))) {
            $query->where('status', $status);
        }
        $rows = array_map(fn (ShiftPattern $p) => $this->catalog->presentPattern($p), array_values($query->orderBy('status')->orderBy('name')->get()->all()));

        return response()->json(['data' => $rows, 'meta' => ['per_page' => max(1, count($rows)), 'next_cursor' => null]]);
    }

    public function showPattern(string $id): JsonResponse
    {
        return response()->json(['data' => $this->catalog->presentPattern($this->findOr404(ShiftPattern::class, $id))]);
    }

    public function storePattern(Request $request): JsonResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:60', 'regex:/^[A-Za-z0-9_\-]+$/'],
            'name' => ['required', 'string', 'max:160'],
            'days' => ['required', 'array', 'min:1', 'max:366'],
            'days.*.shift_id' => ['present', 'nullable', 'uuid'],
        ]);
        if (ShiftPattern::query()->where('code', $data['code'])->exists()) {
            throw new AyniException('duplicate', 409, (string) trans('scheduling.code_exists'));
        }

        return response()->json(['data' => $this->catalog->presentPattern($this->catalog->savePattern(null, $data))], 201);
    }

    public function updatePattern(Request $request, string $id): JsonResponse
    {
        $pattern = $this->findOr404(ShiftPattern::class, $id);
        if ($pattern->status === 'archived') {
            throw new BusinessRuleViolatedException('shift_pattern_archived', (string) trans('scheduling.shift_not_active'));
        }
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:160'],
            'days' => ['sometimes', 'array', 'min:1', 'max:366'],
            'days.*.shift_id' => ['present', 'nullable', 'uuid'],
        ]);

        return response()->json(['data' => $this->catalog->presentPattern($this->catalog->savePattern($pattern, $data))]);
    }

    public function archivePattern(Request $request, string $id): JsonResponse
    {
        return $this->transitionPattern($request, $id, CatalogItemStateMachine::ARCHIVE);
    }

    public function restorePattern(Request $request, string $id): JsonResponse
    {
        return $this->transitionPattern($request, $id, CatalogItemStateMachine::RESTORE);
    }

    /**
     * Aplica el patrón a un grupo en un rango (TUR-5). Sin confirm devuelve cuántas personas y días afecta y
     * los conflictos; con confirm=true lo deja planificado en borrador.
     */
    public function applyPattern(Request $request, string $id): JsonResponse
    {
        $pattern = $this->findOr404(ShiftPattern::class, $id);
        if ($pattern->status !== 'active') {
            throw new BusinessRuleViolatedException('shift_pattern_archived', (string) trans('scheduling.shift_not_active'));
        }
        $data = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d'],
            'start_day' => ['sometimes', 'integer', 'min:1', 'max:366'],
            'employment_ids' => ['sometimes', 'array', 'max:500'],
            'employment_ids.*' => ['uuid'],
            'org_unit_id' => ['sometimes', 'nullable', 'uuid'],
            'site_id' => ['sometimes', 'nullable', 'uuid'],
            'confirm' => ['sometimes', 'boolean'],
        ]);
        [$from, $to] = $this->range($request);
        $people = $this->targetEmployments($request, $data, 'time.shift_assignments.create', $from);
        $days = ScheduleResolver::patternDays($pattern, $from, $to, ((int) ($data['start_day'] ?? 1)) - 1);
        $items = [];
        foreach ($people as $employmentId) {
            foreach ($days as $date => $shiftId) {
                $items[] = ['employment_id' => $employmentId, 'date' => $date, 'shift_id' => $shiftId, 'shift_pattern_id' => $pattern->id];
            }
        }
        $confirm = (bool) ($data['confirm'] ?? false);
        $result = $this->planner->plan($items, $confirm, $this->userId($request));

        return response()->json(['data' => $result + ['confirmed' => $confirm]]);
    }

    /**
     * @return array<string, mixed>
     */
    private function rules(): array
    {
        return [
            'second_start_time' => ['sometimes', 'nullable', 'date_format:H:i'],
            'second_end_time' => ['sometimes', 'nullable', 'date_format:H:i'],
            'break_minutes' => ['sometimes', 'integer', 'min:0', 'max:480'],
            'color' => ['sometimes', 'nullable', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'site_id' => ['sometimes', 'nullable', 'uuid', Rule::exists('sites', 'id')],
            'generates_night_hours' => ['sometimes', 'boolean'],
        ];
    }

    private function transitionShift(Request $request, string $id, string $action): JsonResponse
    {
        $shift = $this->findOr404(Shift::class, $id);
        $data = $request->validate(['reason' => ['sometimes', 'nullable', 'string', 'max:500']]);
        /** @var Shift $shift */
        $shift = $this->catalog->transition($shift, 'shift', $action, $data['reason'] ?? null);

        return response()->json(['data' => $this->catalog->presentShift($shift)]);
    }

    private function transitionPattern(Request $request, string $id, string $action): JsonResponse
    {
        $pattern = $this->findOr404(ShiftPattern::class, $id);
        $data = $request->validate(['reason' => ['sometimes', 'nullable', 'string', 'max:500']]);
        /** @var ShiftPattern $pattern */
        $pattern = $this->catalog->transition($pattern, 'shift_pattern', $action, $data['reason'] ?? null);

        return response()->json(['data' => $this->catalog->presentPattern($pattern)]);
    }
}
