<?php

namespace App\Modules\Careers\Application;

use App\Modules\Careers\Domain\CareerPathStateMachine as M;
use App\Shared\Audit\AuditLogger;
use App\Shared\Tenancy\TenancyScope;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;

/**
 * CAR-2 · Rutas de carrera · CAR-3 · Brechas frente al siguiente paso.
 *
 *  - Una ruta enlaza puestos de catálogo: cada paso va de un puesto origen (sin origen = puesto de entrada) a un
 *    puesto destino, con meses típicos y requisitos. Varios pasos desde un mismo origen son una bifurcación; un paso
 *    lateral cambia de familia sin subir de nivel.
 *  - El colaborador ve las rutas posibles desde su puesto actual (solo rutas activas).
 *  - RN-CAR-03 · La brecha se calcula contra el perfil de competencias del puesto destino, con acciones sugeridas que
 *    pueden agregarse al plan de desarrollo. La vista informa requisitos: no promete promociones.
 */
final class CareerPaths
{
    private M $machine;

    public function __construct(
        private readonly CareersAccess $access,
        private readonly DevelopmentPlans $plans,
        private readonly AuditLogger $audit,
    ) {
        $this->machine = new M;
    }

    /**
     * @param  array<string, string>  $filters
     * @return array<int, array<string, mixed>>
     */
    public function list(array $filters, bool $includeArchived): array
    {
        $q = DB::table('career_paths')->whereNull('deleted_at');
        if (isset($filters['status'])) {
            $q->where('status', $filters['status']);
        } elseif (! $includeArchived) {
            $q->where('status', 'active');
        }
        if (isset($filters['q'])) {
            $q->where('name', 'ilike', '%'.$filters['q'].'%');
        }
        if (isset($filters['job_profile_id'])) {
            $q->whereExists(fn ($s) => $s->select(DB::raw(1))->from('career_path_steps as s')->whereColumn('s.career_path_id', 'career_paths.id')
                ->where(fn ($w) => $w->where('s.job_profile_id', $filters['job_profile_id'])->orWhere('s.from_job_profile_id', $filters['job_profile_id'])));
        }

        return $q->orderBy('name')->get()->map(fn (\stdClass $p): array => $this->present($p, $includeArchived))->all();
    }

    /**
     * @return array<string, mixed>
     */
    public function show(string $id, bool $canManage): array
    {
        $p = $this->find($id);
        if ($p->status === 'archived' && ! $canManage) {
            throw CareersAccess::notFound();
        }

        return $this->present($p, $canManage);
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function create(array $input, string $userId): array
    {
        $name = trim((string) ($input['name'] ?? ''));
        if ($name === '') {
            throw CareersAccess::invalid('name', (string) trans('careers.paths.name_required'));
        }
        $steps = $this->steps($input['steps'] ?? null);
        $family = $this->family($input['job_family_id'] ?? null);

        return DB::transaction(function () use ($name, $input, $family, $steps, $userId): array {
            $id = (string) DB::table('career_paths')->insertGetId(['tenant_id' => TenancyScope::requireTenant(), 'name' => $name,
                'description' => $this->text($input['description'] ?? null), 'job_family_id' => $family, 'status' => 'active', 'created_by_user_id' => $userId]);
            $this->writeSteps($id, $steps);
            $after = $this->present($this->find($id), true);
            $this->audit->record('career_path.created', 'career_path', $id, null, $after);

            return $after;
        });
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function update(string $id, array $input): array
    {
        $p = $this->find($id);
        $this->machine->getNextState((string) $p->status, M::UPDATE);
        $before = $this->present($p, true);
        $changes = [];
        if (array_key_exists('name', $input)) {
            $changes['name'] = trim((string) $input['name']);
            if ($changes['name'] === '') {
                throw CareersAccess::invalid('name', (string) trans('careers.paths.name_required'));
            }
        }
        if (array_key_exists('description', $input)) {
            $changes['description'] = $this->text($input['description']);
        }
        if (array_key_exists('job_family_id', $input)) {
            $changes['job_family_id'] = $this->family($input['job_family_id']);
        }
        $steps = array_key_exists('steps', $input) ? $this->steps($input['steps']) : null;

        return DB::transaction(function () use ($id, $changes, $steps, $before): array {
            if ($changes !== []) {
                DB::table('career_paths')->where('id', $id)->update($changes);
            }
            if ($steps !== null) {
                $this->writeSteps($id, $steps);
            }
            $after = $this->present($this->find($id), true);
            $this->audit->record('career_path.updated', 'career_path', $id, $before, $after);

            return $after;
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function transition(string $id, string $action): array
    {
        $p = $this->find($id);
        $to = $this->machine->getNextState((string) $p->status, $action);
        DB::transaction(function () use ($p, $to, $action): void {
            DB::table('career_paths')->where('id', $p->id)->update(['status' => $to, 'archived_at' => $to === 'archived' ? now() : null]);
            $this->audit->record("career_path.{$action}", 'career_path', (string) $p->id, ['status' => $p->status], ['status' => $to]);
        });

        return $this->present($this->find($id), true);
    }

    /**
     * Rutas posibles desde mi puesto: los pasos de rutas activas que salen de él, con su destino.
     *
     * @return array<string, mixed>
     */
    public function mine(string $userId): array
    {
        $employment = $this->access->ownEmployments($userId)[0] ?? null;
        $profile = $employment === null ? null : $this->access->currentJobProfile($employment);
        $next = $profile === null ? collect() : DB::table('career_path_steps as s')->join('career_paths as p', 'p.id', '=', 's.career_path_id')
            ->join('job_profiles as j', 'j.id', '=', 's.job_profile_id')->whereNull('p.deleted_at')->where('p.status', 'active')
            ->where('s.from_job_profile_id', $profile)->orderBy('p.name')->orderBy('s.step_order')
            ->get(['s.*', 'p.name as path_name', 'j.name as job_profile_name']);

        return [
            'employment_id' => $employment, 'job_profile_id' => $profile,
            'job_profile_name' => $profile === null ? null : DB::table('job_profiles')->where('id', $profile)->value('name'),
            'next_steps' => $next->map(fn (\stdClass $s): array => ['career_path_id' => (string) $s->career_path_id, 'career_path_name' => (string) $s->path_name,
                'job_profile_id' => (string) $s->job_profile_id, 'job_profile_name' => (string) $s->job_profile_name, 'typical_months' => $s->typical_months === null ? null : (int) $s->typical_months,
                'is_lateral' => (bool) $s->is_lateral, 'requirements' => $s->requirements])->values()->all(),
            'notice' => (string) trans('careers.paths.not_a_promise'),
        ];
    }

    /**
     * CAR-3 · Brecha frente a un puesto destino, con acciones sugeridas por competencia.
     *
     * @return array<string, mixed>
     */
    public function gaps(string $employmentId, ?string $target, string $userId): array
    {
        if (! in_array($employmentId, $this->access->ownEmployments($userId), true)
            && ! $this->access->reaches($userId, DevelopmentPlans::VIEW, $employmentId)) {
            throw CareersAccess::notFound();
        }
        if ($target === null || preg_match('/^[0-9a-f-]{36}$/i', $target) !== 1 || ! DB::table('job_profiles')->where('id', $target)->whereNull('deleted_at')->exists()) {
            throw CareersAccess::invalid('target_job_profile_id', (string) trans('careers.paths.target_required'));
        }
        $gaps = array_values($this->plans->gapsFor($employmentId, $target));
        foreach ($gaps as $i => $g) {
            $gaps[$i]['suggested_actions'] = $this->suggestions($g);
        }

        return [
            'employment_id' => $employmentId, 'current_job_profile_id' => $this->access->currentJobProfile($employmentId),
            'target_job_profile_id' => $target, 'target_job_profile_name' => DB::table('job_profiles')->where('id', $target)->value('name'),
            'competencies' => $gaps,
            'summary' => ['required' => count($gaps), 'meets' => count(array_filter($gaps, fn ($g) => $g['status'] === 'meets')),
                'below' => count(array_filter($gaps, fn ($g) => $g['status'] === 'below')), 'not_assessed' => count(array_filter($gaps, fn ($g) => $g['status'] === 'not_assessed'))],
            'notice' => (string) trans('careers.paths.not_a_promise'),
        ];
    }

    /**
     * Acciones sugeridas según el tamaño de la brecha (orientativas: quien arma el plan decide).
     *
     * @param  array<string, mixed>  $g
     * @return array<int, array{action_kind: string, description: string, competency_id: string, target_level: int}>
     */
    private function suggestions(array $g): array
    {
        $name = (string) $g['competency_name'];
        $kinds = match (true) {
            $g['status'] === 'not_assessed' => ['follow_up'],
            $g['status'] === 'meets' => [],
            BigDecimal::of((string) $g['gap'])->isGreaterThan(1) => ['course', 'mentoring', 'project'],
            default => ['project', 'coaching'],
        };

        return array_map(fn (string $k): array => ['action_kind' => $k, 'description' => (string) trans("careers.suggest.{$k}", ['name' => $name, 'level' => $g['required_level']]),
            'competency_id' => (string) $g['competency_id'], 'target_level' => (int) $g['required_level']], $kinds);
    }

    /**
     * @return array<int, array{from_job_profile_id: ?string, job_profile_id: string, step_order: int, typical_months: ?int, is_lateral: bool, requirements: ?string}>
     */
    private function steps(mixed $raw): array
    {
        if (! is_array($raw) || $raw === []) {
            throw CareersAccess::invalid('steps', (string) trans('careers.paths.steps_required'));
        }
        $out = [];
        $seen = [];
        foreach (array_values($raw) as $i => $s) {
            $s = is_array($s) ? $s : [];
            $to = $s['job_profile_id'] ?? null;
            $from = $s['from_job_profile_id'] ?? null;
            foreach (['job_profile_id' => $to, 'from_job_profile_id' => $from] as $f => $v) {
                if (($f === 'job_profile_id' || $v !== null) && (! is_string($v) || preg_match('/^[0-9a-f-]{36}$/i', $v) !== 1
                    || ! DB::table('job_profiles')->where('id', $v)->whereNull('deleted_at')->exists())) {
                    throw CareersAccess::invalid("steps.{$i}.{$f}", (string) trans('careers.paths.profile_invalid'));
                }
            }
            if ($from === $to) {
                throw CareersAccess::invalid("steps.{$i}.job_profile_id", (string) trans('careers.paths.step_loop'));
            }
            $key = ($from ?? '-').'>'.$to;
            if (isset($seen[$key])) {
                throw CareersAccess::invalid("steps.{$i}", (string) trans('careers.paths.step_duplicate'));
            }
            $seen[$key] = true;
            $months = $s['typical_months'] ?? null;
            if ($months !== null && (! is_int($months) || $months < 0 || $months > 600)) {
                throw CareersAccess::invalid("steps.{$i}.typical_months", (string) trans('careers.paths.months_invalid'));
            }
            $out[] = ['from_job_profile_id' => $from, 'job_profile_id' => (string) $to, 'step_order' => is_int($s['step_order'] ?? null) ? $s['step_order'] : $i + 1,
                'typical_months' => $months, 'is_lateral' => (bool) ($s['is_lateral'] ?? false), 'requirements' => $this->text($s['requirements'] ?? null)];
        }

        return $out;
    }

    /**
     * @param  array<int, array<string, mixed>>  $steps
     */
    private function writeSteps(string $pathId, array $steps): void
    {
        DB::table('career_path_steps')->where('career_path_id', $pathId)->delete();
        foreach ($steps as $s) {
            DB::table('career_path_steps')->insert(['tenant_id' => TenancyScope::requireTenant(), 'career_path_id' => $pathId] + $s);
        }
    }

    private function family(mixed $v): ?string
    {
        if ($v === null || $v === '') {
            return null;
        }
        if (! is_string($v) || preg_match('/^[0-9a-f-]{36}$/i', $v) !== 1 || ! DB::table('job_families')->where('id', $v)->exists()) {
            throw CareersAccess::invalid('job_family_id', (string) trans('careers.reference_invalid'));
        }

        return $v;
    }

    private function find(string $id): \stdClass
    {
        $p = preg_match('/^[0-9a-f-]{36}$/i', $id) === 1 ? DB::table('career_paths')->where('id', $id)->whereNull('deleted_at')->first() : null;
        if ($p === null) {
            throw CareersAccess::notFound();
        }

        return $p;
    }

    private function text(mixed $v): ?string
    {
        $t = is_string($v) ? trim($v) : '';

        return $t === '' ? null : $t;
    }

    /**
     * @return array<string, mixed>
     */
    private function present(\stdClass $p, bool $canManage): array
    {
        $steps = DB::table('career_path_steps as s')->join('job_profiles as j', 'j.id', '=', 's.job_profile_id')
            ->leftJoin('job_profiles as f', 'f.id', '=', 's.from_job_profile_id')->where('s.career_path_id', $p->id)
            ->orderBy('s.step_order')->orderBy('j.name')->get(['s.*', 'j.name as job_profile_name', 'f.name as from_job_profile_name']);

        return [
            'id' => (string) $p->id, 'name' => (string) $p->name, 'description' => $p->description, 'job_family_id' => $p->job_family_id,
            'status' => (string) $p->status, 'archived_at' => DevelopmentPlans::ts($p->archived_at),
            'steps' => $steps->map(fn (\stdClass $s): array => ['id' => (string) $s->id, 'from_job_profile_id' => $s->from_job_profile_id, 'from_job_profile_name' => $s->from_job_profile_name,
                'job_profile_id' => (string) $s->job_profile_id, 'job_profile_name' => (string) $s->job_profile_name, 'step_order' => (int) $s->step_order,
                'typical_months' => $s->typical_months === null ? null : (int) $s->typical_months, 'is_lateral' => (bool) $s->is_lateral, 'requirements' => $s->requirements])->all(),
            'allowed_actions' => $canManage ? array_values(array_diff($this->machine->allowedActions((string) $p->status), [M::UPDATE])) : [],
            'created_at' => DevelopmentPlans::ts($p->created_at), 'updated_at' => DevelopmentPlans::ts($p->updated_at),
        ];
    }
}
