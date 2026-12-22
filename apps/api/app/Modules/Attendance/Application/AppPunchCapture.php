<?php

namespace App\Modules\Attendance\Application;

use App\Modules\Attendance\Infrastructure\Models\AttendancePunch;
use App\Shared\Exceptions\AyniException;
use App\Shared\Files\FileService;
use App\Shared\Files\Models\StoredFile;
use App\Shared\Integrations\IntegrationManager;
use App\Shared\Labor\MasterData;
use App\Shared\Notifications\Notifier;
use App\Shared\Settings\ParameterResolver;
use App\Shared\Time\LocalDate;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * ASI-3 · Marcación desde la app (PWA del portal, ADR 0031) con ubicación, geocerca y selfie.
 *
 * - RN-ASI-07 · Con asistencia.exigir_geocerca y geocercas configuradas, una marca fuera de ellas (o sin ubicación)
 *   se acepta observada («outside_geofence») y avisa al supervisor (el de su cuadrilla o su jefe), o se rechaza si
 *   asistencia.geocerca_fuera = reject. Sin exigencia, la ubicación solo se guarda como dato.
 * - RN-ASI-08 · ADR 0036 (D-16) · Con asistencia.exigir_selfie y consentimiento vigente, la marca exige la foto; sin
 *   consentimiento se ofrece el método alternativo (marca con ubicación, sin foto). La foto se guarda como evidencia
 *   clasificada «restringida» con su fecha de eliminación (asistencia.selfie_retencion_dias) y solo se lee con
 *   time.punches.biometric.view. La detección de vida solo se consulta si la organización la activó, hay
 *   evaluación de impacto biométrica aprobada y la persona consintió; nunca hay reconocimiento facial.
 * - El mismo flujo atiende la marca en línea y la sincronizada sin conexión (ASI-6): la idempotencia por client_id
 *   se comprueba antes de subir la foto, para no guardar evidencia duplicada.
 */
final class AppPunchCapture
{
    public const SELFIE_MIMES = ['image/jpeg', 'image/png', 'image/webp'];

    public function __construct(
        private readonly PunchRecorder $recorder,
        private readonly EmploymentClock $clock,
        private readonly GeofencePolicy $geofences,
        private readonly SelfieConsent $consent,
        private readonly ParameterResolver $parameters,
        private readonly FileService $files,
        private readonly IntegrationManager $integrations,
        private readonly MasterData $masterData,
        private readonly Notifier $notifier,
    ) {}

    /**
     * Condiciones de la marcación en la app para hoy (las muestra el portal; las decide el servidor).
     *
     * @return array{app_allowed: bool, geofence_required: bool, geofence_mode: string, zones: list<array{name: string, radius_m: int}>, selfie_required: bool, selfie_consent: bool, liveness_active: bool}
     */
    public function conditions(string $employmentId, ?CarbonImmutable $at = null): array
    {
        $at ??= CarbonImmutable::now();
        $context = $this->clock->of($employmentId, $at);
        $entity = $context['legal_entity_id'];
        $person = $this->personOf($employmentId);
        $allowed = $this->parameters->value('asistencia.metodos_permitidos', $entity);
        $consent = $this->consent->granted($person);

        return [
            'app_allowed' => ! is_array($allowed) || in_array('app', $allowed, true),
            'geofence_required' => (bool) $this->parameters->value('asistencia.exigir_geocerca', $entity),
            'geofence_mode' => (string) ($this->parameters->value('asistencia.geocerca_fuera', $entity) ?? 'observe'),
            'zones' => array_map(fn (array $z): array => ['name' => $z['name'], 'radius_m' => $z['radius_m']], $this->geofences->zones($employmentId, $at)),
            'selfie_required' => (bool) $this->parameters->value('asistencia.exigir_selfie', $entity) && $consent,
            'selfie_consent' => $consent,
            'liveness_active' => $this->consent->livenessActive($entity, $person),
        ];
    }

    /**
     * @param  array{kind: string, client_id?: string|null, latitude?: float|null, longitude?: float|null, accuracy_m?: float|null, selfie?: string|null, selfie_mime?: string|null}  $input
     *                                                                                                                                                                                        WHA-5 · method = whatsapp: la misma captura con la ubicación compartida en la conversación; como el canal no
     *                                                                                                                                                                                        toma foto, la selfie exigida no bloquea y la marca queda observada («selfie_missing»).
     * @param  array{offline?: bool, recorded_at?: CarbonImmutable|null, observations?: list<string>, ip?: string|null, user_id?: string|null, source_ref?: string, method?: string}  $options
     * @return array{punch: AttendancePunch, created: bool}
     */
    public function capture(string $employmentId, array $input, array $options = []): array
    {
        $clientId = $input['client_id'] ?? null;
        if ($clientId !== null && ($existing = AttendancePunch::query()->where('client_id', $clientId)->first()) instanceof AttendancePunch) {
            if ($existing->employment_id !== $employmentId) {
                throw new AyniException('client_id_conflict', 409, (string) trans('attendance.punches.client_id_conflict'));
            }

            return ['punch' => $existing, 'created' => false];
        }

        $offline = (bool) ($options['offline'] ?? false);
        $at = $options['recorded_at'] ?? CarbonImmutable::now();
        $context = $this->clock->of($employmentId, $at);
        $entity = $context['legal_entity_id'];
        $observations = $options['observations'] ?? [];
        $lat = isset($input['latitude']) ? (float) $input['latitude'] : null;
        $lon = isset($input['longitude']) ? (float) $input['longitude'] : null;

        // RN-ASI-07 · Geocerca.
        $zones = $this->geofences->zones($employmentId, $at);
        $check = $this->geofences->evaluate($zones, $lat, $lon);
        $required = (bool) $this->parameters->value('asistencia.exigir_geocerca', $entity);
        $outside = $required && $check['restricted'] && ! $check['inside'];
        if ($outside) {
            // Una marca hecha sin conexión ya ocurrió: no se rechaza, queda observada.
            if (! $offline && $this->parameters->value('asistencia.geocerca_fuera', $entity) === 'reject') {
                throw new AyniException('outside_geofence', 422, (string) trans('attendance.app.outside_geofence'));
            }
            $observations[] = 'outside_geofence';
        }

        // RN-ASI-08 · Selfie con consentimiento; sin consentimiento, método alternativo.
        $person = $this->personOf($employmentId);
        $consent = $this->consent->granted($person);
        $selfie = isset($input['selfie']) && $input['selfie'] !== '' ? (string) $input['selfie'] : null;
        if ($selfie !== null && ! $consent) {
            throw new AyniException('selfie_consent_required', 422, (string) trans('attendance.app.selfie_consent_required'));
        }
        $method = ($options['method'] ?? 'app') === 'whatsapp' ? 'whatsapp' : 'app';
        if ($selfie === null && $consent && (bool) $this->parameters->value('asistencia.exigir_selfie', $entity)) {
            if (! $offline && $method === 'app') {
                throw new AyniException('selfie_required', 422, (string) trans('attendance.app.selfie_required'));
            }
            $observations[] = 'selfie_missing';
        }

        $fileId = null;
        $score = null;
        if ($selfie !== null) {
            $mime = (string) ($input['selfie_mime'] ?? 'image/jpeg');
            $bytes = base64_decode($selfie, true);
            if ($bytes === false || $bytes === '' || ! in_array($mime, self::SELFIE_MIMES, true)) {
                throw new AyniException('validation_failed', 422, (string) trans('attendance.app.selfie_invalid'));
            }
            if ($this->consent->livenessActive($entity, $person)) {
                $score = round($this->integrations->liveness()->check($bytes, $mime)['score'], 4);
                if ($score < (float) $this->parameters->value('asistencia.umbral_deteccion_vida', $entity)) {
                    $observations[] = 'liveness_failed';
                }
            }
            $fileId = $this->storeSelfie($bytes, $mime, $entity, $options['user_id'] ?? null);
        }

        try {
            $result = $this->recorder->record([
                'employment_id' => $employmentId,
                'kind' => $input['kind'],
                'method' => $method,
                'punched_at' => $at,
                'device_recorded_at' => $offline ? $at : null,
                'is_offline' => $offline,
                'client_id' => $clientId,
                'ip' => $options['ip'] ?? null,
                'registered_by_user_id' => $options['user_id'] ?? null,
                'source_ref' => $options['source_ref'] ?? 'app',
                'observations' => $observations,
                'latitude' => $lat,
                'longitude' => $lon,
                'accuracy_m' => isset($input['accuracy_m']) ? (float) $input['accuracy_m'] : null,
                'geofence_id' => $check['geofence_id'],
                'within_geofence' => $check['restricted'] && $lat !== null ? $check['inside'] : null,
                'selfie_file_id' => $fileId,
                'liveness_score' => $score,
            ]);
        } catch (Throwable $e) {
            if ($fileId !== null) {
                $this->files->delete($fileId);
            }
            throw $e;
        }

        if ($outside && $result['created']) {
            $this->notifySupervisor($result['punch'], $employmentId, $check['distance_m']);
        }

        return $result;
    }

    private function storeSelfie(string $bytes, string $mime, ?string $entity, ?string $userId): string
    {
        $file = $this->files->upload($bytes, 'selfie-'.now()->format('YmdHis').'.'.explode('/', $mime)[1], $mime, null, $userId, StoredFile::CLASSIFICATION_RESTRICTED);
        $days = (int) $this->parameters->value('asistencia.selfie_retencion_dias', $entity);
        DB::table('stored_files')->where('id', $file->id)->update(['retention_until' => LocalDate::today()->addDays(max(1, $days))->toDateString()]);

        return (string) $file->id;
    }

    /** Aviso al supervisor: el de la cuadrilla vigente de la persona o, si no tiene, su jefe. */
    private function notifySupervisor(AttendancePunch $punch, string $employmentId, ?int $distance): void
    {
        $at = CarbonImmutable::parse($punch->punched_at);
        $context = $this->clock->of($employmentId, $at);
        $local = $at->setTimezone($context['timezone']);
        $crewSupervisor = DB::table('attendance_crew_members as m')->join('attendance_crews as c', 'c.id', '=', 'm.attendance_crew_id')
            ->where('m.employment_id', $employmentId)->where('c.status', 'active')->whereNull('c.deleted_at')
            ->where('m.valid_from', '<=', $local->toDateString())
            ->where(fn ($q) => $q->whereNull('m.valid_to')->orWhere('m.valid_to', '>=', $local->toDateString()))
            ->value('c.supervisor_employment_id');
        $supervisor = $crewSupervisor !== null ? (string) $crewSupervisor : $this->masterData->managerAt($employmentId, $local->toDateString());
        $user = $supervisor === null ? null : DB::table('users as u')->join('employments as e', 'e.person_id', '=', 'u.person_id')
            ->where('e.id', $supervisor)->where('u.status', 'active')->whereNull('u.deleted_at')->value('u.id');
        if ($user === null) {
            return;
        }
        $who = DB::table('employments as e')->join('people as p', 'p.id', '=', 'e.person_id')->where('e.id', $employmentId)
            ->first(['p.first_names', 'p.paternal_surname']);
        $this->notifier->notify('attendance.outside_geofence', [(string) $user], [
            'employee' => trim(($who->first_names ?? '').' '.($who->paternal_surname ?? '')),
            'time' => $local->format('H:i'),
            'distance' => $distance === null ? (string) trans('attendance.app.no_location') : (string) trans('attendance.app.distance', ['m' => $distance]),
        ], 'attendance_punch', (string) $punch->id);
    }

    private function personOf(string $employmentId): ?string
    {
        $person = DB::table('employments')->where('id', $employmentId)->value('person_id');

        return $person === null ? null : (string) $person;
    }
}
