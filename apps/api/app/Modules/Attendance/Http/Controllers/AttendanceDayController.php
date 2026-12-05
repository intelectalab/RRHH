<?php

namespace App\Modules\Attendance\Http\Controllers;

use App\Modules\Attendance\Application\AttendanceDays;
use App\Modules\Attendance\Application\PunchPresenter;
use App\Modules\Attendance\Infrastructure\Models\AttendanceDay;
use App\Modules\Attendance\Infrastructure\Models\AttendanceIncident;
use App\Modules\Attendance\Infrastructure\Models\AttendancePunch;
use App\Shared\Audit\AuditLogger;
use App\Shared\Exceptions\AyniException;
use App\Shared\Permissions\DataScope;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * ASI-8 · ASI-9 · Asistencia diaria calculada (esquema AttendanceDay) e incidencias.
 *
 * El alcance se aplica en la consulta (regla 6): el colaborador ve lo suyo, el jefe su equipo y RRHH la
 * organización. Los estados del día los decide el cálculo; las únicas acciones son recalcular (RRHH) y justificar
 * las incidencias de un día (RRHH o el jefe en su equipo). Un día de un periodo cerrado → 409 (RN-ASI-13).
 */
final class AttendanceDayController
{
    public const STATUSES = ['open', 'complete', 'incomplete', 'absent', 'justified', 'holiday', 'rest', 'leave'];

    public const INCIDENT_KINDS = ['late', 'absence', 'early_leave', 'missing_punch', 'unscheduled', 'out_of_geofence', 'overtime_unapproved'];

    public function __construct(
        private readonly AttendanceDays $days,
        private readonly PunchPresenter $punches,
        private readonly DataScope $scope,
        private readonly AuditLogger $audit,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $input = $request->validate([
            'filter' => ['sometimes', 'array'],
            'filter.employment_id' => ['sometimes', 'uuid'],
            'filter.site_id' => ['sometimes', 'uuid'],
            'filter.from' => ['sometimes', 'date_format:Y-m-d'],
            'filter.to' => ['sometimes', 'date_format:Y-m-d'],
            'filter.status' => ['sometimes', 'string', 'max:200'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:500'],
        ]);
        $filter = $input['filter'] ?? [];
        $statuses = isset($filter['status']) ? explode(',', (string) $filter['status']) : [];
        if (array_diff($statuses, self::STATUSES) !== []) {
            throw new AyniException('invalid_filter', 400, (string) trans('attendance.days.invalid_filter'));
        }
        $query = $this->scoped($request, 'time.attendance_days.view')
            ->when(isset($filter['employment_id']), fn ($q) => $q->where('employment_id', $filter['employment_id']))
            ->when(isset($filter['site_id']), fn ($q) => $q->where('site_id', $filter['site_id']))
            ->when(isset($filter['from']), fn ($q) => $q->where('work_date', '>=', $filter['from']))
            ->when(isset($filter['to']), fn ($q) => $q->where('work_date', '<=', $filter['to']))
            ->when($statuses !== [], fn ($q) => $q->whereIn('status', $statuses));
        $total = (clone $query)->count();
        $perPage = (int) ($input['per_page'] ?? 100);
        $page = (int) ($input['page'] ?? 1);
        $rows = $query->orderByDesc('work_date')->orderBy('employment_id')->forPage($page, $perPage)->get();
        $names = $this->names($rows->pluck('employment_id')->map(fn ($id): string => (string) $id)->unique()->values()->all());

        return response()->json([
            'data' => $rows->map(fn (AttendanceDay $d): array => $this->view($d, $names))->values()->all(),
            'meta' => ['total' => $total, 'page' => $page, 'per_page' => $perPage],
        ]);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $day = $this->find($request, $id, 'time.attendance_days.view');

        return response()->json(['data' => $this->detail($day)]);
    }

    /**
     * Recalcular un día (RRHH). Un día de un periodo de asistencia cerrado no cambia (409).
     */
    public function recalculate(Request $request, string $id): JsonResponse
    {
        $day = $this->find($request, $id, 'time.attendance_days.recalculate');
        if ((bool) $day->is_locked) {
            throw new AyniException('attendance_period_closed', 409, (string) trans('attendance.periods.locked'));
        }
        $day->forceFill(['inputs_hash' => null])->save();
        $result = $this->days->calculate((string) $day->employment_id, $this->days->dateOf($day));
        $this->audit->record('attendance.day.recalculated', 'attendance_day', (string) $day->id, null, ['status' => $result['day']->status]);

        return response()->json(['data' => $this->detail($result['day'])]);
    }

    /**
     * Recalcular un rango (hasta 62 días) de una relación o de todas las del alcance (RRHH).
     */
    public function recalculateRange(Request $request): JsonResponse
    {
        $input = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
            'employment_id' => ['sometimes', 'nullable', 'uuid'],
        ]);
        if (CarbonImmutable::parse($input['from'])->diffInDays(CarbonImmutable::parse($input['to'])) > 61) {
            throw new AyniException('validation_failed', 422, (string) trans('attendance.days.range_too_long'));
        }
        $query = DB::table('employments')->whereNull('deleted_at')->whereNotIn('status', ['cancelled', 'pending']);
        $this->scope->applyEmployment($query, $request, 'time.attendance_days.recalculate', 'employments.id');
        if (isset($input['employment_id'])) {
            $query->where('id', $input['employment_id']);
        }
        $ids = $query->pluck('id')->map(fn ($id): string => (string) $id)->all();
        if (isset($input['employment_id']) && $ids === []) {
            abort(404);
        }
        $stats = ['employments' => count($ids), 'days' => 0, 'changed' => 0, 'locked' => 0];
        foreach ($ids as $employmentId) {
            foreach ($this->days->calculateRange($employmentId, $input['from'], $input['to']) as $k => $v) {
                $stats[$k] += $v;
            }
        }
        $this->audit->record('attendance.days.recalculated', 'attendance_day', null, null, $stats + ['from' => $input['from'], 'to' => $input['to']]);

        return response()->json(['data' => $stats]);
    }

    /**
     * ASI-9 · Justificar las incidencias abiertas de un día (todas o las de los tipos indicados) con motivo.
     * Una falta justificada deja el día como «justificado» y no se descuenta.
     */
    public function justify(Request $request, string $id): JsonResponse
    {
        $day = $this->find($request, $id, 'time.attendance_days.justify');
        $input = $request->validate([
            'justification' => ['required', 'string', 'min:3', 'max:500'],
            'kinds' => ['sometimes', 'array'],
            'kinds.*' => ['string', 'in:'.implode(',', self::INCIDENT_KINDS)],
        ]);
        if ((bool) $day->is_locked) {
            throw new AyniException('attendance_period_closed', 409, (string) trans('attendance.periods.locked'));
        }
        $open = AttendanceIncident::query()->where('attendance_day_id', $day->id)->where('status', 'open')
            ->when(isset($input['kinds']), fn ($q) => $q->whereIn('kind', $input['kinds']))->get();
        if ($open->isEmpty()) {
            throw new AyniException('invalid_transition', 409, (string) trans('attendance.days.nothing_to_justify'));
        }
        $userId = $this->userId($request);
        DB::transaction(function () use ($day, $open, $input, $userId): void {
            foreach ($open as $incident) {
                $incident->fill(['status' => 'justified', 'justification' => $input['justification'], 'resolved_by_user_id' => $userId, 'resolved_at' => now()])->save();
            }
            $before = ['status' => $day->status];
            if ($day->status === 'absent' && $open->contains('kind', 'absence')) {
                $day->status = 'justified';
                $day->save();
            }
            $this->audit->record('attendance.day.justified', 'attendance_day', (string) $day->id, $before,
                ['status' => $day->status, 'incidents' => $open->pluck('kind')->all()], $input['justification']);
        });

        return response()->json(['data' => $this->detail($day->refresh())]);
    }

    /**
     * ASI-9 · Incidencias por día: el jefe ve las de su equipo, RRHH las de la organización y el colaborador las
     * propias.
     */
    public function incidents(Request $request): JsonResponse
    {
        $input = $request->validate([
            'filter' => ['sometimes', 'array'],
            'filter.date' => ['sometimes', 'date_format:Y-m-d'],
            'filter.from' => ['sometimes', 'date_format:Y-m-d'],
            'filter.to' => ['sometimes', 'date_format:Y-m-d'],
            'filter.employment_id' => ['sometimes', 'uuid'],
            'filter.kind' => ['sometimes', 'string', 'max:200'],
            'filter.status' => ['sometimes', 'in:open,justified,unjustified,dismissed'],
        ]);
        $filter = $input['filter'] ?? [];
        $kinds = isset($filter['kind']) ? explode(',', (string) $filter['kind']) : [];
        if (array_diff($kinds, self::INCIDENT_KINDS) !== []) {
            throw new AyniException('invalid_filter', 400, (string) trans('attendance.days.invalid_filter'));
        }
        $query = AttendanceIncident::query();
        $this->scope->applyEmployment($query, $request, 'time.attendance_days.view', 'attendance_incidents.employment_id');
        $query->when(isset($filter['date']), fn ($q) => $q->where('work_date', $filter['date']))
            ->when(isset($filter['from']), fn ($q) => $q->where('work_date', '>=', $filter['from']))
            ->when(isset($filter['to']), fn ($q) => $q->where('work_date', '<=', $filter['to']))
            ->when(isset($filter['employment_id']), fn ($q) => $q->where('employment_id', $filter['employment_id']))
            ->when($kinds !== [], fn ($q) => $q->whereIn('kind', $kinds))
            ->where('status', (string) ($filter['status'] ?? 'open'));
        $rows = $query->orderByDesc('work_date')->limit(1000)->get();
        $names = $this->names($rows->pluck('employment_id')->map(fn ($id): string => (string) $id)->unique()->values()->all());

        return response()->json(['data' => $rows->map(fn (AttendanceIncident $i): array => [
            'id' => $i->id,
            'employment_id' => $i->employment_id,
            'person_name' => $names[$i->employment_id]['name'] ?? null,
            'employee_code' => $names[$i->employment_id]['code'] ?? null,
            'attendance_day_id' => $i->attendance_day_id,
            'date' => substr((string) $i->work_date, 0, 10),
            'kind' => $i->kind,
            'minutes' => $i->minutes === null ? null : (int) $i->minutes,
            'status' => $i->status,
            'justification' => $i->justification === 'recalculated' ? null : $i->justification,
            'resolved_at' => $i->resolved_at === null ? null : CarbonImmutable::parse($i->resolved_at)->toIso8601String(),
        ])->values()->all(), 'meta' => ['total' => $rows->count()]]);
    }

    /**
     * @param  array<string, array{name: string, code: string|null, site: string|null}>  $names
     * @return array<string, mixed>
     */
    private function view(AttendanceDay $d, array $names = []): array
    {
        $detail = is_array($d->detail) ? $d->detail : [];
        $tz = (string) ($detail['timezone'] ?? config('app.timezone', 'UTC'));

        return [
            'id' => $d->id,
            'employment_id' => $d->employment_id,
            'person_name' => $names[$d->employment_id]['name'] ?? null,
            'employee_code' => $names[$d->employment_id]['code'] ?? null,
            'site_id' => $d->site_id,
            'site_name' => $names[$d->employment_id]['site'] ?? null,
            'date' => $this->days->dateOf($d),
            'status' => $d->status,
            'scheduled' => [
                'source' => $detail['source'] ?? 'none',
                'segments' => $detail['segments'] ?? [],
                'expected_minutes' => (int) ($detail['expected_minutes'] ?? 0),
                'tolerance_minutes' => (int) ($detail['tolerance_minutes'] ?? 0),
                'is_holiday' => (bool) ($detail['is_holiday'] ?? false),
                'holiday_name' => $detail['holiday_name'] ?? null,
            ],
            'scheduled_minutes' => (int) ($d->scheduled_minutes ?? 0),
            'worked_minutes' => (int) $d->worked_minutes,
            'break_minutes' => (int) $d->break_minutes,
            'late_minutes' => (int) $d->late_minutes,
            'early_leave_minutes' => (int) $d->early_leave_minutes,
            'overtime_minutes' => (int) $d->overtime_minutes,
            'overtime_tier1_minutes' => (int) $d->overtime_tier1_minutes,
            'overtime_tier2_minutes' => (int) $d->overtime_tier2_minutes,
            'night_minutes' => (int) $d->night_minutes,
            'holiday_worked' => (bool) $d->holiday_worked,
            'rest_day_worked' => (bool) $d->rest_day_worked,
            'is_exempt' => (bool) $d->is_exempt,
            'first_in' => $d->first_in_at === null ? null : CarbonImmutable::parse($d->first_in_at)->setTimezone($tz)->format('H:i'),
            'last_out' => $d->last_out_at === null ? null : CarbonImmutable::parse($d->last_out_at)->setTimezone($tz)->format('H:i'),
            'absence_request_id' => $d->absence_request_id,
            'notes' => array_values((array) ($detail['notes'] ?? [])),
            'is_locked' => (bool) $d->is_locked,
            'computed_at' => $d->computed_at === null ? null : CarbonImmutable::parse($d->computed_at)->toIso8601String(),
        ];
    }

    /**
     * Detalle: el día con sus marcas, incidencias, regularizaciones y la calificación del sobretiempo.
     *
     * @return array<string, mixed>
     */
    private function detail(AttendanceDay $d): array
    {
        $out = $this->view($d, $this->names([(string) $d->employment_id]));
        $detail = is_array($d->detail) ? $d->detail : [];
        $ids = array_values((array) ($detail['punch_ids'] ?? []));
        $window = (array) ($detail['window'] ?? []);
        $all = isset($window[0], $window[1])
            ? AttendancePunch::query()->where('employment_id', $d->employment_id)
                ->where('punched_at', '>=', $window[0])->where('punched_at', '<', $window[1])->orderBy('punched_at')->get()
            : collect();
        $out['punches'] = $this->punches->many($all);
        $out['counted_punch_ids'] = $ids;
        $out['incidents'] = AttendanceIncident::query()->where('attendance_day_id', $d->id)->orderBy('kind')->get()
            ->map(fn (AttendanceIncident $i): array => ['id' => $i->id, 'kind' => $i->kind, 'minutes' => $i->minutes === null ? null : (int) $i->minutes,
                'status' => $i->status, 'justification' => $i->justification === 'recalculated' ? null : $i->justification])->values()->all();
        $out['corrections'] = DB::table('attendance_correction_requests')->where('employment_id', $d->employment_id)->where('work_date', $this->days->dateOf($d))
            ->orderBy('created_at')->get(['id', 'kind', 'status', 'reason', 'decision_reason'])->map(fn ($c): array => (array) $c)->all();
        $out['overtime'] = DB::table('overtime_records')->where('attendance_day_id', $d->id)->orderBy('tier')->orderBy('status')
            ->get(['tier', 'status', 'minutes', 'compensation'])->map(fn ($r): array => ['tier' => (string) $r->tier, 'status' => (string) $r->status,
                'minutes' => (int) $r->minutes, 'compensation' => (string) $r->compensation])->all();
        $out['allowed_actions'] = (bool) $d->is_locked ? [] : ['recalculate', 'justify'];

        return $out;
    }

    /**
     * @param  array<int, string>  $employmentIds
     * @return array<string, array{name: string, code: string|null, site: string|null}>
     */
    private function names(array $employmentIds): array
    {
        if ($employmentIds === []) {
            return [];
        }
        $out = [];
        foreach (DB::table('employments as e')->join('people as p', 'p.id', '=', 'e.person_id')->whereIn('e.id', $employmentIds)
            ->get(['e.id', 'e.employee_code', 'p.first_names', 'p.paternal_surname', 'p.maternal_surname']) as $r) {
            $out[(string) $r->id] = ['name' => trim(implode(' ', array_filter([(string) $r->first_names, (string) $r->paternal_surname, (string) ($r->maternal_surname ?? '')]))),
                'code' => $r->employee_code === null ? null : (string) $r->employee_code, 'site' => null];
        }

        return $out;
    }

    /**
     * @return Builder<AttendanceDay>
     */
    private function scoped(Request $request, string $permission): Builder
    {
        $query = AttendanceDay::query();
        $this->scope->applyEmployment($query, $request, $permission, 'attendance_days.employment_id');

        return $query;
    }

    private function find(Request $request, string $id, string $permission): AttendanceDay
    {
        abort_unless(preg_match('/^[0-9a-f-]{36}$/i', $id) === 1, 404);
        $found = $this->scoped($request, $permission)->whereKey($id)->first();
        abort_unless($found instanceof AttendanceDay, 404);

        return $found;
    }

    private function userId(Request $request): ?string
    {
        $user = $request->user();

        return $user === null ? null : (string) $user->getAuthIdentifier();
    }
}
