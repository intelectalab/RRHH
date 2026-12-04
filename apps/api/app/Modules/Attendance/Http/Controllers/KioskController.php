<?php

namespace App\Modules\Attendance\Http\Controllers;

use App\Modules\Attendance\Application\ClockIngestion;
use App\Modules\Attendance\Application\DeviceRegistry;
use App\Modules\Attendance\Application\EmploymentClock;
use App\Modules\Attendance\Application\KioskCredentials;
use App\Modules\Attendance\Application\PunchRecorder;
use App\Modules\Attendance\Infrastructure\Models\AttendanceDevice;
use App\Modules\Attendance\Infrastructure\Models\AttendancePunch;
use App\Shared\Exceptions\AyniException;
use App\Shared\Imports\ImportLookups;
use App\Shared\Security\BlindIndex;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * ASI-4 · Modo kiosko: una tableta compartida, registrada como dispositivo autorizado de una sede, solo permite
 * marcar. Sin sesión de usuario: se identifica con la credencial del dispositivo (X-Device-Token). El
 * trabajador se identifica con su QR rotativo o con documento y PIN. La respuesta es una confirmación mínima
 * (nombre de pila, tipo y hora): el kiosko no expone otros datos.
 */
final class KioskController
{
    public function __construct(
        private readonly DeviceRegistry $devices,
        private readonly KioskCredentials $credentials,
        private readonly PunchRecorder $recorder,
        private readonly EmploymentClock $clock,
        private readonly ClockIngestion $ingestion,
    ) {}

    public function show(Request $request, string $deviceId): JsonResponse
    {
        $device = $this->devices->authenticate($request, $deviceId);

        return response()->json(['data' => [
            'id' => (string) $device->id,
            'name' => $device->name,
            'site_name' => $device->site_id === null ? null : DB::table('sites')->where('id', $device->site_id)->value('name'),
            'timezone' => $this->ingestion->deviceTimezone($device),
            'server_time' => CarbonImmutable::now()->toIso8601String(),
            'identification' => ['qr', 'pin'],
        ]]);
    }

    public function punch(Request $request, string $deviceId): JsonResponse
    {
        $device = $this->devices->authenticate($request, $deviceId);
        $input = $request->validate([
            'kind' => ['sometimes', 'nullable', 'in:'.implode(',', AttendancePunch::KINDS)],
            'qr_token' => ['required_without:document_number', 'nullable', 'string', 'max:2000'],
            'document_type' => ['sometimes', 'nullable', 'string', 'max:20'],
            'document_number' => ['required_without:qr_token', 'nullable', 'string', 'max:30'],
            'pin' => ['required_with:document_number', 'nullable', 'string', 'max:12'],
        ]);
        if (! empty($input['qr_token'])) {
            $employmentId = $this->credentials->consumeQr((string) $input['qr_token']);
            $method = 'qr';
        } else {
            $employmentId = $this->byDocument($device, (string) ($input['document_type'] ?? 'dni'), (string) $input['document_number']);
            $this->credentials->verifyPin($employmentId, (string) $input['pin']);
            $method = 'pin';
        }
        if (! DB::table('employments')->where('id', $employmentId)->whereIn('status', EmploymentClock::PUNCHABLE)->whereNull('deleted_at')->exists()) {
            throw new AyniException('invalid_credential', 422, (string) trans('attendance.kiosk.not_allowed'));
        }
        $now = CarbonImmutable::now();
        $result = $this->recorder->record([
            'employment_id' => $employmentId,
            'kind' => (string) ($input['kind'] ?? $this->ingestion->inferKind($employmentId, $now)),
            'method' => $method,
            'punched_at' => $now,
            'attendance_device_id' => (string) $device->id,
            'site_id' => $device->site_id,
            'client_id' => 'kiosk:'.$device->id.':'.Str::uuid(),
            'ip' => $request->ip(),
            'source_ref' => 'kiosk:'.$device->code,
        ]);
        $this->devices->touch($device);
        $punch = $result['punch'];
        $tz = $this->clock->of($employmentId, $now)['timezone'];

        return response()->json(['data' => [
            'first_name' => (string) DB::table('employments as e')->join('people as p', 'p.id', '=', 'e.person_id')->where('e.id', $employmentId)->value('p.first_names'),
            'kind' => (string) $punch->kind,
            'local_time' => CarbonImmutable::parse($punch->punched_at)->setTimezone($tz)->format('H:i'),
            'observed' => (bool) $punch->is_duplicate,
        ]], 201);
    }

    /** Relación del documento en la empresa de la sede del kiosko (o en la organización si no tiene sede). */
    private function byDocument(AttendanceDevice $device, string $type, string $number): string
    {
        $normalized = ImportLookups::normalizeDocument($number);
        $hash = BlindIndex::for('national_id', (mb_strtolower(trim($type)) ?: 'dni').':'.$normalized);
        $entity = $device->site_id === null ? null : DB::table('sites')->where('id', $device->site_id)->value('legal_entity_id');
        $id = $normalized === '' ? null : DB::table('employments as e')
            ->join('person_documents as d', 'd.person_id', '=', 'e.person_id')
            ->where('d.number_hash', $hash)->whereNull('d.deleted_at')->whereNull('e.deleted_at')
            ->whereIn('e.status', EmploymentClock::PUNCHABLE)
            ->when($entity !== null, fn ($q) => $q->where('e.legal_entity_id', $entity))
            ->orderByDesc('e.hire_date')->value('e.id');
        if ($id === null) {
            // Mismo mensaje que un PIN errado: el kiosko no revela si el documento existe.
            throw new AyniException('invalid_credential', 422, (string) trans('attendance.kiosk.pin_invalid'));
        }

        return (string) $id;
    }
}
