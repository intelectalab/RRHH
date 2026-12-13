<?php

namespace App\Modules\Attendance\Http\Controllers;

use App\Modules\Attendance\Application\ClockIngestion;
use App\Modules\Attendance\Application\DeviceRegistry;
use App\Modules\Attendance\Infrastructure\Models\AttendanceDevice;
use App\Modules\Attendance\Infrastructure\Models\AttendanceDeviceUserMap;
use App\Shared\Audit\AuditLogger;
use App\Shared\Exceptions\AyniException;
use App\Shared\Permissions\DataScope;
use App\Shared\Permissions\EffectivePermissions;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * ASI-4 · ASI-7 · Dispositivos de marcación (esquema PunchDevice): kioskos, relojes y conectores por API, cada
 * uno con su sede y zona horaria; habilitar y deshabilitar son acciones (regla 3). La credencial del
 * dispositivo viaja una sola vez (al crearlo o rotarla). Mapeo de identificadores del reloj y carga de su
 * archivo de marcas por RRHH.
 */
final class PunchDeviceController
{
    public function __construct(
        private readonly DeviceRegistry $devices,
        private readonly ClockIngestion $ingestion,
        private readonly DataScope $scope,
        private readonly AuditLogger $audit,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $input = $request->validate([
            'filter' => ['sometimes', 'array'],
            'filter.status' => ['sometimes', 'in:active,inactive,lost'],
            'filter.kind' => ['sometimes', 'in:'.implode(',', AttendanceDevice::KINDS)],
            'filter.site_id' => ['sometimes', 'uuid'],
            'q' => ['sometimes', 'nullable', 'string', 'max:100'],
        ]);
        $filter = $input['filter'] ?? [];
        $term = trim((string) ($input['q'] ?? ''));
        $rows = AttendanceDevice::query()
            ->when(isset($filter['status']), fn ($q) => $q->where('status', $filter['status']))
            ->when(isset($filter['kind']), fn ($q) => $q->where('kind', $filter['kind']))
            ->when(isset($filter['site_id']), fn ($q) => $q->where('site_id', $filter['site_id']))
            ->when($term !== '', fn ($q) => $q->where(fn ($w) => $w->where('name', 'ilike', '%'.$term.'%')->orWhere('code', 'ilike', '%'.$term.'%')))
            ->orderBy('name')->get();

        return response()->json(['data' => $rows->map(fn (AttendanceDevice $d): array => $this->view($request, $d))->values()->all(), 'meta' => ['total' => $rows->count()]]);
    }

    public function store(Request $request): JsonResponse
    {
        $input = $this->validated($request, true);
        $created = $this->devices->create($input);

        return response()->json(['data' => $this->view($request, $created['device']) + ['device_token' => $created['token']]], 201);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        return response()->json(['data' => $this->view($request, $this->find($id))]);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $device = $this->find($id);
        $input = $this->validated($request, false);

        return response()->json(['data' => $this->view($request, $this->devices->update($device, $input))]);
    }

    public function disable(Request $request, string $id): JsonResponse
    {
        return $this->transition($request, $id, 'disable');
    }

    public function enable(Request $request, string $id): JsonResponse
    {
        return $this->transition($request, $id, 'enable');
    }

    public function rotateToken(Request $request, string $id): JsonResponse
    {
        $device = $this->find($id);
        $token = $this->devices->rotate($device);

        return response()->json(['data' => $this->view($request, $device->refresh()) + ['device_token' => $token]]);
    }

    public function userMaps(Request $request, string $id): JsonResponse
    {
        $device = $this->find($id);
        $rows = DB::table('attendance_device_user_maps as m')
            ->join('employments as e', 'e.id', '=', 'm.employment_id')->join('people as p', 'p.id', '=', 'e.person_id')
            ->where('m.attendance_device_id', $device->id)->orderBy('m.device_user_id')
            ->get(['m.id', 'm.device_user_id', 'm.employment_id', 'e.employee_code', 'p.first_names', 'p.paternal_surname', 'p.maternal_surname']);

        return response()->json(['data' => $rows->map(fn ($r): array => [
            'id' => (string) $r->id, 'device_user_id' => $r->device_user_id, 'employment_id' => (string) $r->employment_id,
            'employee_code' => $r->employee_code, 'employee_name' => trim($r->first_names.' '.$r->paternal_surname.' '.($r->maternal_surname ?? '')),
        ])->values()->all()]);
    }

    /** Guarda (o cambia) a quién corresponde un identificador del reloj. */
    public function saveUserMap(Request $request, string $id): JsonResponse
    {
        $device = $this->find($id);
        $input = $request->validate([
            'device_user_id' => ['required', 'string', 'max:50'],
            'employment_id' => ['required', 'uuid'],
        ]);
        $this->assertEmployment($request, (string) $input['employment_id']);
        $map = AttendanceDeviceUserMap::query()->where('attendance_device_id', $device->id)->where('device_user_id', $input['device_user_id'])->first()
            ?? new AttendanceDeviceUserMap(['attendance_device_id' => $device->id, 'device_user_id' => $input['device_user_id']]);
        $before = $map->exists ? ['employment_id' => $map->employment_id] : null;
        $map->fill(['employment_id' => $input['employment_id']])->save();
        $this->audit->record('attendance.device_user_map.saved', 'attendance_device', (string) $device->id, $before, ['device_user_id' => $input['device_user_id'], 'employment_id' => $input['employment_id']]);

        return response()->json(['data' => ['id' => (string) $map->id, 'device_user_id' => $map->device_user_id, 'employment_id' => $map->employment_id]]);
    }

    /** ASI-7 · RRHH sube el archivo de marcas descargado del reloj (mismo resultado que la API). */
    public function punchFile(Request $request, string $id): JsonResponse
    {
        $device = $this->find($id);
        $request->validate(['file' => ['required', 'file', 'max:10240']]);
        /** @var UploadedFile $file */
        $file = $request->file('file');
        $marks = $this->ingestion->parser($device)->parse((string) file_get_contents((string) $file->getRealPath()));
        $user = $request->user();
        $summary = $this->ingestion->ingest($device, $marks, 'file', 'file:'.$device->code.':'.mb_substr($file->getClientOriginalName(), 0, 80), $user === null ? null : (string) $user->getAuthIdentifier());

        return response()->json(['data' => $summary]);
    }

    private function transition(Request $request, string $id, string $action): JsonResponse
    {
        $device = $this->find($id);
        $input = $request->validate(['reason' => ['sometimes', 'nullable', 'string', 'max:500']]);

        return response()->json(['data' => $this->view($request, $this->devices->transition($device, $action, $input['reason'] ?? null))]);
    }

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request, bool $creating): array
    {
        $req = $creating ? 'required' : 'sometimes';
        $input = $request->validate([
            'code' => [$req, 'string', 'max:40'],
            'name' => [$req, 'string', 'max:120'],
            'kind' => [$req, Rule::in(AttendanceDevice::KINDS)],
            'site_id' => ['sometimes', 'nullable', 'uuid'],
            'serial_number' => ['sometimes', 'nullable', 'string', 'max:80'],
            'timezone' => ['sometimes', 'nullable', 'timezone:all'],
            'connector' => ['sometimes', Rule::in(AttendanceDevice::CONNECTORS)],
            'integration_id' => ['sometimes', 'nullable', 'uuid'],
            'status' => ['prohibited'],
        ]);
        // INT-4 · El reloj se conecta a la integración de su fabricante desde la configuración, sin programar.
        if (isset($input['integration_id']) && ! DB::table('integrations AS i')->join('integration_connectors AS c', 'c.code', '=', 'i.connector_code')
            ->where('i.id', $input['integration_id'])->where('c.category', 'biometric')->whereNull('i.deleted_at')->exists()) {
            throw new AyniException('validation_failed', 422, (string) trans('integrations.errors.integration_unknown'),
                [['field' => 'integration_id', 'rule' => 'exists', 'message' => (string) trans('integrations.errors.integration_unknown')]]);
        }
        if (isset($input['site_id']) && ! DB::table('sites')->where('id', $input['site_id'])->whereNull('deleted_at')->exists()) {
            throw new AyniException('validation_failed', 422, (string) trans('attendance.devices.site_unknown'));
        }

        return $input;
    }

    private function find(string $id): AttendanceDevice
    {
        abort_unless(preg_match('/^[0-9a-f-]{36}$/i', $id) === 1, 404);
        $device = AttendanceDevice::query()->whereKey($id)->first();
        abort_unless($device instanceof AttendanceDevice, 404);

        return $device;
    }

    private function assertEmployment(Request $request, string $employmentId): void
    {
        $query = DB::table('employments')->where('employments.id', $employmentId)->whereNull('deleted_at');
        $this->scope->applyEmployment($query, $request, 'time.devices.update', 'employments.id');
        if (! $query->exists()) {
            throw new AyniException('validation_failed', 422, (string) trans('attendance.punches.employment_unknown'));
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function view(Request $request, AttendanceDevice $d): array
    {
        $site = $d->site_id === null ? null : DB::table('sites')->where('id', $d->site_id)->value('name');
        $integration = $d->integration_id === null ? null : DB::table('integrations')->where('id', $d->integration_id)->first(['name', 'status']);
        $actions = [];
        $perms = $request->attributes->get('effective_permissions');
        $can = fn (string $p): bool => $perms instanceof EffectivePermissions && $perms->has($p);
        if ($d->status === 'active' && $can('time.devices.disable')) {
            $actions[] = 'disable';
        }
        if ($d->status !== 'active' && $can('time.devices.enable')) {
            $actions[] = 'enable';
        }
        if ($can('time.devices.update')) {
            array_push($actions, 'update', 'rotate_token');
        }

        return [
            'id' => (string) $d->id,
            'code' => $d->code,
            'name' => $d->name,
            'kind' => $d->kind,
            'site_id' => $d->site_id,
            'site_name' => $site,
            'serial_number' => $d->serial_number,
            'timezone' => $d->timezone,
            'connector' => $d->connector,
            'integration_id' => $d->integration_id,
            'integration_name' => $integration?->name,
            'integration_status' => $integration?->status,
            'status' => $d->status,
            'last_sync_at' => $d->last_sync_at === null ? null : CarbonImmutable::parse($d->last_sync_at)->toIso8601String(),
            'token_rotated_at' => $d->token_rotated_at === null ? null : CarbonImmutable::parse($d->token_rotated_at)->toIso8601String(),
            'pending_unmatched' => DB::table('attendance_unmatched_punches')->where('attendance_device_id', $d->id)->where('status', 'pending')->count(),
            'allowed_actions' => $actions,
            'created_at' => CarbonImmutable::parse($d->created_at)->toIso8601String(),
            'updated_at' => CarbonImmutable::parse($d->updated_at)->toIso8601String(),
        ];
    }
}
