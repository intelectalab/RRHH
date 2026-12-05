<?php

namespace App\Modules\Attendance\Http\Controllers;

use App\Modules\Attendance\Domain\ArchivableStateMachine;
use App\Modules\Attendance\Domain\GeoPoint;
use App\Modules\Attendance\Infrastructure\Models\AttendanceGeofence;
use App\Shared\Audit\AuditLogger;
use App\Shared\Exceptions\AyniException;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * ASI-3 · Geocercas para marcar desde la app (esquema Geofence): de una sede o puntos de trabajo sin sede que se
 * asignan a una cuadrilla (ASI-5). Además valen el centro y el radio de la sede (ORG-2). Archivar y restaurar son
 * acciones (regla 3); una geocerca archivada no valida marcas nuevas y lo ya marcado no cambia.
 */
final class GeofenceController
{
    public function __construct(private readonly AuditLogger $audit, private readonly ArchivableStateMachine $machine) {}

    public function index(Request $request): JsonResponse
    {
        $input = $request->validate([
            'q' => ['sometimes', 'nullable', 'string', 'max:100'],
            'filter' => ['sometimes', 'array'],
            'filter.site_id' => ['sometimes', 'uuid'],
            'filter.status' => ['sometimes', 'in:active,archived'],
        ]);
        $term = trim((string) ($input['q'] ?? ''));
        $filter = $input['filter'] ?? [];
        $rows = AttendanceGeofence::query()
            ->when($term !== '', fn ($q) => $q->where('name', 'ilike', '%'.$term.'%'))
            ->when(isset($filter['site_id']), fn ($q) => $q->where('site_id', $filter['site_id']))
            ->when(isset($filter['status']), fn ($q) => $q->where('is_active', $filter['status'] === 'active'))
            ->orderBy('name')->get();

        return response()->json(['data' => $rows->map(fn (AttendanceGeofence $g): array => $this->view($g))->values()->all(), 'meta' => ['total' => $rows->count()]]);
    }

    public function store(Request $request): JsonResponse
    {
        $input = $this->validated($request, true);
        $geofence = new AttendanceGeofence;
        $geofence->fill($input + ['is_active' => true])->save();
        $this->audit->record('attendance.geofence.created', 'attendance_geofence', (string) $geofence->id, null, $this->view($geofence));

        return response()->json(['data' => $this->view($geofence->refresh())], 201);
    }

    public function show(string $id): JsonResponse
    {
        return response()->json(['data' => $this->view($this->find($id))]);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $geofence = $this->find($id);
        $input = $this->validated($request, false);
        $before = $this->view($geofence);
        $geofence->fill($input)->save();
        $this->audit->record('attendance.geofence.updated', 'attendance_geofence', (string) $geofence->id, $before, $this->view($geofence));

        return response()->json(['data' => $this->view($geofence->refresh())]);
    }

    public function archive(string $id): JsonResponse
    {
        return $this->transition($id, ArchivableStateMachine::ARCHIVE);
    }

    public function restore(string $id): JsonResponse
    {
        return $this->transition($id, ArchivableStateMachine::RESTORE);
    }

    private function transition(string $id, string $action): JsonResponse
    {
        $geofence = $this->find($id);
        $from = $geofence->is_active ? 'active' : 'archived';
        $to = $this->machine->getNextState($from, $action);
        $geofence->is_active = $to === 'active';
        $geofence->save();
        $this->audit->record('attendance.geofence.'.($action === ArchivableStateMachine::ARCHIVE ? 'archived' : 'restored'), 'attendance_geofence', (string) $geofence->id,
            ['status' => $from], ['status' => $to]);

        return response()->json(['data' => $this->view($geofence->refresh())]);
    }

    private function find(string $id): AttendanceGeofence
    {
        abort_unless(preg_match('/^[0-9a-f-]{36}$/i', $id) === 1, 404);
        $geofence = AttendanceGeofence::query()->whereKey($id)->first();
        abort_unless($geofence instanceof AttendanceGeofence, 404);

        return $geofence;
    }

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request, bool $creating): array
    {
        $req = $creating ? 'required' : 'sometimes';
        $input = $request->validate([
            'name' => [$req, 'string', 'max:120'],
            'site_id' => ['sometimes', 'nullable', 'uuid'],
            'latitude' => [$req, 'numeric'],
            'longitude' => [$req, 'numeric'],
            'radius_m' => [$req, 'integer', 'min:1', 'max:100000'],
        ]);
        if ((isset($input['latitude']) || isset($input['longitude']))
            && ! GeoPoint::valid((float) ($input['latitude'] ?? 0), (float) ($input['longitude'] ?? 0))) {
            throw new AyniException('validation_failed', 422, (string) trans('attendance.geofences.invalid_point'));
        }
        if (isset($input['site_id']) && ! DB::table('sites')->where('id', $input['site_id'])->whereNull('deleted_at')->exists()) {
            throw new AyniException('validation_failed', 422, (string) trans('attendance.geofences.site_unknown'));
        }

        return $input;
    }

    /**
     * @return array<string, mixed>
     */
    private function view(AttendanceGeofence $g): array
    {
        $status = $g->is_active ? 'active' : 'archived';

        return [
            'id' => (string) $g->id,
            'name' => $g->name,
            'site_id' => $g->site_id,
            'site_name' => $g->site_id === null ? null : DB::table('sites')->where('id', $g->site_id)->value('name'),
            'latitude' => (float) $g->latitude,
            'longitude' => (float) $g->longitude,
            'radius_m' => (int) $g->radius_m,
            'status' => $status,
            'allowed_actions' => $this->machine->allowedActions($status),
            'created_at' => $g->created_at === null ? null : CarbonImmutable::parse($g->created_at)->toIso8601String(),
            'updated_at' => $g->updated_at === null ? null : CarbonImmutable::parse($g->updated_at)->toIso8601String(),
        ];
    }
}
