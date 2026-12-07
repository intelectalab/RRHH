<?php

namespace App\Modules\Attendance\Http\Controllers;

use App\Modules\Attendance\Application\AppPunchCapture;
use App\Modules\Attendance\Application\AttendanceDays;
use App\Modules\Attendance\Application\AttendancePeriods;
use App\Modules\Attendance\Application\EmploymentClock;
use App\Modules\Attendance\Application\PunchPresenter;
use App\Modules\Attendance\Application\PunchRecorder;
use App\Modules\Attendance\Application\WebPunchPolicy;
use App\Modules\Attendance\Infrastructure\Models\AttendancePunch;
use App\Shared\Exceptions\AyniException;
use App\Shared\Files\FileService;
use App\Shared\Permissions\DataScope;
use App\Shared\Permissions\EffectivePermissions;
use App\Shared\Permissions\SensitiveFields;
use App\Shared\Settings\ParameterResolver;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * ASI-1 · ASI-2 · ASI-6 · Marcaciones (ME-13).
 *
 * El alcance se aplica en la consulta (regla 6): el colaborador ve lo suyo, el jefe lo de su equipo y RRHH la
 * organización; fuera del alcance, 404. No hay PATCH ni DELETE: la corrección es otra marca (RN-ASI-01).
 */
final class TimePunchController
{
    private const STATUSES = ['registered', 'with_incident', 'validated', 'replaced', 'duplicate'];

    public function __construct(
        private readonly PunchRecorder $recorder,
        private readonly PunchPresenter $presenter,
        private readonly EmploymentClock $clock,
        private readonly WebPunchPolicy $policy,
        private readonly ParameterResolver $parameters,
        private readonly DataScope $scope,
        private readonly AttendanceDays $days,
        private readonly AttendancePeriods $periods,
        private readonly AppPunchCapture $app,
        private readonly SensitiveFields $sensitive,
        private readonly FileService $files,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $input = $request->validate([
            'filter' => ['sometimes', 'array'],
            'filter.employment_id' => ['sometimes', 'uuid'],
            'filter.from' => ['sometimes', 'date_format:Y-m-d'],
            'filter.to' => ['sometimes', 'date_format:Y-m-d'],
            'filter.method' => ['sometimes', 'string', 'max:100'],
            'filter.observed' => ['sometimes', 'in:true,false,1,0'],
            'filter.status' => ['sometimes', 'string', 'max:100'],
            'q' => ['sometimes', 'nullable', 'string', 'max:100'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:200'],
        ]);
        $filter = $input['filter'] ?? [];
        $methods = isset($filter['method']) ? explode(',', (string) $filter['method']) : [];
        $statuses = isset($filter['status']) ? explode(',', (string) $filter['status']) : [];
        if (array_diff($methods, AttendancePunch::METHODS) !== [] || array_diff($statuses, self::STATUSES) !== []) {
            throw new AyniException('invalid_filter', 400, (string) trans('attendance.punches.invalid_filter'));
        }
        $query = $this->scoped($request, 'time.punches.view')
            ->when(isset($filter['employment_id']), fn ($q) => $q->where('employment_id', $filter['employment_id']))
            ->when(isset($filter['from']), fn ($q) => $q->where('punched_at', '>=', CarbonImmutable::parse((string) $filter['from'])->subDay()))
            ->when(isset($filter['to']), fn ($q) => $q->where('punched_at', '<', CarbonImmutable::parse((string) $filter['to'])->addDays(2)))
            ->when($methods !== [], fn ($q) => $q->whereIn('method', $methods))
            ->when(in_array($filter['observed'] ?? null, ['true', '1'], true), fn ($q) => $q->where(fn ($w) => $w->whereNotNull('observations')->orWhere('is_duplicate', true)));
        $term = trim((string) ($input['q'] ?? ''));
        if ($term !== '') {
            $query->whereIn('employment_id', DB::table('employments as e')->join('people as p', 'p.id', '=', 'e.person_id')
                ->where(fn ($w) => $w->where('e.employee_code', 'ilike', '%'.$term.'%')
                    ->orWhereRaw("concat_ws(' ', p.first_names, p.paternal_surname, p.maternal_surname) ilike ?", ['%'.$term.'%']))
                ->select('e.id'));
        }
        $rows = $this->presenter->many($query->orderByDesc('punched_at')->orderByDesc('created_at')->limit(2000)->get());
        // Las fechas del filtro son días locales de la sede: se recortan con la hora local ya calculada.
        $rows = array_values(array_filter($rows, fn (array $r): bool => (! isset($filter['from']) || $r['local_date'] >= $filter['from'])
            && (! isset($filter['to']) || $r['local_date'] <= $filter['to'])
            && ($statuses === [] || in_array($r['status'], $statuses, true))));
        $perPage = (int) ($input['per_page'] ?? 50);
        $page = (int) ($input['page'] ?? 1);

        return response()->json([
            'data' => array_slice($rows, ($page - 1) * $perPage, $perPage),
            'meta' => ['total' => count($rows), 'page' => $page, 'per_page' => $perPage],
        ]);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        return response()->json(['data' => $this->presenter->one($this->find($request, $id, 'time.punches.view'), true)]);
    }

    /**
     * ASI-2 · Marca propia desde la web o la app: toma la hora del servidor, nunca la del navegador.
     */
    public function store(Request $request): JsonResponse
    {
        $input = $request->validate([
            'kind' => ['required', 'in:'.implode(',', AttendancePunch::KINDS)],
            'method' => ['sometimes', 'in:web,app'],
            'employment_id' => ['sometimes', 'nullable', 'uuid'],
            'client_id' => ['sometimes', 'nullable', 'string', 'max:100'],
        ]);
        $employmentId = $this->clock->own($this->viewerPerson($request), $input['employment_id'] ?? null);
        $context = $this->clock->of($employmentId);
        $observations = [];
        $network = $this->policy->network($context['legal_entity_id'], $context['site_id'], $request->ip());
        if (! $network['inside']) {
            $observations[] = 'outside_network';
        }
        $result = $this->recorder->record([
            'employment_id' => $employmentId,
            'kind' => (string) $input['kind'],
            'method' => (string) ($input['method'] ?? 'web'),
            'client_id' => $input['client_id'] ?? null,
            'ip' => $request->ip(),
            'registered_by_user_id' => $this->userId($request),
            'source_ref' => 'web',
            'observations' => $observations,
        ]);

        // Repetir con el mismo client_id devuelve la misma marca (sin duplicar).
        return response()->json(['data' => $this->presenter->one($result['punch'])], 201);
    }

    /**
     * RN-ASI-01 · Corrección o anulación de una marca por quien aprueba correcciones (RRHH o el jefe en su
     * equipo): nueva fila enlazada con motivo y autor.
     */
    public function correct(Request $request, string $id): JsonResponse
    {
        $punch = $this->find($request, $id, 'time.attendance_corrections.approve');
        $input = $request->validate([
            'annul' => ['sometimes', 'boolean'],
            'kind' => ['sometimes', 'nullable', 'in:'.implode(',', AttendancePunch::KINDS)],
            'punched_at' => ['sometimes', 'nullable', 'date'],
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ]);
        if (isset($input['punched_at']) && CarbonImmutable::parse((string) $input['punched_at'])->isAfter(CarbonImmutable::now())) {
            throw new AyniException('validation_failed', 422, (string) trans('attendance.punches.future'));
        }
        // RN-ASI-13 · Con la asistencia del periodo cerrada no se admiten correcciones.
        $this->periods->assertOpen((string) $punch->employment_id, $this->days->dateOfPunch((string) $punch->employment_id, CarbonImmutable::parse($punch->punched_at)));
        $row = $this->recorder->correct($punch, [
            'annul' => (bool) ($input['annul'] ?? false),
            'kind' => $input['kind'] ?? null,
            'punched_at' => isset($input['punched_at']) ? CarbonImmutable::parse((string) $input['punched_at']) : null,
            'reason' => (string) $input['reason'],
        ], $this->userId($request));

        return response()->json(['data' => $this->presenter->one($row, true)], 201);
    }

    /**
     * ASI-6 · Sincronización de marcas hechas sin conexión: conservan la hora del dispositivo (RN-ASI-09), se
     * deduplican por client_id y un desfase de reloj mayor que asistencia.tolerancia_reloj_minutos las observa.
     */
    public function batch(Request $request): JsonResponse
    {
        $input = $request->validate([
            'device_now' => ['required', 'date'],
            'employment_id' => ['sometimes', 'nullable', 'uuid'],
            'punches' => ['required', 'array', 'min:1', 'max:500'],
            'punches.*.client_id' => ['required', 'string', 'max:100'],
            'punches.*.kind' => ['required', 'in:'.implode(',', AttendancePunch::KINDS)],
            'punches.*.recorded_at' => ['required', 'date'],
            'punches.*.method' => ['sometimes', 'in:web,app'],
            // ASI-3 · ASI-6 · La marca de la app hecha sin conexión trae su ubicación y su selfie guardadas en el teléfono.
            'punches.*.latitude' => ['sometimes', 'nullable', 'numeric', 'between:-90,90'],
            'punches.*.longitude' => ['sometimes', 'nullable', 'numeric', 'between:-180,180'],
            'punches.*.accuracy_m' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:100000'],
            'punches.*.selfie' => ['sometimes', 'nullable', 'string', 'max:3000000'],
            'punches.*.selfie_mime' => ['sometimes', 'nullable', 'in:'.implode(',', AppPunchCapture::SELFIE_MIMES)],
        ]);
        $employmentId = $this->clock->own($this->viewerPerson($request), $input['employment_id'] ?? null);
        $context = $this->clock->of($employmentId);
        $now = CarbonImmutable::now();
        $tolerance = 60 * (int) $this->parameters->value('asistencia.tolerancia_reloj_minutos', $context['legal_entity_id']);
        $offlineAllowed = (bool) $this->parameters->value('asistencia.modo_sin_conexion', $context['legal_entity_id']);
        $skew = abs(CarbonImmutable::parse((string) $input['device_now'])->getTimestamp() - $now->getTimestamp()) > $tolerance;

        $results = [];
        foreach ($input['punches'] as $p) {
            $recordedAt = CarbonImmutable::parse((string) $p['recorded_at']);
            $observations = [];
            if ($skew || $recordedAt->getTimestamp() > $now->getTimestamp() + $tolerance) {
                $observations[] = 'clock_skew';
            }
            if (! $offlineAllowed) {
                $observations[] = 'offline_not_allowed';
            }
            $result = ($p['method'] ?? 'app') === 'app' ? $this->app->capture($employmentId, [
                'kind' => (string) $p['kind'],
                'client_id' => (string) $p['client_id'],
                'latitude' => $p['latitude'] ?? null,
                'longitude' => $p['longitude'] ?? null,
                'accuracy_m' => $p['accuracy_m'] ?? null,
                'selfie' => $p['selfie'] ?? null,
                'selfie_mime' => $p['selfie_mime'] ?? null,
            ], [
                'offline' => true,
                'recorded_at' => $recordedAt,
                'observations' => $observations,
                'ip' => $request->ip(),
                'user_id' => $this->userId($request),
                'source_ref' => 'offline_sync',
            ]) : $this->recorder->record([
                'employment_id' => $employmentId,
                'kind' => (string) $p['kind'],
                'method' => (string) ($p['method'] ?? 'app'),
                'punched_at' => $recordedAt,
                'device_recorded_at' => $recordedAt,
                'is_offline' => true,
                'client_id' => (string) $p['client_id'],
                'ip' => $request->ip(),
                'registered_by_user_id' => $this->userId($request),
                'source_ref' => 'offline_sync',
                'observations' => $observations,
            ]);
            $results[] = [
                'client_id' => (string) $p['client_id'],
                'status' => $result['created'] ? 'recorded' : 'already_synced',
                'punch' => $this->presenter->one($result['punch']),
            ];
        }

        return response()->json(['data' => ['results' => $results, 'clock_skew' => $skew]]);
    }

    /**
     * ASI-3 · Evidencia de una marca de la app: ubicación, geocerca y selfie. Exige time.punches.biometric.view
     * además del alcance de time.punches.view; la lectura queda en el registro de accesos (reglas 6 y 7).
     */
    public function evidence(Request $request, string $id): JsonResponse
    {
        $punch = $this->find($request, $id, 'time.punches.view');
        $geofence = $punch->geofence_id === null ? null : DB::table('attendance_geofences')->where('id', $punch->geofence_id)->value('name');
        $row = [
            'id' => (string) $punch->id,
            'within_geofence' => $punch->within_geofence === null ? null : (bool) $punch->within_geofence,
            'geofence_id' => $punch->geofence_id,
            'geofence_name' => $geofence,
            'liveness_score' => $punch->liveness_score === null ? null : (float) $punch->liveness_score,
            'latitude' => $punch->latitude === null ? null : (float) $punch->latitude,
            'longitude' => $punch->longitude === null ? null : (float) $punch->longitude,
            'accuracy_m' => $punch->accuracy_m === null ? null : (float) $punch->accuracy_m,
            'selfie' => null,
            'selfie_available' => false,
        ];
        $permissions = $request->attributes->get('effective_permissions');
        $permissions = $permissions instanceof EffectivePermissions ? $permissions : new EffectivePermissions([], [], []);
        if ($punch->selfie_file_id !== null) {
            $alive = DB::table('stored_files')->where('id', $punch->selfie_file_id)->whereNull('deleted_at')->exists();
            $row['selfie_available'] = $alive;
            if ($alive && $permissions->has('time.punches.biometric.view')) {
                $file = $this->files->contentsForDownload((string) $punch->selfie_file_id, null, $this->userId($request));
                $row['selfie'] = ['mime' => $file['mime'], 'content_base64' => base64_encode($file['contents'])];
            }
        }
        $person = DB::table('employments')->where('id', $punch->employment_id)->value('person_id');
        $row = $this->sensitive->present('TimePunchEvidence', $row, $permissions, 'api', $person === null ? null : (string) $person);

        return response()->json(['data' => $row]);
    }

    /**
     * @return Builder<AttendancePunch>
     */
    private function scoped(Request $request, string $permission): Builder
    {
        $query = AttendancePunch::query();
        $this->scope->applyEmployment($query, $request, $permission, 'attendance_punches.employment_id');

        return $query;
    }

    private function find(Request $request, string $id, string $permission): AttendancePunch
    {
        abort_unless(preg_match('/^[0-9a-f-]{36}$/i', $id) === 1, 404);
        $found = $this->scoped($request, $permission)->whereKey($id)->first();
        abort_unless($found instanceof AttendancePunch, 404);

        return $found;
    }

    private function viewerPerson(Request $request): ?string
    {
        $user = $request->user();
        $person = $user === null ? null : DB::table('users')->where('id', $user->getAuthIdentifier())->value('person_id');

        return $person === null ? null : (string) $person;
    }

    private function userId(Request $request): ?string
    {
        $user = $request->user();

        return $user === null ? null : (string) $user->getAuthIdentifier();
    }
}
