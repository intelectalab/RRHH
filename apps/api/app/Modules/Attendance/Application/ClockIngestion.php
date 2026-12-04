<?php

namespace App\Modules\Attendance\Application;

use App\Modules\Attendance\Domain\ClockFileParser;
use App\Modules\Attendance\Infrastructure\Connectors\GenericCsvParser;
use App\Modules\Attendance\Infrastructure\Connectors\ZkAttlogParser;
use App\Modules\Attendance\Infrastructure\Models\AttendanceDevice;
use App\Modules\Attendance\Infrastructure\Models\AttendanceDeviceUserMap;
use App\Modules\Attendance\Infrastructure\Models\AttendancePunch;
use App\Modules\Attendance\Infrastructure\Models\AttendanceUnmatchedPunch;
use App\Shared\Audit\AuditLogger;
use App\Shared\Exceptions\AyniException;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * ASI-7 · Ingesta de marcas de relojes biométricos y conectores, por API o por archivo, con el mismo resultado.
 *
 * - La clave de cada marca sale del dispositivo, el identificador del usuario en el reloj y la hora: reenviar el
 *   mismo lote (o el archivo con las mismas marcas que ya llegaron por API) no duplica (regla 9).
 * - El identificador se traduce a la relación laboral con el mapeo del dispositivo; sin mapeo, la marca queda en
 *   la bandeja de no mapeadas para resolverla o descartarla.
 * - Una hora sin zona es hora local del reloj (zona del dispositivo, de su sede o de la empresa).
 * - Sin tipo de marca, se alterna con la marca anterior del día (entrada, salida…).
 */
final class ClockIngestion
{
    public function __construct(
        private readonly PunchRecorder $recorder,
        private readonly PunchLedger $ledger,
        private readonly EmploymentClock $clock,
        private readonly AuditLogger $audit,
    ) {}

    public function parser(AttendanceDevice $device): ClockFileParser
    {
        return $device->connector === 'zk_attlog' ? new ZkAttlogParser : new GenericCsvParser;
    }

    /**
     * @param  list<array<string, mixed>>  $marks  device_user_id, punched_at, kind?, line?
     * @return array{received: int, recorded: int, already_received: int, duplicates: int, unmatched: int, rejected: list<array{line: int, error: string}>}
     */
    public function ingest(AttendanceDevice $device, array $marks, string $source, ?string $sourceRef, ?string $userId): array
    {
        $summary = ['received' => count($marks), 'recorded' => 0, 'already_received' => 0, 'duplicates' => 0, 'unmatched' => 0, 'rejected' => []];
        $timezone = $this->deviceTimezone($device);
        $normalized = [];
        foreach ($marks as $i => $mark) {
            $line = (int) ($mark['line'] ?? $i + 1);
            if (isset($mark['error'])) {
                $summary['rejected'][] = ['line' => $line, 'error' => (string) $mark['error']];

                continue;
            }
            $userKey = trim((string) ($mark['device_user_id'] ?? ''));
            $at = $this->time((string) ($mark['punched_at'] ?? ''), $timezone);
            $kind = isset($mark['kind']) && $mark['kind'] !== '' ? (string) $mark['kind'] : null;
            if ($userKey === '' || $at === null) {
                $summary['rejected'][] = ['line' => $line, 'error' => 'invalid_value'];

                continue;
            }
            if ($at->isAfter(CarbonImmutable::now()->addDay())) {
                $summary['rejected'][] = ['line' => $line, 'error' => 'future'];

                continue;
            }
            if ($kind !== null && ! in_array($kind, AttendancePunch::KINDS, true)) {
                $summary['rejected'][] = ['line' => $line, 'error' => 'invalid_kind'];

                continue;
            }
            $normalized[] = ['user' => $userKey, 'at' => $at, 'kind' => $kind, 'raw' => $mark];
        }
        usort($normalized, fn (array $a, array $b): int => $a['at'] <=> $b['at']);

        $maps = AttendanceDeviceUserMap::query()->where('attendance_device_id', $device->id)->pluck('employment_id', 'device_user_id');
        foreach ($normalized as $m) {
            $clientId = 'clock:'.$device->id.':'.$m['user'].':'.$m['at']->format('YmdHis');
            $employmentId = $maps[$m['user']] ?? null;
            if ($employmentId === null) {
                if (AttendanceUnmatchedPunch::query()->where('client_id', $clientId)->exists()) {
                    $summary['already_received']++;

                    continue;
                }
                (new AttendanceUnmatchedPunch)->fill([
                    'attendance_device_id' => $device->id, 'device_user_id' => $m['user'], 'punched_at' => $m['at'],
                    'kind' => $m['kind'], 'source' => $source, 'raw_payload' => $m['raw'], 'client_id' => $clientId, 'status' => 'pending',
                ])->save();
                $summary['unmatched']++;

                continue;
            }
            $result = $this->recordFor($device, (string) $employmentId, $m['at'], $m['kind'], $clientId, $sourceRef, $userId);
            if (! $result['created']) {
                $summary['already_received']++;
            } elseif ((bool) $result['punch']->is_duplicate) {
                $summary['duplicates']++;
            } else {
                $summary['recorded']++;
            }
        }
        DB::table('attendance_devices')->where('id', $device->id)->update(['last_sync_at' => CarbonImmutable::now()]);
        $this->audit->record('attendance.clock.ingested', 'attendance_device', (string) $device->id, null, ['source' => $source, 'source_ref' => $sourceRef] + array_diff_key($summary, ['rejected' => true]) + ['rejected' => count($summary['rejected'])]);

        return $summary;
    }

    /**
     * Resuelve una marca de la bandeja asignándole la relación laboral; con $remember guarda el mapeo y resuelve
     * las demás pendientes del mismo identificador. Solo una pendiente se resuelve (409).
     *
     * @return array{resolved: int, item: AttendanceUnmatchedPunch}
     */
    public function resolve(AttendanceUnmatchedPunch $item, string $employmentId, bool $remember, ?string $userId): array
    {
        if ($item->status !== 'pending') {
            throw new AyniException('invalid_transition', 409, (string) trans('attendance.unmatched.not_pending'));
        }

        return DB::transaction(function () use ($item, $employmentId, $remember, $userId): array {
            $device = $item->attendance_device_id === null ? null : AttendanceDevice::query()->find($item->attendance_device_id);
            $items = [$item];
            if ($remember && $device instanceof AttendanceDevice) {
                $map = AttendanceDeviceUserMap::query()->where('attendance_device_id', $device->id)->where('device_user_id', $item->device_user_id)->first()
                    ?? new AttendanceDeviceUserMap(['attendance_device_id' => $device->id, 'device_user_id' => $item->device_user_id]);
                $map->fill(['employment_id' => $employmentId])->save();
                $this->audit->record('attendance.device_user_map.saved', 'attendance_device', (string) $device->id, null, ['device_user_id' => $item->device_user_id, 'employment_id' => $employmentId]);
                $others = AttendanceUnmatchedPunch::query()->where('attendance_device_id', $device->id)
                    ->where('device_user_id', $item->device_user_id)->where('status', 'pending')->whereKeyNot($item->id)->orderBy('punched_at')->get();
                $items = array_merge($items, $others->all());
                usort($items, fn ($a, $b): int => CarbonImmutable::parse($a->punched_at) <=> CarbonImmutable::parse($b->punched_at));
            }
            foreach ($items as $it) {
                $at = CarbonImmutable::parse($it->punched_at);
                $result = $device instanceof AttendanceDevice
                    ? $this->recordFor($device, $employmentId, $at, $it->kind, (string) $it->client_id, 'unmatched:'.$it->id, $userId)
                    : $this->recorder->record(['employment_id' => $employmentId, 'kind' => $it->kind ?? $this->inferKind($employmentId, $at), 'method' => 'import',
                        'punched_at' => $at, 'client_id' => $it->client_id, 'source_ref' => 'unmatched:'.$it->id, 'registered_by_user_id' => $userId]);
                $it->fill(['status' => 'resolved', 'resolved_employment_id' => $employmentId, 'resolved_punch_id' => $result['punch']->id,
                    'resolved_by_user_id' => $userId, 'resolved_at' => CarbonImmutable::now()])->save();
            }
            $this->audit->record('attendance.unmatched.resolved', 'attendance_unmatched_punch', (string) $item->id, ['status' => 'pending'], ['status' => 'resolved', 'employment_id' => $employmentId, 'count' => count($items)]);

            return ['resolved' => count($items), 'item' => $item->refresh()];
        });
    }

    public function discard(AttendanceUnmatchedPunch $item, ?string $reason, ?string $userId): AttendanceUnmatchedPunch
    {
        if ($item->status !== 'pending') {
            throw new AyniException('invalid_transition', 409, (string) trans('attendance.unmatched.not_pending'));
        }
        $item->fill(['status' => 'discarded', 'resolved_by_user_id' => $userId, 'resolved_at' => CarbonImmutable::now()])->save();
        $this->audit->record('attendance.unmatched.discarded', 'attendance_unmatched_punch', (string) $item->id, ['status' => 'pending'], ['status' => 'discarded'], $reason);

        return $item->refresh();
    }

    /** Tipo inferido: alterna con la última marca que cuenta del mismo día local, antes de esta hora. */
    public function inferKind(string $employmentId, CarbonImmutable $at): string
    {
        [$from] = $this->clock->dayBounds($employmentId, $at);
        $last = $this->ledger->effectiveQuery()->where('employment_id', $employmentId)
            ->where('punched_at', '>=', $from)->where('punched_at', '<', $at)
            ->orderByDesc('punched_at')->value('kind');

        return $this->ledger->nextKind(is_string($last) ? $last : null);
    }

    public function deviceTimezone(AttendanceDevice $device): string
    {
        $tz = $device->timezone;
        if (! is_string($tz) || $tz === '') {
            $site = $device->site_id === null ? null : DB::table('sites')->where('id', $device->site_id)->first(['timezone', 'legal_entity_id']);
            $tz = $site?->timezone;
            if ((! is_string($tz) || $tz === '') && $site?->legal_entity_id !== null) {
                $tz = DB::table('legal_entities')->where('id', $site->legal_entity_id)->value('timezone');
            }
        }

        return is_string($tz) && $tz !== '' ? $tz : (string) config('app.timezone', 'UTC');
    }

    /**
     * @return array{punch: AttendancePunch, created: bool}
     */
    private function recordFor(AttendanceDevice $device, string $employmentId, CarbonImmutable $at, ?string $kind, string $clientId, ?string $sourceRef, ?string $userId): array
    {
        $existing = AttendancePunch::query()->where('client_id', $clientId)->first();
        if ($existing instanceof AttendancePunch) {
            return ['punch' => $existing, 'created' => false];
        }

        return $this->recorder->record([
            'employment_id' => $employmentId,
            'kind' => $kind ?? $this->inferKind($employmentId, $at),
            'method' => match ($device->kind) {
                'biometric_clock' => 'biometric', 'api' => 'api', default => 'kiosk',
            },
            'punched_at' => $at,
            'device_recorded_at' => $at,
            'attendance_device_id' => (string) $device->id,
            'site_id' => $device->site_id,
            'client_id' => $clientId,
            'source_ref' => $sourceRef,
            'registered_by_user_id' => $userId,
        ]);
    }

    private function time(string $value, string $timezone): ?CarbonImmutable
    {
        $value = trim($value);
        if ($value === '') {
            return null;
        }
        try {
            $hasZone = preg_match('/(Z|[+-]\d{2}:?\d{2})$/i', $value) === 1;

            return ($hasZone ? CarbonImmutable::parse($value) : CarbonImmutable::parse($value, $timezone))->utc()->startOfSecond();
        } catch (Throwable) {
            return null;
        }
    }
}
