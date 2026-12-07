<?php

namespace App\Modules\Attendance\Http\Controllers;

use App\Modules\Attendance\Application\AppPunchCapture;
use App\Modules\Attendance\Application\CrewRoster;
use App\Modules\Attendance\Application\EmploymentClock;
use App\Modules\Attendance\Application\GeofencePolicy;
use App\Modules\Attendance\Application\PunchPresenter;
use App\Modules\Attendance\Application\PunchRecorder;
use App\Modules\Attendance\Domain\ArchivableStateMachine;
use App\Modules\Attendance\Infrastructure\Models\AttendanceCrew;
use App\Modules\Attendance\Infrastructure\Models\AttendanceCrewMember;
use App\Modules\Attendance\Infrastructure\Models\AttendanceGeofence;
use App\Modules\Attendance\Infrastructure\Models\AttendancePunch;
use App\Shared\Audit\AuditLogger;
use App\Shared\Exceptions\AyniException;
use App\Shared\Files\FileService;
use App\Shared\Files\Models\StoredFile;
use App\Shared\Permissions\DataScope;
use App\Shared\Settings\ParameterResolver;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * ASI-5 · Cuadrillas de campo (esquema AttendanceCrew) y marcación del supervisor.
 *
 * - RRHH arma las cuadrillas: supervisor, sede y punto de trabajo (geocerca), e integrantes con vigencia.
 * - El supervisor (time.punches.create_for_crew) marca la entrada o salida de sus integrantes vigentes, uno a uno o
 *   en bloque, con su ubicación y una foto del grupo. Solo los integrantes de su cuadrilla (SEG-10: el alcance lo
 *   da la cuadrilla, se aplica en el servidor); cada marca queda con método crew y registrada por él.
 */
final class CrewController
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly ArchivableStateMachine $machine,
        private readonly CrewRoster $roster,
        private readonly DataScope $scope,
        private readonly EmploymentClock $clock,
        private readonly GeofencePolicy $geofences,
        private readonly PunchRecorder $recorder,
        private readonly PunchPresenter $presenter,
        private readonly ParameterResolver $parameters,
        private readonly FileService $files,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $input = $request->validate([
            'q' => ['sometimes', 'nullable', 'string', 'max:100'],
            'filter' => ['sometimes', 'array'],
            'filter.status' => ['sometimes', 'in:active,archived'],
        ]);
        $term = trim((string) ($input['q'] ?? ''));
        $rows = $this->scoped($request, 'time.crews.view')
            ->when($term !== '', fn ($q) => $q->where('name', 'ilike', '%'.$term.'%'))
            ->when(isset($input['filter']['status']), fn ($q) => $q->where('status', $input['filter']['status']))
            ->orderBy('name')->get();

        return response()->json(['data' => $rows->map(fn (AttendanceCrew $c): array => $this->view($c))->values()->all(), 'meta' => ['total' => $rows->count()]]);
    }

    public function store(Request $request): JsonResponse
    {
        $input = $this->validated($request, true);
        $crew = new AttendanceCrew;
        $crew->fill($input + ['status' => 'active'])->save();
        $this->audit->record('attendance.crew.created', 'attendance_crew', (string) $crew->id, null, $this->view($crew));

        return response()->json(['data' => $this->view($crew->refresh(), true)], 201);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        return response()->json(['data' => $this->view($this->find($request, $id, 'time.crews.view'), true)]);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $crew = $this->find($request, $id, 'time.crews.update');
        $input = $this->validated($request, false);
        $before = $this->view($crew);
        $crew->fill($input)->save();
        $this->audit->record('attendance.crew.updated', 'attendance_crew', (string) $crew->id, $before, $this->view($crew));

        return response()->json(['data' => $this->view($crew->refresh(), true)]);
    }

    public function archive(Request $request, string $id): JsonResponse
    {
        return $this->transition($request, $id, ArchivableStateMachine::ARCHIVE, 'time.crews.archive');
    }

    public function restore(Request $request, string $id): JsonResponse
    {
        return $this->transition($request, $id, ArchivableStateMachine::RESTORE, 'time.crews.restore');
    }

    public function addMember(Request $request, string $id): JsonResponse
    {
        $crew = $this->find($request, $id, 'time.crews.update');
        $input = $request->validate([
            'employment_id' => ['required', 'uuid'],
            'valid_from' => ['sometimes', 'date_format:Y-m-d'],
        ]);
        $member = $this->roster->assign($crew, (string) $input['employment_id'], (string) ($input['valid_from'] ?? CarbonImmutable::now()->toDateString()));

        return response()->json(['data' => $this->memberView($crew, (string) $member->id)], 201);
    }

    public function endMember(Request $request, string $id, string $memberId): JsonResponse
    {
        $crew = $this->find($request, $id, 'time.crews.update');
        abort_unless(preg_match('/^[0-9a-f-]{36}$/i', $memberId) === 1, 404);
        $member = AttendanceCrewMember::query()->whereKey($memberId)->where('attendance_crew_id', $crew->id)->first();
        abort_unless($member instanceof AttendanceCrewMember, 404);
        $input = $request->validate(['valid_to' => ['sometimes', 'date_format:Y-m-d']]);
        $this->roster->end($member, (string) ($input['valid_to'] ?? CarbonImmutable::now()->toDateString()));

        return response()->json(['data' => $this->memberView($crew, (string) $member->id)]);
    }

    /**
     * Cuadrillas activas que supervisa quien consulta, con sus integrantes de hoy y la última marca de cada uno.
     */
    public function mine(Request $request): JsonResponse
    {
        $employments = $this->viewerEmployments($request);
        $today = CarbonImmutable::now();
        $crews = AttendanceCrew::query()->whereIn('supervisor_employment_id', $employments)->where('status', 'active')->orderBy('name')->get();
        $data = [];
        foreach ($crews as $crew) {
            $date = $today->setTimezone($this->clock->of((string) $crew->supervisor_employment_id, $today)['timezone'])->toDateString();
            $members = $this->roster->membersOn($crew, $date);
            [$from, $to] = $this->clock->dayBounds((string) $crew->supervisor_employment_id, $today);
            $last = [];
            foreach (AttendancePunch::query()->whereIn('employment_id', $members)->where('punched_at', '>=', $from)->where('punched_at', '<', $to)
                ->where('entry_type', 'original')->where('is_duplicate', false)->orderBy('punched_at')->get() as $p) {
                $last[(string) $p->employment_id] = $p;
            }
            $rows = array_values(array_filter($this->roster->rows($crew, $date), fn (array $r): bool => $r['current']));
            $data[] = $this->view($crew) + [
                'date' => $date,
                'members' => array_map(fn (array $r): array => $r + [
                    'last_kind' => isset($last[$r['employment_id']]) ? (string) $last[$r['employment_id']]->kind : null,
                    'last_time' => isset($last[$r['employment_id']]) ? $this->presenter->one($last[$r['employment_id']])['local_time'] : null,
                ], $rows),
            ];
        }

        return response()->json(['data' => $data]);
    }

    /**
     * El supervisor marca a integrantes vigentes de su cuadrilla (uno o varios) con su ubicación y foto del grupo.
     */
    public function punch(Request $request, string $id): JsonResponse
    {
        abort_unless(preg_match('/^[0-9a-f-]{36}$/i', $id) === 1, 404);
        $crew = AttendanceCrew::query()->whereKey($id)->whereIn('supervisor_employment_id', $this->viewerEmployments($request))->first();
        abort_unless($crew instanceof AttendanceCrew, 404);
        if ($crew->status !== 'active') {
            throw new AyniException('invalid_transition', 409, (string) trans('attendance.crews.archived'));
        }
        $input = $request->validate([
            'kind' => ['required', 'in:'.implode(',', AttendancePunch::KINDS)],
            'employment_ids' => ['required', 'array', 'min:1', 'max:200'],
            'employment_ids.*' => ['uuid', 'distinct'],
            'client_id' => ['sometimes', 'nullable', 'string', 'max:60'],
            'latitude' => ['sometimes', 'nullable', 'numeric', 'between:-90,90', 'required_with:longitude'],
            'longitude' => ['sometimes', 'nullable', 'numeric', 'between:-180,180', 'required_with:latitude'],
            'accuracy_m' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:100000'],
            'photo' => ['sometimes', 'nullable', 'string', 'max:3000000'],
            'photo_mime' => ['sometimes', 'nullable', 'in:'.implode(',', AppPunchCapture::SELFIE_MIMES)],
        ]);
        $now = CarbonImmutable::now();
        $supervisor = (string) $crew->supervisor_employment_id;
        $context = $this->clock->of($supervisor, $now);
        $date = $now->setTimezone($context['timezone'])->toDateString();
        $members = $this->roster->membersOn($crew, $date);
        $outsiders = array_values(array_diff($input['employment_ids'], $members));
        if ($outsiders !== []) {
            throw new AyniException('not_crew_member', 422, (string) trans('attendance.crews.not_crew_member'));
        }

        // Ubicación del supervisor frente al punto de trabajo de la cuadrilla (RN-ASI-07).
        $lat = isset($input['latitude']) ? (float) $input['latitude'] : null;
        $lon = isset($input['longitude']) ? (float) $input['longitude'] : null;
        $check = $this->geofences->evaluate($this->geofences->crewZones($crew), $lat, $lon);
        $observations = [];
        if ((bool) $this->parameters->value('asistencia.exigir_geocerca', $context['legal_entity_id']) && $check['restricted'] && ! $check['inside']) {
            if ($this->parameters->value('asistencia.geocerca_fuera', $context['legal_entity_id']) === 'reject') {
                throw new AyniException('outside_geofence', 422, (string) trans('attendance.app.outside_geofence'));
            }
            $observations[] = 'outside_geofence';
        }

        $userId = $this->userId($request);
        $clientId = isset($input['client_id']) ? (string) $input['client_id'] : null;
        $photoId = null;
        $pending = array_values(array_filter($input['employment_ids'], fn (string $e): bool => $clientId === null
            || ! AttendancePunch::query()->where('client_id', $clientId.':'.$e)->exists()));
        if (isset($input['photo']) && $input['photo'] !== '' && $pending !== []) {
            $bytes = base64_decode((string) $input['photo'], true);
            if ($bytes === false || $bytes === '') {
                throw new AyniException('validation_failed', 422, (string) trans('attendance.crews.photo_invalid'));
            }
            $mime = (string) ($input['photo_mime'] ?? 'image/jpeg');
            $file = $this->files->upload($bytes, 'crew-'.$now->format('YmdHis').'.'.explode('/', $mime)[1], $mime, null, $userId, StoredFile::CLASSIFICATION_RESTRICTED);
            $days = (int) $this->parameters->value('asistencia.selfie_retencion_dias', $context['legal_entity_id']);
            DB::table('stored_files')->where('id', $file->id)->update(['retention_until' => $now->addDays(max(1, $days))->toDateString()]);
            $photoId = (string) $file->id;
        }

        try {
            $results = DB::transaction(function () use ($input, $clientId, $observations, $userId, $crew, $lat, $lon, $check, $photoId): array {
                $out = [];
                foreach ($input['employment_ids'] as $employmentId) {
                    $result = $this->recorder->record([
                        'employment_id' => (string) $employmentId,
                        'kind' => (string) $input['kind'],
                        'method' => 'crew',
                        'client_id' => $clientId === null ? null : $clientId.':'.$employmentId,
                        'registered_by_user_id' => $userId,
                        'source_ref' => 'crew:'.$crew->id,
                        'observations' => $observations,
                        'latitude' => $lat,
                        'longitude' => $lon,
                        'accuracy_m' => isset($input['accuracy_m']) ? (float) $input['accuracy_m'] : null,
                        'geofence_id' => $check['geofence_id'],
                        'within_geofence' => $check['restricted'] && $lat !== null ? $check['inside'] : null,
                        'selfie_file_id' => $photoId,
                    ]);
                    $out[] = ['employment_id' => (string) $employmentId, 'status' => $result['created'] ? 'recorded' : 'already_recorded', 'punch' => $this->presenter->one($result['punch'])];
                }

                return $out;
            });
        } catch (Throwable $e) {
            if ($photoId !== null) {
                $this->files->delete($photoId);
            }
            throw $e;
        }

        return response()->json(['data' => ['results' => $results]]);
    }

    private function transition(Request $request, string $id, string $action, string $permission): JsonResponse
    {
        $crew = $this->find($request, $id, $permission);
        $from = (string) $crew->status;
        $crew->status = $this->machine->getNextState($from, $action);
        $crew->save();
        $this->audit->record('attendance.crew.'.($action === ArchivableStateMachine::ARCHIVE ? 'archived' : 'restored'), 'attendance_crew', (string) $crew->id,
            ['status' => $from], ['status' => $crew->status]);

        return response()->json(['data' => $this->view($crew->refresh(), true)]);
    }

    /**
     * @return Builder<AttendanceCrew>
     */
    private function scoped(Request $request, string $permission): Builder
    {
        $query = AttendanceCrew::query();
        $this->scope->applyEmployment($query, $request, $permission, 'attendance_crews.supervisor_employment_id');

        return $query;
    }

    private function find(Request $request, string $id, string $permission): AttendanceCrew
    {
        abort_unless(preg_match('/^[0-9a-f-]{36}$/i', $id) === 1, 404);
        $crew = $this->scoped($request, $permission)->whereKey($id)->first();
        abort_unless($crew instanceof AttendanceCrew, 404);

        return $crew;
    }

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request, bool $creating): array
    {
        $req = $creating ? 'required' : 'sometimes';
        $input = $request->validate([
            'name' => [$req, 'string', 'max:120'],
            'supervisor_employment_id' => [$req, 'uuid'],
            'site_id' => ['sometimes', 'nullable', 'uuid'],
            'geofence_id' => ['sometimes', 'nullable', 'uuid'],
        ]);
        if (isset($input['supervisor_employment_id'])
            && ! DB::table('employments')->where('id', $input['supervisor_employment_id'])->whereIn('status', EmploymentClock::PUNCHABLE)->whereNull('deleted_at')->exists()) {
            throw new AyniException('validation_failed', 422, (string) trans('attendance.crews.supervisor_unknown'));
        }
        if (isset($input['site_id']) && ! DB::table('sites')->where('id', $input['site_id'])->whereNull('deleted_at')->exists()) {
            throw new AyniException('validation_failed', 422, (string) trans('attendance.geofences.site_unknown'));
        }
        if (isset($input['geofence_id']) && ! AttendanceGeofence::query()->whereKey($input['geofence_id'])->where('is_active', true)->exists()) {
            throw new AyniException('validation_failed', 422, (string) trans('attendance.crews.geofence_unknown'));
        }

        return $input;
    }

    /**
     * @return array<string, mixed>
     */
    private function view(AttendanceCrew $c, bool $detail = false): array
    {
        $today = CarbonImmutable::now()->toDateString();
        $supervisor = DB::table('employments as e')->join('people as p', 'p.id', '=', 'e.person_id')->where('e.id', $c->supervisor_employment_id)
            ->first(['p.first_names', 'p.paternal_surname']);
        $row = [
            'id' => (string) $c->id,
            'name' => $c->name,
            'supervisor_employment_id' => (string) $c->supervisor_employment_id,
            'supervisor_name' => $supervisor === null ? null : trim($supervisor->first_names.' '.$supervisor->paternal_surname),
            'site_id' => $c->site_id,
            'site_name' => $c->site_id === null ? null : DB::table('sites')->where('id', $c->site_id)->value('name'),
            'geofence_id' => $c->geofence_id,
            'geofence_name' => $c->geofence_id === null ? null : DB::table('attendance_geofences')->where('id', $c->geofence_id)->value('name'),
            'status' => (string) $c->status,
            'member_count' => count($this->roster->membersOn($c, $today)),
            'allowed_actions' => $this->machine->allowedActions((string) $c->status),
            'created_at' => $c->created_at === null ? null : CarbonImmutable::parse($c->created_at)->toIso8601String(),
            'updated_at' => $c->updated_at === null ? null : CarbonImmutable::parse($c->updated_at)->toIso8601String(),
        ];
        if ($detail) {
            $row['members'] = $this->roster->rows($c, $today);
        }

        return $row;
    }

    /**
     * @return array<string, mixed>
     */
    private function memberView(AttendanceCrew $crew, string $memberId): array
    {
        foreach ($this->roster->rows($crew, CarbonImmutable::now()->toDateString()) as $row) {
            if ($row['id'] === $memberId) {
                return $row;
            }
        }
        abort(404);
    }

    /**
     * @return list<string>
     */
    private function viewerEmployments(Request $request): array
    {
        $user = $request->user();
        $person = $user === null ? null : DB::table('users')->where('id', $user->getAuthIdentifier())->value('person_id');
        if ($person === null) {
            return [];
        }

        return array_values(DB::table('employments')->where('person_id', $person)->whereIn('status', EmploymentClock::PUNCHABLE)->whereNull('deleted_at')
            ->pluck('id')->map(fn ($id): string => (string) $id)->all());
    }

    private function userId(Request $request): ?string
    {
        $user = $request->user();

        return $user === null ? null : (string) $user->getAuthIdentifier();
    }
}
