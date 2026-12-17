<?php

namespace App\Modules\Attendance\Application;

use App\Modules\Attendance\Infrastructure\Models\AttendanceDevice;
use App\Shared\Audit\AuditLogger;
use App\Shared\Exceptions\AyniException;
use App\Shared\Exceptions\ModuleNotEnabledException;
use App\Shared\Permissions\ModuleGate;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * ASI-4 · ASI-7 · Dispositivos autorizados de marcación (kiosko, reloj biométrico, conector por API).
 *
 * La credencial del dispositivo se muestra una sola vez al crearlo o rotarla; en base queda solo su hash
 * (sha256). Las rutas del dispositivo no usan sesión: se busca el dispositivo en la organización resuelta por
 * el host (otra organización → 404), luego se exige su credencial (401) y que esté activo (403).
 */
final class DeviceRegistry
{
    public function __construct(private readonly AuditLogger $audit, private readonly ModuleGate $modules) {}

    /**
     * @param  array<string, mixed>  $input
     * @return array{device: AttendanceDevice, token: string}
     */
    public function create(array $input): array
    {
        if (AttendanceDevice::query()->where('code', $input['code'])->exists()) {
            throw new AyniException('conflict', 409, (string) trans('attendance.devices.code_exists'));
        }
        $token = $this->newToken();

        return DB::transaction(function () use ($input, $token): array {
            $device = new AttendanceDevice;
            $device->fill($input + ['device_token_hash' => hash('sha256', $token), 'token_rotated_at' => CarbonImmutable::now(), 'status' => 'active'])->save();
            $this->audit->record('attendance.device.created', 'attendance_device', (string) $device->id, null, $this->snapshot($device));

            return ['device' => $device->refresh(), 'token' => $token];
        });
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function update(AttendanceDevice $device, array $input): AttendanceDevice
    {
        if (isset($input['code']) && $input['code'] !== $device->code && AttendanceDevice::query()->where('code', $input['code'])->exists()) {
            throw new AyniException('conflict', 409, (string) trans('attendance.devices.code_exists'));
        }
        $before = $this->snapshot($device);
        $device->fill($input)->save();
        $this->audit->record('attendance.device.updated', 'attendance_device', (string) $device->id, $before, $this->snapshot($device));

        return $device->refresh();
    }

    /** Habilitar (inactive|lost → active) o deshabilitar (active → inactive); si no procede, 409. */
    public function transition(AttendanceDevice $device, string $action, ?string $reason): AttendanceDevice
    {
        [$from, $to] = $action === 'disable' ? [['active'], 'inactive'] : [['inactive', 'lost'], 'active'];
        if (! in_array($device->status, $from, true)) {
            throw new AyniException('invalid_transition', 409, (string) trans('attendance.devices.invalid_transition'));
        }
        $before = $this->snapshot($device);
        $device->fill(['status' => $to])->save();
        $this->audit->record('attendance.device.'.$action.'d', 'attendance_device', (string) $device->id, $before, $this->snapshot($device), $reason);

        return $device->refresh();
    }

    public function rotate(AttendanceDevice $device): string
    {
        $token = $this->newToken();
        $device->fill(['device_token_hash' => hash('sha256', $token), 'token_rotated_at' => CarbonImmutable::now()])->save();
        $this->audit->record('attendance.device.token_rotated', 'attendance_device', (string) $device->id, null, ['token_rotated_at' => CarbonImmutable::now()->toIso8601String()]);

        return $token;
    }

    /**
     * Dispositivo que llama sin sesión: de esta organización (404), con su credencial (401), activo (403) y con
     * el módulo de asistencia contratado (403 module_not_enabled).
     */
    public function authenticate(Request $request, string $deviceId): AttendanceDevice
    {
        abort_unless(preg_match('/^[0-9a-f-]{36}$/i', $deviceId) === 1, 404);
        $device = AttendanceDevice::query()->whereKey($deviceId)->first();
        abort_unless($device instanceof AttendanceDevice, 404);
        $token = (string) ($request->header('X-Device-Token') ?? $request->bearerToken() ?? '');
        if ($token === '' || $device->device_token_hash === null || ! hash_equals((string) $device->device_token_hash, hash('sha256', $token))) {
            throw new AyniException('unauthenticated', 401, (string) trans('attendance.devices.bad_token'));
        }
        if (! $this->modules->isEnabled('attendance')) {
            throw new ModuleNotEnabledException('attendance');
        }
        if ($device->status !== 'active') {
            throw new AyniException('device_disabled', 403, (string) trans('attendance.devices.disabled'));
        }

        return $device;
    }

    public function touch(AttendanceDevice $device): void
    {
        DB::table('attendance_devices')->where('id', $device->id)->update(['last_sync_at' => CarbonImmutable::now()]);
    }

    /**
     * @return array<string, mixed>
     */
    public function snapshot(AttendanceDevice $device): array
    {
        return $device->only(['code', 'name', 'kind', 'site_id', 'serial_number', 'timezone', 'connector', 'integration_id', 'status']);
    }

    private function newToken(): string
    {
        return 'gdt_'.Str::random(48);
    }
}
