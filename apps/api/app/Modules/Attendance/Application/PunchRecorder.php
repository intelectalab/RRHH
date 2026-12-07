<?php

namespace App\Modules\Attendance\Application;

use App\Modules\Attendance\Infrastructure\Models\AttendancePunch;
use App\Shared\Audit\AuditLogger;
use App\Shared\Exceptions\AyniException;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\OutboxService;
use App\Shared\Settings\ParameterResolver;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * ASI-1 · Registro de marcaciones inalterable (C-07, DS 004-2006-TR, RN-ASI-01).
 *
 * Toda marca entra por aquí, venga de la web, el kiosko, un reloj, una importación o una sincronización: se
 * inserta (nunca se actualiza), queda en auditoría y sale el evento attendance.punched.v1 por el outbox en la
 * misma transacción. Una marca fuera de la política no se descarta: queda observada (ASI-2).
 *  - RN-ASI-14: otra marca del mismo tipo dentro de asistencia.ventana_duplicado_segundos → duplicada.
 *  - Método fuera de asistencia.metodos_permitidos → observación «method_not_allowed».
 *  - client_id repite una marca ya recibida → se devuelve la existente (sincronización idempotente, RN-ASI-09).
 */
final class PunchRecorder
{
    /** Medios que no son una forma de marcar del colaborador: la política de métodos no los observa. */
    private const ADMINISTRATIVE = ['import', 'manual'];

    public function __construct(
        private readonly ParameterResolver $parameters,
        private readonly AuditLogger $audit,
        private readonly OutboxService $outbox,
        private readonly EmploymentClock $clock,
        private readonly PunchLedger $ledger,
    ) {}

    /**
     * @param  array{employment_id: string, kind: string, method: string, punched_at?: CarbonInterface|null, device_recorded_at?: CarbonInterface|null, is_offline?: bool, attendance_device_id?: string|null, site_id?: string|null, client_id?: string|null, source_ref?: string|null, ip?: string|null, registered_by_user_id?: string|null, observations?: list<string>, latitude?: float|null, longitude?: float|null, accuracy_m?: float|null, geofence_id?: string|null, within_geofence?: bool|null, selfie_file_id?: string|null, liveness_score?: float|null}  $data
     * @return array{punch: AttendancePunch, created: bool}
     */
    public function record(array $data): array
    {
        $clientId = $data['client_id'] ?? null;
        if ($clientId !== null) {
            $existing = AttendancePunch::query()->where('client_id', $clientId)->first();
            if ($existing instanceof AttendancePunch) {
                if ($existing->employment_id !== $data['employment_id']) {
                    throw new AyniException('client_id_conflict', 409, (string) trans('attendance.punches.client_id_conflict'));
                }

                return ['punch' => $existing, 'created' => false];
            }
        }
        if (! in_array($data['kind'], AttendancePunch::KINDS, true) || ! in_array($data['method'], AttendancePunch::METHODS, true)) {
            throw new AyniException('validation_failed', 422, (string) trans('attendance.punches.invalid_kind'));
        }

        $at = CarbonImmutable::instance($data['punched_at'] ?? CarbonImmutable::now())->utc();
        $context = $this->clock->of($data['employment_id'], $at);
        $observations = $data['observations'] ?? [];

        $allowed = $this->parameters->value('asistencia.metodos_permitidos', $context['legal_entity_id']);
        if (! in_array($data['method'], self::ADMINISTRATIVE, true) && is_array($allowed) && ! in_array($data['method'], $allowed, true)) {
            $observations[] = 'method_not_allowed';
        }

        $window = (int) $this->parameters->value('asistencia.ventana_duplicado_segundos', $context['legal_entity_id']);
        $duplicate = $window > 0 && $this->ledger->effectiveQuery()
            ->where('employment_id', $data['employment_id'])->where('kind', $data['kind'])
            ->whereBetween('punched_at', [$at->subSeconds($window), $at->addSeconds($window)])
            ->exists();
        if ($duplicate) {
            $observations[] = 'duplicate';
        }
        $observations = array_values(array_unique($observations));

        try {
            $punch = DB::transaction(function () use ($data, $at, $context, $observations, $duplicate, $clientId): AttendancePunch {
                $punch = new AttendancePunch;
                $punch->fill([
                    'employment_id' => $data['employment_id'],
                    'punched_at' => $at,
                    'kind' => $data['kind'],
                    'method' => $data['method'],
                    'attendance_device_id' => $data['attendance_device_id'] ?? null,
                    'site_id' => $data['site_id'] ?? $context['site_id'],
                    'registered_by_user_id' => $data['registered_by_user_id'] ?? null,
                    'is_offline' => $data['is_offline'] ?? false,
                    'device_recorded_at' => $data['device_recorded_at'] ?? null,
                    'client_id' => $clientId,
                    'source_ref' => $data['source_ref'] ?? null,
                    'ip' => $data['ip'] ?? null,
                    'entry_type' => 'original',
                    'is_duplicate' => $duplicate,
                    'observations' => $observations === [] ? null : '{'.implode(',', $observations).'}',
                    // ASI-3 · Evidencia de la app: ubicación, geocerca y selfie (el archivo vive fuera de la base).
                    'latitude' => $data['latitude'] ?? null,
                    'longitude' => $data['longitude'] ?? null,
                    'accuracy_m' => $data['accuracy_m'] ?? null,
                    'geofence_id' => $data['geofence_id'] ?? null,
                    'within_geofence' => $data['within_geofence'] ?? null,
                    'selfie_file_id' => $data['selfie_file_id'] ?? null,
                    'liveness_score' => $data['liveness_score'] ?? null,
                ]);
                $punch->save();
                $this->afterInsert($punch, 'attendance.punch.recorded', null, null);

                return $punch;
            });
        } catch (QueryException $e) {
            // Dos sincronizaciones simultáneas con el mismo client_id: gana la primera (índice único).
            $existing = $clientId === null ? null : AttendancePunch::query()->where('client_id', $clientId)->first();
            if ($existing instanceof AttendancePunch) {
                return ['punch' => $existing, 'created' => false];
            }
            throw $e;
        }

        return ['punch' => $punch->refresh(), 'created' => true];
    }

    /**
     * RN-ASI-01 · Corrige o anula una marca con otra fila enlazada (motivo y autor). La original no cambia.
     * Solo se corrige la última versión: una marca ya reemplazada, una anulación o una duplicada → 409.
     *
     * @param  array{punched_at?: CarbonInterface|null, kind?: string|null, annul?: bool, reason: string, correction_request_id?: string|null}  $input
     */
    public function correct(AttendancePunch $target, array $input, ?string $userId): AttendancePunch
    {
        $replaced = $this->ledger->replaced([(string) $target->id]) !== [];
        if ($replaced || $target->entry_type === 'annulment' || (bool) $target->is_duplicate) {
            throw new AyniException('invalid_transition', 409, (string) trans('attendance.punches.not_correctable'));
        }
        $annul = (bool) ($input['annul'] ?? false);
        $kind = $annul ? (string) $target->kind : (string) ($input['kind'] ?? $target->kind);
        $at = $annul || ! isset($input['punched_at']) ? CarbonImmutable::parse($target->punched_at) : CarbonImmutable::instance($input['punched_at']);
        if (! $annul && $kind === $target->kind && $at->equalTo(CarbonImmutable::parse($target->punched_at))) {
            throw new AyniException('validation_failed', 422, (string) trans('attendance.punches.correction_no_change'));
        }

        return DB::transaction(function () use ($target, $annul, $kind, $at, $input, $userId): AttendancePunch {
            $row = new AttendancePunch;
            $row->fill([
                'employment_id' => $target->employment_id,
                'punched_at' => $at->utc(),
                'kind' => $kind,
                'method' => 'manual',
                'attendance_device_id' => $target->attendance_device_id,
                'site_id' => $target->site_id,
                'registered_by_user_id' => $userId,
                'entry_type' => $annul ? 'annulment' : 'correction',
                'corrects_punch_id' => $target->id,
                'correction_reason' => $input['reason'],
                'correction_request_id' => $input['correction_request_id'] ?? null,
                'source_ref' => $target->source_ref,
            ]);
            $row->save();
            $this->afterInsert($row, $annul ? 'attendance.punch.annulled' : 'attendance.punch.corrected', $this->snapshot($target), $input['reason']);

            return $row->refresh();
        });
    }

    /**
     * ASI-9 · Marca omitida regularizada: una marca nueva de medio «manual», con el motivo y la solicitud aprobada
     * que la originó; no reemplaza a ninguna otra.
     */
    public function insertManual(string $employmentId, string $kind, CarbonInterface $at, string $reason, ?string $userId, ?string $correctionRequestId): AttendancePunch
    {
        $context = $this->clock->of($employmentId, $at);

        return DB::transaction(function () use ($employmentId, $kind, $at, $reason, $userId, $correctionRequestId, $context): AttendancePunch {
            $row = new AttendancePunch;
            $row->fill([
                'employment_id' => $employmentId,
                'punched_at' => CarbonImmutable::instance($at)->utc(),
                'kind' => $kind,
                'method' => 'manual',
                'site_id' => $context['site_id'],
                'registered_by_user_id' => $userId,
                'entry_type' => 'original',
                'correction_reason' => $reason,
                'correction_request_id' => $correctionRequestId,
            ]);
            $row->save();
            $this->afterInsert($row, 'attendance.punch.regularized', null, $reason);

            return $row->refresh();
        });
    }

    /**
     * @param  array<string, mixed>|null  $before
     */
    private function afterInsert(AttendancePunch $punch, string $action, ?array $before, ?string $reason): void
    {
        $this->audit->record($action, 'attendance_punch', (string) $punch->id, $before, $this->snapshot($punch), $reason);
        $this->outbox->record(DomainEventTypes::ATTENDANCE_PUNCHED, 'attendance_punch', (string) $punch->id, [
            'punch_id' => (string) $punch->id,
            'employee_id' => (string) $punch->employment_id,
            'punch_time' => CarbonImmutable::parse($punch->punched_at)->toIso8601String(),
            'direction' => (string) $punch->kind,
            'method' => (string) $punch->method,
            'entry_type' => (string) $punch->entry_type,
            'corrects_punch_id' => $punch->corrects_punch_id,
            'is_duplicate' => (bool) $punch->is_duplicate,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function snapshot(AttendancePunch $punch): array
    {
        return [
            'employment_id' => $punch->employment_id,
            'punched_at' => CarbonImmutable::parse($punch->punched_at)->toIso8601String(),
            'kind' => $punch->kind,
            'method' => $punch->method,
            'entry_type' => $punch->entry_type,
            'corrects_punch_id' => $punch->corrects_punch_id,
            'observations' => $this->ledger->observations($punch),
            'is_duplicate' => (bool) $punch->is_duplicate,
        ];
    }
}
