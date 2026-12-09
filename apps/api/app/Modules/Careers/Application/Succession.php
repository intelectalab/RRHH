<?php

namespace App\Modules\Careers\Application;

use App\Modules\Careers\Domain\SuccessionPlanStateMachine as M;
use App\Shared\Audit\AuditLogger;
use App\Shared\Exceptions\AyniException;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\OutboxService;
use App\Shared\Tenancy\TenancyScope;
use Illuminate\Support\Facades\DB;

/**
 * CAR-4 · Posiciones críticas y sucesores · CAR-5 · Matriz de sucesión.
 *
 *  - La sucesión se define sobre posiciones (POS-1), no sobre puestos de catálogo; crear el plan marca la posición
 *    como crítica.
 *  - Cada sucesor se evalúa de forma individual: preparación (preparado ahora, en un año, en dos años, en desarrollo),
 *    orden y comentario. Un mismo sucesor puede estar en varias posiciones.
 *  - La lista de sucesores es confidencial: exige careers.succession_plans.view y cada lectura queda en el registro de
 *    accesos. RN-CAR-02 · El sucesor no ve su condición salvo que RRHH decida comunicarla.
 *  - RN-CAR-05 · Una posición crítica sin sucesor «preparado ahora» aparece como riesgo.
 *  - RN-CAR-09 · Si el titular o un sucesor cesa o cambia de posición, el plan queda «por revisar».
 */
final class Succession
{
    public const VIEW = 'careers.succession_plans.view';

    public const READINESS = ['ready_now', 'one_year', 'two_years', 'developing'];

    private M $machine;

    public function __construct(
        private readonly CareersAccess $access,
        private readonly AuditLogger $audit,
        private readonly OutboxService $outbox,
    ) {
        $this->machine = new M;
    }

    /**
     * @param  array<string, string>  $filters
     * @return array<int, array<string, mixed>>
     */
    public function list(array $filters, string $userId): array
    {
        $q = DB::table('succession_plans as s')->join('positions as p', 'p.id', '=', 's.position_id')->whereNull('s.deleted_at');
        if (isset($filters['status'])) {
            $q->where('s.status', $filters['status']);
        } else {
            $q->where('s.status', '!=', 'archived');
        }
        if (isset($filters['org_unit_id']) && preg_match('/^[0-9a-f-]{36}$/i', $filters['org_unit_id']) === 1) {
            $q->whereIn('p.org_unit_id', $this->access->unitTree($filters['org_unit_id']));
        }
        if (isset($filters['q'])) {
            $q->where(fn ($w) => $w->where('p.title', 'ilike', '%'.$filters['q'].'%')->orWhere('p.code', 'ilike', '%'.$filters['q'].'%'));
        }
        $rows = $q->orderBy('p.code')->get(['s.*']);
        if ($rows->isNotEmpty()) {
            $this->access->logAccess($userId, 'SuccessionPlan', null, ['successors']);
        }

        return $rows->map(fn (\stdClass $s): array => $this->present($s))->all();
    }

    /**
     * @return array<string, mixed>
     */
    public function show(string $id, string $userId): array
    {
        $plan = $this->find($id);
        $this->access->logAccess($userId, 'SuccessionPlan', $id, ['successors']);

        return $this->present($plan);
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function create(array $input, string $userId): array
    {
        $position = $input['position_id'] ?? null;
        if (! is_string($position) || preg_match('/^[0-9a-f-]{36}$/i', $position) !== 1
            || ! DB::table('positions')->where('id', $position)->whereNull('deleted_at')->whereNotIn('status', ['closed'])->exists()) {
            throw CareersAccess::invalid('position_id', (string) trans('careers.succession.position_invalid'));
        }
        if (DB::table('succession_plans')->where('position_id', $position)->whereNull('deleted_at')->exists()) {
            throw new AyniException('conflict', 409, (string) trans('careers.succession.position_taken'));
        }
        $data = $this->planInput($input);

        return DB::transaction(function () use ($position, $data, $userId): array {
            $id = (string) DB::table('succession_plans')->insertGetId(['tenant_id' => TenancyScope::requireTenant(), 'position_id' => $position,
                'status' => 'active', 'created_by_user_id' => $userId] + $data + ['criticality' => 'high']);
            // CAR-4 · Marcar la posición como crítica (dato de la posición; queda en auditoría).
            DB::table('positions')->where('id', $position)->update(['is_critical' => true]);
            $this->changed($id, $position, 'created');
            $after = $this->present($this->find($id));
            $this->audit->record('succession_plan.created', 'succession_plan', $id, null, $after);

            return $after;
        });
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function update(string $id, array $input): array
    {
        $plan = $this->find($id);
        $this->machine->getNextState((string) $plan->status, M::UPDATE);
        $data = $this->planInput($input);
        if ($data !== []) {
            DB::transaction(function () use ($plan, $data): void {
                DB::table('succession_plans')->where('id', $plan->id)->update($data);
                $this->changed((string) $plan->id, (string) $plan->position_id, 'plan_updated');
                $this->audit->record('succession_plan.updated', 'succession_plan', (string) $plan->id, (array) $plan, $data);
            });
        }

        return $this->present($this->find($id));
    }

    /**
     * @return array<string, mixed>
     */
    public function transition(string $id, string $action, ?string $comment = null): array
    {
        $plan = $this->find($id);
        $to = $this->machine->getNextState((string) $plan->status, $action);
        $changes = ['status' => $to];
        if ($action === M::ARCHIVE) {
            $changes['archived_at'] = now();
        }
        if ($action === M::MARK_REVIEWED) {
            $changes += ['review_reason' => null, 'review_flagged_at' => null];
        }
        DB::transaction(function () use ($plan, $changes, $action, $comment): void {
            DB::table('succession_plans')->where('id', $plan->id)->update($changes);
            if ($action === M::ARCHIVE) {
                DB::table('positions')->where('id', $plan->position_id)->update(['is_critical' => false]);
            }
            $this->changed((string) $plan->id, (string) $plan->position_id, $action);
            $this->audit->record("succession_plan.{$action}", 'succession_plan', (string) $plan->id, ['status' => $plan->status, 'review_reason' => $plan->review_reason], $changes, $comment);
        });

        return $this->present($this->find($id));
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function addCandidate(string $planId, array $input, string $userId): array
    {
        $plan = $this->find($planId);
        $this->machine->getNextState((string) $plan->status, M::UPDATE);
        $employment = $input['employment_id'] ?? null;
        if (! is_string($employment) || preg_match('/^[0-9a-f-]{36}$/i', $employment) !== 1
            || ! DB::table('employments')->where('id', $employment)->whereNull('deleted_at')->whereIn('status', ['active', 'suspended'])->exists()) {
            throw CareersAccess::invalid('employment_id', (string) trans('careers.succession.employment_invalid'));
        }
        if ($employment === $this->access->incumbentOf((string) $plan->position_id)) {
            throw CareersAccess::invalid('employment_id', (string) trans('careers.succession.incumbent'));
        }
        $data = $this->candidateInput($input, true);
        $existing = DB::table('succession_candidates')->where('succession_plan_id', $planId)->where('employment_id', $employment)->first();
        if ($existing !== null && $existing->removed_at === null) {
            throw new AyniException('conflict', 409, (string) trans('careers.succession.already_candidate'));
        }
        DB::transaction(function () use ($plan, $employment, $data, $existing, $userId): void {
            if ($existing !== null) {
                DB::table('succession_candidates')->where('id', $existing->id)->update($data + ['removed_at' => null, 'removed_reason' => null, 'proposed_by_user_id' => $userId, 'disclosed_at' => null, 'disclosed_by_user_id' => null]);
                $cid = (string) $existing->id;
            } else {
                $cid = (string) DB::table('succession_candidates')->insertGetId(['tenant_id' => TenancyScope::requireTenant(), 'succession_plan_id' => $plan->id,
                    'employment_id' => $employment, 'proposed_by_user_id' => $userId] + $data);
            }
            $this->changed((string) $plan->id, (string) $plan->position_id, 'candidate_added');
            $this->audit->record('succession_plan.candidate_added', 'succession_candidate', $cid, null, $data + ['employment_id' => $employment]);
        });

        return $this->present($this->find($planId));
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function updateCandidate(string $planId, string $candidateId, array $input): array
    {
        $plan = $this->find($planId);
        $this->machine->getNextState((string) $plan->status, M::UPDATE);
        $c = $this->candidate($planId, $candidateId);
        $data = $this->candidateInput($input, false);
        DB::transaction(function () use ($plan, $c, $data): void {
            DB::table('succession_candidates')->where('id', $c->id)->update($data);
            $this->changed((string) $plan->id, (string) $plan->position_id, 'candidate_updated');
            $this->audit->record('succession_plan.candidate_updated', 'succession_candidate', (string) $c->id, ['readiness' => $c->readiness, 'rank' => $c->rank, 'notes' => $c->notes], $data);
        });

        return $this->present($this->find($planId));
    }

    /**
     * @return array<string, mixed>
     */
    public function removeCandidate(string $planId, string $candidateId, ?string $reason): array
    {
        $plan = $this->find($planId);
        $this->machine->getNextState((string) $plan->status, M::UPDATE);
        $c = $this->candidate($planId, $candidateId);
        $reason = is_string($reason) && trim($reason) !== '' ? trim($reason) : null;
        if ($reason === null) {
            throw CareersAccess::invalid('reason', (string) trans('careers.reason_required'));
        }
        DB::transaction(function () use ($plan, $c, $reason): void {
            DB::table('succession_candidates')->where('id', $c->id)->update(['removed_at' => now(), 'removed_reason' => $reason]);
            $this->changed((string) $plan->id, (string) $plan->position_id, 'candidate_removed');
            $this->audit->record('succession_plan.candidate_removed', 'succession_candidate', (string) $c->id, ['removed_at' => null], ['removed_at' => now()->toIso8601String()], $reason);
        });

        return $this->present($this->find($planId));
    }

    /**
     * RN-CAR-02 · RRHH decide comunicar al sucesor su condición.
     *
     * @return array<string, mixed>
     */
    public function disclose(string $planId, string $candidateId, string $userId): array
    {
        $plan = $this->find($planId);
        $this->machine->getNextState((string) $plan->status, M::UPDATE);
        $c = $this->candidate($planId, $candidateId);
        if ($c->disclosed_at !== null) {
            throw new AyniException('invalid_transition', 409, (string) trans('careers.succession.already_disclosed'));
        }
        DB::transaction(function () use ($plan, $c, $userId): void {
            DB::table('succession_candidates')->where('id', $c->id)->update(['disclosed_at' => now(), 'disclosed_by_user_id' => $userId]);
            $this->changed((string) $plan->id, (string) $plan->position_id, 'candidate_disclosed');
            $this->audit->record('succession_plan.candidate_disclosed', 'succession_candidate', (string) $c->id, ['disclosed_at' => null], ['disclosed_at' => now()->toIso8601String()]);
        });

        return $this->present($this->find($planId));
    }

    /**
     * Posiciones para las que RRHH me comunicó que soy sucesor (solo lo comunicado; nunca la preparación ajena).
     *
     * @return array<int, array<string, mixed>>
     */
    public function nominations(string $userId): array
    {
        $own = $this->access->ownEmployments($userId);
        if ($own === []) {
            return [];
        }

        return DB::table('succession_candidates as c')->join('succession_plans as s', 's.id', '=', 'c.succession_plan_id')
            ->join('positions as p', 'p.id', '=', 's.position_id')->whereNull('s.deleted_at')->where('s.status', '!=', 'archived')
            ->whereIn('c.employment_id', $own)->whereNotNull('c.disclosed_at')->whereNull('c.removed_at')->orderBy('p.title')
            ->get(['c.id', 'c.readiness', 'c.disclosed_at', 'p.title', 'p.code'])->map(fn (\stdClass $r): array => ['id' => (string) $r->id,
                'position_title' => (string) $r->title, 'position_code' => $r->code, 'readiness' => (string) $r->readiness,
                'disclosed_at' => DevelopmentPlans::ts($r->disclosed_at)])->all();
    }

    /**
     * CAR-5 · Matriz de sucesión por unidad (con sus subunidades): cobertura por preparación de cada posición crítica;
     * las que no tienen sucesor «preparado ahora» se resaltan (RN-CAR-05).
     *
     * @return array<string, mixed>
     */
    public function matrix(?string $unitId, string $userId): array
    {
        $q = DB::table('succession_plans as s')->join('positions as p', 'p.id', '=', 's.position_id')->leftJoin('org_units as u', 'u.id', '=', 'p.org_unit_id')
            ->whereNull('s.deleted_at')->where('s.status', '!=', 'archived');
        if ($unitId !== null) {
            if (preg_match('/^[0-9a-f-]{36}$/i', $unitId) !== 1 || ! DB::table('org_units')->where('id', $unitId)->exists()) {
                throw CareersAccess::invalid('org_unit_id', (string) trans('careers.reference_invalid'));
            }
            $q->whereIn('p.org_unit_id', $this->access->unitTree($unitId));
        }
        $rows = $q->orderBy('u.name')->orderBy('p.code')->get(['s.*', 'u.name as unit_name']);
        $this->access->logAccess($userId, 'SuccessionMatrix', null, ['successors']);
        $positions = $rows->map(function (\stdClass $s): array {
            $view = $this->present($s);
            $by = array_fill_keys(self::READINESS, []);
            foreach ($view['successors'] as $c) {
                $by[$c['readiness']][] = ['employment_id' => $c['employment_id'], 'name' => $c['name'], 'rank' => $c['rank']];
            }

            return ['succession_plan_id' => $view['id'], 'position_id' => $view['position_id'], 'position_code' => $view['position_code'],
                'position_title' => $view['position_title'], 'org_unit_id' => $view['org_unit_id'], 'org_unit_name' => $view['org_unit_name'],
                'incumbent_name' => $view['incumbent_name'], 'criticality' => $view['criticality'], 'vacancy_risk' => $view['vacancy_risk'], 'status' => $view['status'],
                'coverage' => $by, 'successor_count' => count($view['successors']), 'ready_now_count' => $view['ready_now_count'], 'at_risk' => $view['at_risk']];
        })->all();

        return [
            'org_unit_id' => $unitId, 'positions' => $positions,
            'summary' => ['critical_positions' => count($positions), 'at_risk' => count(array_filter($positions, fn ($p) => $p['at_risk'])),
                'without_successor' => count(array_filter($positions, fn ($p) => $p['successor_count'] === 0)),
                'under_review' => count(array_filter($positions, fn ($p) => $p['status'] === 'under_review'))],
        ];
    }

    /**
     * RN-CAR-09 · Cese o cambio de posición del titular o de un sucesor: los planes afectados quedan «por revisar».
     */
    public function flagForEmployment(string $employmentId, string $reasonKey): int
    {
        $plans = DB::table('succession_plans as s')->whereNull('s.deleted_at')->where('s.status', '!=', 'archived')
            ->where(function ($w) use ($employmentId): void {
                $w->whereExists(fn ($q) => $q->select(DB::raw(1))->from('succession_candidates as c')->whereColumn('c.succession_plan_id', 's.id')
                    ->where('c.employment_id', $employmentId)->whereNull('c.removed_at'))
                    ->orWhereExists(fn ($q) => $q->select(DB::raw(1))->from('employment_assignments as a')->whereColumn('a.position_id', 's.position_id')
                        ->where('a.employment_id', $employmentId));
            })->get(['s.id', 's.position_id', 's.status']);
        foreach ($plans as $p) {
            $this->flag((string) $p->id, (string) $p->position_id, (string) $p->status, $reasonKey);
        }

        return $plans->count();
    }

    public function flagForPosition(string $positionId, string $reasonKey): int
    {
        $plans = DB::table('succession_plans')->whereNull('deleted_at')->where('status', '!=', 'archived')->where('position_id', $positionId)->get(['id', 'position_id', 'status']);
        foreach ($plans as $p) {
            $this->flag((string) $p->id, (string) $p->position_id, (string) $p->status, $reasonKey);
        }

        return $plans->count();
    }

    private function flag(string $id, string $position, string $status, string $reasonKey): void
    {
        $this->machine->getNextState($status, M::FLAG_REVIEW);
        DB::table('succession_plans')->where('id', $id)->update(['status' => 'under_review', 'review_reason' => (string) trans("careers.succession.review.{$reasonKey}"), 'review_flagged_at' => now()]);
        $this->changed($id, $position, 'flagged_review');
        $this->audit->record('succession_plan.flag_review', 'succession_plan', $id, ['status' => $status], ['status' => 'under_review', 'reason' => $reasonKey]);
    }

    private function changed(string $planId, string $positionId, string $change): void
    {
        // Sin datos de las personas: el evento dice qué cambió, no quién es sucesor (confidencial).
        $this->outbox->record(DomainEventTypes::SUCCESSION_UPDATED, 'succession_plan', $planId, ['succession_plan_id' => $planId, 'position_id' => $positionId, 'change' => $change]);
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function planInput(array $input): array
    {
        $out = [];
        if (array_key_exists('criticality', $input)) {
            if (! in_array($input['criticality'], ['low', 'medium', 'high'], true)) {
                throw CareersAccess::invalid('criticality', (string) trans('careers.succession.criticality_invalid'));
            }
            $out['criticality'] = $input['criticality'];
        }
        if (array_key_exists('vacancy_risk', $input)) {
            if ($input['vacancy_risk'] !== null && ! in_array($input['vacancy_risk'], ['low', 'medium', 'high'], true)) {
                throw CareersAccess::invalid('vacancy_risk', (string) trans('careers.succession.criticality_invalid'));
            }
            $out['vacancy_risk'] = $input['vacancy_risk'];
        }
        if (array_key_exists('notes', $input)) {
            $out['notes'] = is_string($input['notes']) && trim($input['notes']) !== '' ? trim($input['notes']) : null;
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function candidateInput(array $input, bool $creating): array
    {
        $out = [];
        if ($creating || array_key_exists('readiness', $input)) {
            if (! in_array($input['readiness'] ?? null, self::READINESS, true)) {
                throw CareersAccess::invalid('readiness', (string) trans('careers.succession.readiness_invalid'));
            }
            $out['readiness'] = $input['readiness'];
        }
        if (array_key_exists('rank', $input)) {
            if ($input['rank'] !== null && (! is_int($input['rank']) || $input['rank'] < 1 || $input['rank'] > 99)) {
                throw CareersAccess::invalid('rank', (string) trans('careers.succession.rank_invalid'));
            }
            $out['rank'] = $input['rank'];
        }
        if (array_key_exists('notes', $input)) {
            $out['notes'] = is_string($input['notes']) && trim($input['notes']) !== '' ? trim($input['notes']) : null;
        }
        if (array_key_exists('development_plan_id', $input)) {
            $dp = $input['development_plan_id'];
            if ($dp !== null && (! is_string($dp) || preg_match('/^[0-9a-f-]{36}$/i', $dp) !== 1 || ! DB::table('development_plans')->where('id', $dp)->whereNull('deleted_at')->exists())) {
                throw CareersAccess::invalid('development_plan_id', (string) trans('careers.reference_invalid'));
            }
            $out['development_plan_id'] = $dp;
        }

        return $out;
    }

    private function find(string $id): \stdClass
    {
        $p = preg_match('/^[0-9a-f-]{36}$/i', $id) === 1 ? DB::table('succession_plans')->where('id', $id)->whereNull('deleted_at')->first() : null;
        if ($p === null) {
            throw CareersAccess::notFound();
        }

        return $p;
    }

    private function candidate(string $planId, string $candidateId): \stdClass
    {
        $c = preg_match('/^[0-9a-f-]{36}$/i', $candidateId) === 1
            ? DB::table('succession_candidates')->where('id', $candidateId)->where('succession_plan_id', $planId)->whereNull('removed_at')->first() : null;
        if ($c === null) {
            throw CareersAccess::notFound();
        }

        return $c;
    }

    /**
     * @return array<string, mixed>
     */
    private function present(\stdClass $s): array
    {
        $pos = DB::table('positions as p')->leftJoin('org_units as u', 'u.id', '=', 'p.org_unit_id')->where('p.id', $s->position_id)
            ->first(['p.code', 'p.title', 'p.org_unit_id', 'u.name as unit_name']);
        $incumbent = $this->access->incumbentOf((string) $s->position_id);
        $candidates = DB::table('succession_candidates')->where('succession_plan_id', $s->id)->whereNull('removed_at')
            ->orderByRaw("array_position(ARRAY['ready_now','one_year','two_years','developing'], readiness)")->orderBy('rank')->get();
        $readyNow = $candidates->where('readiness', 'ready_now')->count();

        return [
            'id' => (string) $s->id, 'position_id' => (string) $s->position_id, 'position_code' => $pos?->code, 'position_title' => $pos?->title,
            'org_unit_id' => $pos?->org_unit_id, 'org_unit_name' => $pos?->unit_name, 'incumbent_employment_id' => $incumbent,
            'incumbent_name' => $this->access->personName($incumbent), 'criticality' => (string) $s->criticality, 'vacancy_risk' => $s->vacancy_risk,
            'notes' => $s->notes, 'status' => (string) $s->status, 'review_reason' => $s->review_reason, 'review_flagged_at' => DevelopmentPlans::ts($s->review_flagged_at),
            'ready_now_count' => $readyNow, 'at_risk' => $readyNow === 0,
            'successors' => $candidates->map(fn (\stdClass $c): array => ['id' => (string) $c->id, 'employment_id' => (string) $c->employment_id,
                'name' => $this->access->personName((string) $c->employment_id), 'readiness' => (string) $c->readiness, 'rank' => $c->rank === null ? null : (int) $c->rank,
                'notes' => $c->notes, 'development_plan_id' => $c->development_plan_id, 'disclosed_at' => DevelopmentPlans::ts($c->disclosed_at)])->values()->all(),
            'archived_at' => DevelopmentPlans::ts($s->archived_at),
            'allowed_actions' => array_values(array_diff($this->machine->allowedActions((string) $s->status), [M::UPDATE, M::FLAG_REVIEW])),
            'created_at' => DevelopmentPlans::ts($s->created_at), 'updated_at' => DevelopmentPlans::ts($s->updated_at),
        ];
    }
}
