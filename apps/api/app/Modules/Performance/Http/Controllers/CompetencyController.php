<?php

namespace App\Modules\Performance\Http\Controllers;

use App\Modules\Performance\Application\CompetencyGaps;
use App\Modules\Performance\Application\PerformanceAccess;
use App\Modules\Performance\Infrastructure\Models\Competency;
use App\Shared\Audit\AuditLogger;
use App\Shared\Exceptions\AyniException;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\OutboxService;
use App\Shared\Time\LocalDate;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * CMP-1 · Catálogo de competencias con niveles y conductas observables, por familia, transversales o específicas y con
 * vigencia. Una competencia en uso no se elimina: se archiva (RN-CMP-01). Cambiar la escala (cantidad de niveles) abre
 * una versión nueva de la escala; los niveles registrados conservan la suya (RN-CMP-05).
 *
 * CMP-2 · Perfil de competencias por puesto de catálogo, versionado (job_profile_competency_versions), y reporte de
 * puestos sin perfil.
 */
final class CompetencyController
{
    public function __construct(
        private readonly PerformanceAccess $access,
        private readonly CompetencyGaps $gaps,
        private readonly AuditLogger $audit,
        private readonly OutboxService $outbox,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $input = $request->validate([
            'q' => ['sometimes', 'nullable', 'string', 'max:100'],
            'filter' => ['sometimes', 'array'],
            'filter.status' => ['sometimes', 'in:active,archived'],
            'filter.scope' => ['sometimes', 'in:transversal,specific'],
            'filter.kind' => ['sometimes', 'in:core,leadership,functional,technical'],
            'filter.family' => ['sometimes', 'string', 'max:120'],
        ]);
        $f = $input['filter'] ?? [];
        $term = trim((string) ($input['q'] ?? ''));
        $rows = Competency::query()
            ->when($term !== '', fn ($q) => $q->where(fn ($w) => $w->where('name', 'ilike', '%'.$term.'%')->orWhere('code', 'ilike', '%'.$term.'%')))
            ->where('status', $f['status'] ?? 'active')
            ->when(isset($f['scope']), fn ($q) => $q->where('scope', $f['scope']))
            ->when(isset($f['kind']), fn ($q) => $q->where('kind', $f['kind']))
            ->when(isset($f['family']), fn ($q) => $q->where('family', $f['family']))
            ->orderBy('family')->orderBy('name')->get();

        return response()->json(['data' => $rows->map(fn (Competency $c): array => $this->view($c))->values()->all(), 'meta' => ['total' => $rows->count()]]);
    }

    public function store(Request $request): JsonResponse
    {
        $input = $request->validate($this->rules(true));
        if (Competency::query()->where('code', $input['code'])->exists()) {
            throw new AyniException('validation_failed', 422, (string) trans('performance.competencies.code_taken'));
        }
        $this->assertDates($input['active_from'] ?? null, $input['active_until'] ?? null);
        $c = DB::transaction(function () use ($input): Competency {
            $c = new Competency;
            $c->fill(array_diff_key($input, ['levels' => true]) + ['status' => 'active', 'scale_version' => 1])->save();
            $this->storeLevels($c, (array) ($input['levels'] ?? []), 1);
            $this->audit->record('performance.competency.created', 'competency', (string) $c->id, null, $this->view($c));

            return $c;
        });

        return response()->json(['data' => $this->view($c->refresh())], 201);
    }

    public function show(string $id): JsonResponse
    {
        return response()->json(['data' => $this->view($this->find($id))]);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $c = $this->find($id);
        $input = $request->validate($this->rules(false));
        if (isset($input['code']) && Competency::query()->where('code', $input['code'])->whereKeyNot($c->id)->exists()) {
            throw new AyniException('validation_failed', 422, (string) trans('performance.competencies.code_taken'));
        }
        $before = $this->view($c);
        DB::transaction(function () use ($c, $input): void {
            $c->fill(array_diff_key($input, ['levels' => true]));
            $this->assertDates($c->active_from === null ? null : (string) $c->active_from, $c->active_until === null ? null : (string) $c->active_until);
            if (array_key_exists('levels', $input)) {
                $levels = (array) $input['levels'];
                $currentMax = (int) DB::table('competency_levels')->where('competency_id', $c->id)->where('scale_version', $c->scale_version)->max('level');
                $newMax = count($levels);
                $inUse = DB::table('employment_competency_levels')->where('competency_id', $c->id)->exists();
                if ($newMax !== $currentMax && $inUse) {
                    // RN-CMP-05 · Nueva escala: los niveles ya registrados conservan la versión con la que se tomaron.
                    $c->scale_version = (int) $c->scale_version + 1;
                } else {
                    DB::table('competency_levels')->where('competency_id', $c->id)->where('scale_version', $c->scale_version)->delete();
                }
                $this->storeLevels($c, $levels, (int) $c->scale_version);
            }
            $c->save();
        });
        $this->audit->record('performance.competency.updated', 'competency', (string) $c->id, $before, $this->view($c->refresh()));

        return response()->json(['data' => $this->view($c)]);
    }

    public function archive(Request $request, string $id): JsonResponse
    {
        $c = $this->find($id);
        if ($c->status === 'archived') {
            throw new AyniException('invalid_transition', 409, (string) trans('performance.competencies.already_archived'));
        }
        $c->fill(['status' => 'archived', 'archived_at' => now()])->save();
        $this->audit->record('performance.competency.archive', 'competency', (string) $c->id, ['status' => 'active'], ['status' => 'archived']);

        return response()->json(['data' => $this->view($c->refresh())]);
    }

    public function restore(Request $request, string $id): JsonResponse
    {
        $c = $this->find($id);
        if ($c->status !== 'archived') {
            throw new AyniException('invalid_transition', 409, (string) trans('performance.competencies.not_archived'));
        }
        $c->fill(['status' => 'active', 'archived_at' => null])->save();
        $this->audit->record('performance.competency.restore', 'competency', (string) $c->id, ['status' => 'archived'], ['status' => 'active']);

        return response()->json(['data' => $this->view($c->refresh())]);
    }

    public function profile(string $id): JsonResponse
    {
        $profile = $this->jobProfile($id);

        return response()->json(['data' => $this->profileView($profile)]);
    }

    /**
     * CMP-2 · Reemplaza el perfil vigente del puesto y guarda la versión con sus requisitos, desde cuándo rigen y el motivo.
     */
    public function replaceProfile(Request $request, string $id): JsonResponse
    {
        $profile = $this->jobProfile($id);
        $input = $request->validate([
            'requirements' => ['present', 'array', 'max:60'],
            'requirements.*.competency_id' => ['required', 'uuid', 'distinct'],
            'requirements.*.required_level' => ['required', 'integer', 'min:1', 'max:20'],
            'requirements.*.weight' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:100'],
            'effective_on' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'change_reason' => ['sometimes', 'nullable', 'string', 'max:1000'],
        ]);
        foreach ($input['requirements'] as $req) {
            $c = Competency::query()->whereKey($req['competency_id'])->first();
            if (! $c instanceof Competency || $c->status !== 'active') {
                throw new AyniException('validation_failed', 422, (string) trans('performance.competencies.unknown'));
            }
            $max = (int) DB::table('competency_levels')->where('competency_id', $c->id)->where('scale_version', $c->scale_version)->max('level');
            if ($max > 0 && (int) $req['required_level'] > $max) {
                throw new AyniException('validation_failed', 422, (string) trans('performance.competencies.level_out_of_scale', ['max' => $max]));
            }
        }
        $userId = $this->access->userId($request);
        $before = $this->profileView($profile);
        $version = DB::transaction(function () use ($profile, $input, $userId): int {
            DB::table('job_profile_competencies')->where('job_profile_id', $profile->id)->delete();
            foreach ($input['requirements'] as $req) {
                DB::table('job_profile_competencies')->insert(['tenant_id' => $profile->tenant_id, 'job_profile_id' => $profile->id, 'competency_id' => $req['competency_id'],
                    'required_level' => (int) $req['required_level'], 'weight' => isset($req['weight']) ? (string) $req['weight'] : null]);
            }
            $version = (int) DB::table('job_profile_competency_versions')->where('job_profile_id', $profile->id)->max('version') + 1;
            DB::table('job_profile_competency_versions')->insert([
                'tenant_id' => $profile->tenant_id, 'job_profile_id' => $profile->id, 'version' => $version,
                'effective_on' => $input['effective_on'] ?? LocalDate::string(),
                'requirements' => json_encode($this->gaps->requirements((string) $profile->id)),
                'change_reason' => $input['change_reason'] ?? null, 'changed_by_user_id' => $userId,
            ]);
            $this->outbox->record(DomainEventTypes::JOB_PROFILE_REQUIREMENTS_CHANGED, 'job_profile', (string) $profile->id, ['job_profile_id' => (string) $profile->id, 'version' => $version]);

            return $version;
        });
        $after = $this->profileView($profile);
        $this->audit->record('performance.job_profile_competencies.replaced', 'job_profile', (string) $profile->id, $before, $after + ['version' => $version]);

        return response()->json(['data' => $after]);
    }

    public function versions(string $id): JsonResponse
    {
        $profile = $this->jobProfile($id);
        $rows = DB::table('job_profile_competency_versions as v')->leftJoin('users as u', 'u.id', '=', 'v.changed_by_user_id')
            ->where('v.job_profile_id', $profile->id)->orderByDesc('v.version')
            ->get(['v.version', 'v.effective_on', 'v.requirements', 'v.change_reason', 'u.display_name', 'v.created_at']);

        return response()->json(['data' => $rows->map(fn ($v): array => [
            'version' => (int) $v->version, 'effective_on' => substr((string) $v->effective_on, 0, 10), 'requirements' => json_decode((string) $v->requirements, true),
            'change_reason' => $v->change_reason, 'changed_by_name' => $v->display_name, 'created_at' => CarbonImmutable::parse($v->created_at)->toIso8601String(),
        ])->values()->all()]);
    }

    /**
     * CMP-2 · Puestos activos con y sin perfil de competencias.
     */
    public function coverage(Request $request): JsonResponse
    {
        $input = $request->validate(['filter' => ['sometimes', 'array'], 'filter.missing' => ['sometimes', 'in:0,1,true,false']]);
        $missingOnly = in_array($input['filter']['missing'] ?? null, ['1', 'true'], true);
        $rows = DB::table('job_profiles as j')->whereNull('j.deleted_at')->where('j.status', 'active')
            ->leftJoin('job_profile_competencies as r', 'r.job_profile_id', '=', 'j.id')
            ->groupBy('j.id', 'j.code', 'j.name')->orderBy('j.name')
            ->get(['j.id', 'j.code', 'j.name', DB::raw('count(r.id) as requirements')]);
        $data = [];
        foreach ($rows as $r) {
            $has = (int) $r->requirements > 0;
            if ($missingOnly && $has) {
                continue;
            }
            $data[] = ['job_profile_id' => (string) $r->id, 'code' => (string) $r->code, 'name' => (string) $r->name, 'requirements' => (int) $r->requirements, 'has_profile' => $has,
                'version' => DB::table('job_profile_competency_versions')->where('job_profile_id', $r->id)->max('version'),
                'occupants' => DB::table('employment_assignments')->where('job_profile_id', $r->id)->where('valid_from', '<=', LocalDate::string())
                    ->where(fn ($q) => $q->whereNull('valid_to')->orWhere('valid_to', '>=', LocalDate::string()))->count()];
        }

        return response()->json(['data' => $data, 'meta' => ['total' => count($data), 'missing' => count(array_filter($data, fn (array $d): bool => ! $d['has_profile']))]]);
    }

    private function find(string $id): Competency
    {
        abort_unless(preg_match('/^[0-9a-f-]{36}$/i', $id) === 1, 404);
        $c = Competency::query()->whereKey($id)->first();
        abort_unless($c instanceof Competency, 404);

        return $c;
    }

    private function jobProfile(string $id): \stdClass
    {
        abort_unless(preg_match('/^[0-9a-f-]{36}$/i', $id) === 1, 404);
        $profile = DB::table('job_profiles')->where('id', $id)->whereNull('deleted_at')->first(['id', 'tenant_id', 'code', 'name']);
        abort_unless($profile !== null, 404);

        return $profile;
    }

    /**
     * @return array<string, mixed>
     */
    private function profileView(\stdClass $profile): array
    {
        $latest = DB::table('job_profile_competency_versions')->where('job_profile_id', $profile->id)->orderByDesc('version')->first(['version', 'effective_on']);

        return [
            'job_profile_id' => (string) $profile->id, 'code' => (string) $profile->code, 'name' => (string) $profile->name,
            'version' => $latest === null ? null : (int) $latest->version,
            'effective_on' => $latest === null ? null : substr((string) $latest->effective_on, 0, 10),
            'requirements' => $this->gaps->requirements((string) $profile->id),
        ];
    }

    /**
     * @param  array<int, mixed>  $levels
     */
    private function storeLevels(Competency $c, array $levels, int $scale): void
    {
        foreach (array_values($levels) as $i => $level) {
            $level = (array) $level;
            DB::table('competency_levels')->insert(['tenant_id' => $c->tenant_id, 'competency_id' => $c->id, 'level' => $i + 1, 'scale_version' => $scale,
                'name' => mb_substr((string) ($level['name'] ?? ''), 0, 120), 'behaviors' => isset($level['behaviors']) ? (string) $level['behaviors'] : null]);
        }
    }

    private function assertDates(?string $from, ?string $to): void
    {
        if ($from !== null && $to !== null && substr($to, 0, 10) < substr($from, 0, 10)) {
            throw new AyniException('validation_failed', 422, (string) trans('performance.competencies.invalid_dates'));
        }
    }

    /**
     * @return array<string, array<int, string>>
     */
    private function rules(bool $creating): array
    {
        $req = $creating ? 'required' : 'sometimes';

        return [
            'code' => [$req, 'string', 'max:40'],
            'name' => [$req, 'string', 'max:160'],
            'description' => ['sometimes', 'nullable', 'string', 'max:4000'],
            'kind' => ['sometimes', 'in:core,leadership,functional,technical'],
            'family' => ['sometimes', 'nullable', 'string', 'max:120'],
            'scope' => ['sometimes', 'in:transversal,specific'],
            'active_from' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'active_until' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'levels' => [$creating ? 'required' : 'sometimes', 'array', 'min:2', 'max:10'],
            'levels.*.name' => ['required_with:levels', 'string', 'max:120'],
            'levels.*.behaviors' => ['required_with:levels', 'string', 'max:4000'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function view(Competency $c): array
    {
        $levels = DB::table('competency_levels')->where('competency_id', $c->id)->where('scale_version', $c->scale_version)->orderBy('level')
            ->get(['level', 'name', 'behaviors'])->map(fn ($l): array => ['level' => (int) $l->level, 'name' => (string) $l->name, 'behaviors' => $l->behaviors])->values()->all();
        $inUse = DB::table('job_profile_competencies')->where('competency_id', $c->id)->exists()
            || DB::table('employment_competency_levels')->where('competency_id', $c->id)->exists();

        return [
            'id' => (string) $c->id, 'code' => (string) $c->code, 'name' => (string) $c->name, 'description' => $c->description,
            'kind' => (string) $c->kind, 'family' => $c->family, 'scope' => (string) $c->scope,
            'active_from' => $c->active_from === null ? null : substr((string) $c->active_from, 0, 10),
            'active_until' => $c->active_until === null ? null : substr((string) $c->active_until, 0, 10),
            'status' => (string) $c->status, 'scale_version' => (int) $c->scale_version, 'levels' => $levels, 'in_use' => $inUse,
            'archived_at' => $c->archived_at === null ? null : CarbonImmutable::parse($c->archived_at)->toIso8601String(),
            'created_at' => $c->created_at === null ? null : CarbonImmutable::parse($c->created_at)->toIso8601String(),
            'updated_at' => $c->updated_at === null ? null : CarbonImmutable::parse($c->updated_at)->toIso8601String(),
        ];
    }
}
