<?php

namespace App\Modules\Attendance\Infrastructure\Integrations;

use App\Modules\Attendance\Application\ClockIngestion;
use App\Modules\Attendance\Infrastructure\Models\AttendanceDevice;
use App\Modules\Attendance\Infrastructure\Models\AttendanceDeviceUserMap;
use App\Shared\Integrations\Sync\SyncContext;
use App\Shared\Integrations\Sync\SyncHandler;
use App\Shared\Time\LocalDate;
use Illuminate\Support\Facades\DB;

/**
 * INT-4 · Relojes biométricos conectados por el marco de integraciones, sin programar: el reloj se vincula a la
 * integración del fabricante desde la configuración del dispositivo.
 *
 * - workers: habilita en el reloj a los trabajadores vigentes de su sede (código de trabajador y nombre) y guarda el
 *   mapeo del identificador del reloj a la relación laboral.
 * - punches: lee las marcas del reloj desde el último cursor y las ingresa como marcaciones con su origen
 *   («integration:<id>») por la misma ingesta de ASI-7: un reloj que reenvía marcas ya recibidas no duplica y las
 *   marcas siguen siendo inalterables (RN-INT-07).
 */
final class BiometricSyncHandler implements SyncHandler
{
    public function __construct(private readonly ClockIngestion $ingestion) {}

    public function categories(): array
    {
        return ['biometric'];
    }

    public function resources(): array
    {
        return ['workers', 'punches'];
    }

    public function direction(string $resource): string
    {
        return $resource === 'workers' ? 'outbound' : 'inbound';
    }

    public function run(SyncContext $context, string $resource): array
    {
        $total = 0;
        $failed = 0;
        $log = [];
        foreach (AttendanceDevice::query()->where('integration_id', $context->integrationId)->orderBy('code')->get() as $device) {
            if ($device->status !== 'active') {
                $log[] = ['key' => $device->code, 'message' => (string) trans('integrations.sync.device_inactive')];

                continue;
            }
            $extra = ['device_serial' => $device->serial_number, 'device_code' => $device->code];
            if ($resource === 'workers') {
                $records = $this->workers($device);
                $total += count($records);
                foreach ($context->push('device_users', $records, 'workers:'.$device->id.':'.hash('sha256', (string) json_encode($records)), $extra) as $r) {
                    if (! $r['ok']) {
                        $failed++;
                        $log[] = ['key' => $device->code.':'.$r['key'], 'message' => (string) $r['error']];

                        continue;
                    }
                    $code = $this->codeOf($records, $r['key']);
                    if ($code !== null) {
                        AttendanceDeviceUserMap::query()->updateOrCreate(['attendance_device_id' => $device->id, 'device_user_id' => $code], ['employment_id' => $r['key']]);
                    }
                }
                DB::table('attendance_devices')->where('id', $device->id)->update(['last_sync_at' => now()]);

                continue;
            }
            $cursor = $context->externalId('device_cursor', (string) $device->id);
            $page = $context->pull('punches', $cursor, $extra);
            $marks = array_map(fn (array $p): array => ['device_user_id' => (string) ($p['device_user_id'] ?? ''), 'punched_at' => (string) ($p['punched_at'] ?? ''),
                'kind' => isset($p['kind']) ? (string) $p['kind'] : null], $page['records']);
            $summary = $this->ingestion->ingest($device, $marks, 'api', 'integration:'.$context->integrationId, $context->userId);
            $total += $summary['received'];
            $failed += count($summary['rejected']);
            $log[] = ['key' => $device->code, 'recorded' => $summary['recorded'], 'already_received' => $summary['already_received'], 'unmatched' => $summary['unmatched'], 'rejected' => count($summary['rejected'])];
            if ($page['next_cursor'] !== null) {
                $context->map('device_cursor', (string) $device->id, $page['next_cursor']);
            }
        }

        return ['total' => $total, 'failed' => $failed, 'log' => $log];
    }

    /** @return list<array{key: string, device_user_id: string, name: string}> */
    private function workers(AttendanceDevice $device): array
    {
        return array_values(DB::table('employments AS e')->join('people AS p', 'p.id', '=', 'e.person_id')->whereNull('e.deleted_at')->where('e.status', 'active')->whereNotNull('e.employee_code')
            ->when($device->site_id !== null, fn ($q) => $q->whereExists(fn ($w) => $w->selectRaw('1')->from('employment_assignments AS a')->whereColumn('a.employment_id', 'e.id')
                ->where('a.site_id', $device->site_id)->whereNull('a.deleted_at')->where('a.valid_from', '<=', LocalDate::string())->where(fn ($v) => $v->whereNull('a.valid_to')->orWhere('a.valid_to', '>=', LocalDate::string()))))
            ->orderBy('e.employee_code')->get(['e.id', 'e.employee_code', 'p.first_names', 'p.paternal_surname'])
            ->map(fn (\stdClass $r): array => ['key' => (string) $r->id, 'device_user_id' => (string) $r->employee_code, 'name' => trim($r->first_names.' '.$r->paternal_surname)])
            ->all());
    }

    /** @param  list<array{key: string, device_user_id: string, name: string}>  $records */
    private function codeOf(array $records, string $key): ?string
    {
        foreach ($records as $r) {
            if ($r['key'] === $key) {
                return $r['device_user_id'];
            }
        }

        return null;
    }
}
