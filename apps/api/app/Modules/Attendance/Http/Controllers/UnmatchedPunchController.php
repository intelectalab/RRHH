<?php

namespace App\Modules\Attendance\Http\Controllers;

use App\Modules\Attendance\Application\ClockIngestion;
use App\Modules\Attendance\Infrastructure\Models\AttendanceUnmatchedPunch;
use App\Shared\Exceptions\AyniException;
use App\Shared\Permissions\DataScope;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * ASI-7 · Bandeja de marcas de reloj con identificador sin mapear: resolver (asignar la relación laboral y,
 * si se pide, recordar el mapeo) o descartar. Solo una marca pendiente cambia de estado (409).
 */
final class UnmatchedPunchController
{
    public function __construct(private readonly ClockIngestion $ingestion, private readonly DataScope $scope) {}

    public function index(Request $request): JsonResponse
    {
        $input = $request->validate([
            'filter' => ['sometimes', 'array'],
            'filter.status' => ['sometimes', 'in:pending,resolved,discarded'],
            'filter.device_id' => ['sometimes', 'uuid'],
            'q' => ['sometimes', 'nullable', 'string', 'max:100'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:200'],
        ]);
        $filter = $input['filter'] ?? [];
        $term = trim((string) ($input['q'] ?? ''));
        $query = DB::table('attendance_unmatched_punches as u')
            ->leftJoin('attendance_devices as d', 'd.id', '=', 'u.attendance_device_id')
            ->where('u.status', $filter['status'] ?? 'pending')
            ->when(isset($filter['device_id']), fn ($q) => $q->where('u.attendance_device_id', $filter['device_id']))
            ->when($term !== '', fn ($q) => $q->where(fn ($w) => $w->where('u.device_user_id', 'ilike', '%'.$term.'%')->orWhere('d.name', 'ilike', '%'.$term.'%')));
        $total = (clone $query)->count();
        $perPage = (int) ($input['per_page'] ?? 50);
        $page = (int) ($input['page'] ?? 1);
        $rows = $query->orderBy('u.punched_at')->forPage($page, $perPage)
            ->get(['u.id', 'u.attendance_device_id', 'd.name as device_name', 'd.code as device_code', 'u.device_user_id', 'u.punched_at', 'u.kind', 'u.source', 'u.status', 'u.resolved_employment_id', 'u.resolved_at', 'u.created_at']);

        return response()->json([
            'data' => $rows->map(fn ($r): array => [
                'id' => (string) $r->id,
                'device_id' => $r->attendance_device_id,
                'device_name' => $r->device_name,
                'device_code' => $r->device_code,
                'device_user_id' => $r->device_user_id,
                'punched_at' => CarbonImmutable::parse($r->punched_at)->utc()->toIso8601String(),
                'kind' => $r->kind,
                'source' => $r->source,
                'status' => $r->status,
                'resolved_employment_id' => $r->resolved_employment_id,
                'resolved_at' => $r->resolved_at === null ? null : CarbonImmutable::parse($r->resolved_at)->utc()->toIso8601String(),
                'received_at' => CarbonImmutable::parse($r->created_at)->utc()->toIso8601String(),
            ])->values()->all(),
            'meta' => ['total' => $total, 'page' => $page, 'per_page' => $perPage],
        ]);
    }

    public function resolve(Request $request, string $id): JsonResponse
    {
        $item = $this->find($id);
        $input = $request->validate([
            'employment_id' => ['required', 'uuid'],
            'remember' => ['sometimes', 'boolean'],
        ]);
        $query = DB::table('employments')->where('employments.id', $input['employment_id'])->whereNull('deleted_at');
        $this->scope->applyEmployment($query, $request, 'time.attendance_corrections.approve', 'employments.id');
        if (! $query->exists()) {
            throw new AyniException('validation_failed', 422, (string) trans('attendance.punches.employment_unknown'));
        }
        $user = $request->user();
        $result = $this->ingestion->resolve($item, (string) $input['employment_id'], (bool) ($input['remember'] ?? false), $user === null ? null : (string) $user->getAuthIdentifier());

        return response()->json(['data' => ['id' => (string) $result['item']->id, 'status' => $result['item']->status, 'resolved' => $result['resolved'], 'resolved_punch_id' => $result['item']->resolved_punch_id]]);
    }

    public function discard(Request $request, string $id): JsonResponse
    {
        $item = $this->find($id);
        $input = $request->validate(['reason' => ['sometimes', 'nullable', 'string', 'max:500']]);
        $user = $request->user();
        $item = $this->ingestion->discard($item, $input['reason'] ?? null, $user === null ? null : (string) $user->getAuthIdentifier());

        return response()->json(['data' => ['id' => (string) $item->id, 'status' => $item->status]]);
    }

    private function find(string $id): AttendanceUnmatchedPunch
    {
        abort_unless(preg_match('/^[0-9a-f-]{36}$/i', $id) === 1, 404);
        $item = AttendanceUnmatchedPunch::query()->whereKey($id)->first();
        abort_unless($item instanceof AttendanceUnmatchedPunch, 404);

        return $item;
    }
}
