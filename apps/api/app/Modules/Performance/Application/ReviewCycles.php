<?php

namespace App\Modules\Performance\Application;

use App\Modules\Performance\Domain\ReviewCycleStateMachine;
use App\Shared\Audit\AuditLogger;
use App\Shared\Exceptions\AyniException;
use App\Shared\Exceptions\InvalidTransitionException;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\OutboxService;
use App\Shared\Settings\ParameterResolver;
use App\Shared\Tenancy\TenancyScope;
use App\Shared\Time\LocalDate;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * DES-1 · Campañas de evaluación (ME-25) y su población.
 *
 * - Tipo 90° (jefe), 180° (auto y jefe), 270° (más subordinados) o 360° (más pares, que propone el evaluado y valida
 *   el jefe); periodo evaluado, fecha de corte, plazos y pesos por tipo de evaluador (si se indican, suman 100).
 * - La población se arma con filtros (empresa, unidades con sus hijas, sedes, puestos, niveles y antigüedad mínima) y
 *   se ajusta persona a persona (agregar o excluir con motivo). Se puede clonar una campaña anterior.
 * - Lanzar congela a cada evaluado con su puesto, unidad, jefe vigente a la fecha de corte y formulario por nivel
 *   (RN-DES-01), y crea sus evaluaciones (ReviewerNetwork). Pasar a calibración bloquea las respuestas y calcula los
 *   resultados; publicar exige la calibración registrada; cerrar deja los resultados como insumo (RN-DES-09).
 */
final class ReviewCycles
{
    public const WEIGHT_FIELDS = ['self_weight', 'manager_weight', 'peer_weight', 'report_weight', 'other_weight', 'goals_weight'];

    private const EDITABLE = ['name', 'description', 'kind', 'period_start', 'period_end', 'cutoff_date', 'evaluation_due_on', 'feedback_due_on',
        'legal_entity_id', 'review_template_id', 'self_weight', 'manager_weight', 'peer_weight', 'report_weight', 'other_weight', 'goals_weight',
        'anonymous_peers', 'min_anonymous_responses', 'min_tenure_days', 'population_filters', 'goal_cycle_id'];

    public function __construct(
        private readonly ReviewCycleStateMachine $machine,
        private readonly ReviewerNetwork $network,
        private readonly ReviewResults $results,
        private readonly ParameterResolver $parameters,
        private readonly AuditLogger $audit,
        private readonly OutboxService $outbox,
        private readonly ReviewAccess $access,
        private readonly GoalAttainment $goals,
    ) {}

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function create(array $input, ?string $userId, ?string $clonedFrom = null): array
    {
        $data = $this->validated($input, null);
        $levelTemplates = array_key_exists('level_templates', $input) ? $this->levelTemplates($input['level_templates']) : [];
        $data['min_anonymous_responses'] ??= (int) ($this->parameters->value('desempeno.minimo_respuestas_anonimas', $data['legal_entity_id'] ?? null) ?? 3);

        return DB::transaction(function () use ($data, $levelTemplates, $clonedFrom): array {
            $id = (string) DB::table('performance_cycles')->insertGetId(['tenant_id' => TenancyScope::requireTenant(), 'status' => 'draft',
                'cloned_from_cycle_id' => $clonedFrom] + $this->encode($data));
            $this->saveLevelTemplates($id, $levelTemplates);
            $this->audit->record('performance_cycle.created', 'performance_cycle', $id, null, $data + ['cloned_from_cycle_id' => $clonedFrom]);

            return $this->show($id);
        });
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function update(string $id, array $input): array
    {
        $c = $this->find($id);
        if ($c->status !== 'draft') {
            throw new AyniException('cycle_not_editable', 409, (string) trans('performance.cycles.not_editable'));
        }
        $data = $this->validated($input, $c);
        $levelTemplates = array_key_exists('level_templates', $input) ? $this->levelTemplates($input['level_templates']) : null;

        return DB::transaction(function () use ($id, $c, $data, $levelTemplates): array {
            if ($data !== []) {
                DB::table('performance_cycles')->where('id', $id)->update($this->encode($data));
            }
            if ($levelTemplates !== null) {
                $this->saveLevelTemplates($id, $levelTemplates);
            }
            $this->audit->record('performance_cycle.updated', 'performance_cycle', $id, array_intersect_key((array) $c, $data), $data);

            return $this->show($id);
        });
    }

    /**
     * Copia la configuración de una campaña anterior (formulario, pesos, filtros y formularios por nivel), sin
     * evaluados ni evaluaciones; nombre y fechas pueden venir en la entrada.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function clone(string $id, array $input, ?string $userId): array
    {
        $c = $this->find($id);
        $base = array_intersect_key((array) $c, array_flip(self::EDITABLE));
        $base['population_filters'] = $c->population_filters === null ? null : json_decode((string) $c->population_filters, true);
        $base['name'] = (string) trans('performance.cycles.copy_of', ['name' => $c->name]);
        foreach (['evaluation_due_on', 'feedback_due_on', 'cutoff_date'] as $k) {
            $base[$k] = null;
        }
        $levels = DB::table('performance_cycle_templates')->where('performance_cycle_id', $id)->get(['job_level_id', 'review_template_id'])
            ->map(fn (\stdClass $r): array => ['job_level_id' => (string) $r->job_level_id, 'review_template_id' => (string) $r->review_template_id])->all();
        // Una plantilla de la campaña original que ya no está publicada (archivada) se deja para elegir otra.
        $published = fn (?string $t): bool => $t !== null && DB::table('review_templates')->where('id', $t)->where('status', 'published')->exists();
        $input = array_merge($base, ['level_templates' => array_values(array_filter($levels, fn (array $l): bool => $published($l['review_template_id'])))], $input);
        if (! $published(is_string($input['review_template_id'] ?? null) ? $input['review_template_id'] : null)) {
            throw ValidationException::withMessages(['review_template_id' => [(string) trans('performance.cycles.template_not_published')]]);
        }

        return $this->create($input, $userId, $id);
    }

    // ---------------------------------------------------------------- Población

    /**
     * Arma la población con los filtros (solo en borrador). Conserva a quienes se agregaron a mano y a los excluidos con
     * motivo; reemplaza al resto.
     *
     * @return array<string, mixed>
     */
    public function populate(string $id): array
    {
        $c = $this->find($id);
        if ($c->status !== 'draft') {
            throw new InvalidTransitionException((string) $c->status, $this->machine->allowedActions((string) $c->status));
        }
        $cutoff = $this->cutoff($c);
        $ids = $this->matchingEmployments($c, $cutoff);

        return DB::transaction(function () use ($id, $ids): array {
            $kept = DB::table('performance_cycle_participants')->where('performance_cycle_id', $id)
                ->where(fn ($q) => $q->where('is_manual', true)->orWhere('status', 'excluded'))->pluck('employment_id')->map(fn ($v): string => (string) $v)->all();
            DB::table('performance_cycle_participants')->where('performance_cycle_id', $id)->where('is_manual', false)->where('status', '!=', 'excluded')->delete();
            $tenant = TenancyScope::requireTenant();
            $added = 0;
            foreach (array_diff($ids, $kept) as $e) {
                DB::table('performance_cycle_participants')->insert(['tenant_id' => $tenant, 'performance_cycle_id' => $id, 'employment_id' => $e, 'status' => 'pending']);
                $added++;
            }
            $this->audit->record('performance_cycle.populated', 'performance_cycle', $id, null, ['participants' => $added, 'kept' => count($kept)]);

            return $this->show($id);
        });
    }

    /**
     * Agrega una persona a mano (borrador o en evaluación: en evaluación se congela y se le crean sus evaluaciones).
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function addParticipant(string $id, array $input, ?string $userId): array
    {
        $c = $this->find($id);
        if (! in_array($c->status, ['draft', 'in_progress'], true)) {
            throw new InvalidTransitionException((string) $c->status, $this->machine->allowedActions((string) $c->status));
        }
        $employment = is_string($input['employment_id'] ?? null) ? (string) $input['employment_id'] : '';
        $e = preg_match('/^[0-9a-f-]{36}$/i', $employment) === 1 ? DB::table('employments')->where('id', $employment)->whereNull('deleted_at')
            ->whereIn('status', ['active', 'suspended', 'terminating'])->first() : null;
        if ($e === null || ($userId !== null && ! $this->access->inScope($userId, 'performance.cycles.update', $employment))) {
            throw ValidationException::withMessages(['employment_id' => [(string) trans('validation.exists', ['attribute' => 'employment_id'])]]);
        }
        if ($c->legal_entity_id !== null && (string) $e->legal_entity_id !== (string) $c->legal_entity_id) {
            throw ValidationException::withMessages(['employment_id' => [(string) trans('performance.cycles.other_entity')]]);
        }
        $existing = DB::table('performance_cycle_participants')->where('performance_cycle_id', $id)->where('employment_id', $employment)->first();
        if ($existing !== null) {
            throw new AyniException('participant_exists', 409, (string) trans('performance.cycles.participant_exists'));
        }

        return DB::transaction(function () use ($id, $c, $employment): array {
            $pid = (string) DB::table('performance_cycle_participants')->insertGetId(['tenant_id' => TenancyScope::requireTenant(), 'performance_cycle_id' => $id,
                'employment_id' => $employment, 'status' => 'pending', 'is_manual' => true]);
            if ($c->status === 'in_progress') {
                $this->freeze($c, $pid);
                $this->network->build($c, $pid);
            }
            $this->audit->record('performance_cycle.participant_added', 'performance_cycle', $id, null, ['employment_id' => $employment]);

            return $this->participant($pid);
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function excludeParticipant(string $participantId, ?string $reason): array
    {
        $p = $this->participantRow($participantId);
        $c = $this->find((string) $p->performance_cycle_id);
        if ($reason === null || trim($reason) === '') {
            throw ValidationException::withMessages(['reason' => [(string) trans('performance.cycles.reason_required')]]);
        }
        if ($p->status === 'excluded' || ! in_array($c->status, ['draft', 'in_progress'], true)) {
            throw new InvalidTransitionException((string) $p->status, []);
        }

        return DB::transaction(function () use ($p, $reason): array {
            DB::table('performance_cycle_participants')->where('id', $p->id)->update(['status' => 'excluded', 'exclusion_reason' => trim($reason)]);
            $this->network->cancelFor((string) $p->id, trim($reason));
            $this->audit->record('performance_cycle.participant_excluded', 'performance_cycle_participant', (string) $p->id, ['status' => $p->status], ['status' => 'excluded'], $reason);

            return $this->participant((string) $p->id);
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function includeParticipant(string $participantId): array
    {
        $p = $this->participantRow($participantId);
        $c = $this->find((string) $p->performance_cycle_id);
        if ($p->status !== 'excluded' || $c->status !== 'draft') {
            throw new InvalidTransitionException((string) $p->status, []);
        }
        DB::table('performance_cycle_participants')->where('id', $p->id)->update(['status' => 'pending', 'exclusion_reason' => null]);
        $this->audit->record('performance_cycle.participant_included', 'performance_cycle_participant', (string) $p->id, ['status' => 'excluded'], ['status' => 'pending']);

        return $this->participant((string) $p->id);
    }

    // ---------------------------------------------------------------- Transiciones

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function transition(string $id, string $action, ?string $userId, array $input = []): array
    {
        $reason = is_string($input['reason'] ?? null) ? trim((string) $input['reason']) : null;
        if ($action === 'cancel' && ($reason === null || $reason === '')) {
            throw ValidationException::withMessages(['reason' => [(string) trans('performance.cycles.reason_required')]]);
        }

        return DB::transaction(function () use ($id, $action, $userId, $reason): array {
            $c = DB::table('performance_cycles')->where('id', $id)->whereNull('deleted_at')->lockForUpdate()->first();
            if ($c === null) {
                throw new AyniException('not_found', 404, (string) trans('errors.not_found'));
            }
            if (! $this->machine->can((string) $c->status, $action)) {
                throw new InvalidTransitionException((string) $c->status, $this->machine->allowedActions((string) $c->status));
            }
            $next = $this->machine->getNextState((string) $c->status, $action);
            $extra = [];
            $payload = ['cycle_id' => $id];
            $event = null;
            switch ($action) {
                case 'launch':
                    $count = $this->launch($c);
                    $extra = ['launched_at' => now(), 'cutoff_date' => $this->cutoff($c)];
                    $payload['participants'] = $count;
                    $event = DomainEventTypes::REVIEW_CYCLE_LAUNCHED;
                    break;
                case 'start-calibration':
                    $this->assertEvaluationFinished($c);
                    $this->network->closeEvaluation($id);
                    $this->results->calculateCycle($id);
                    $extra = ['evaluation_closed_at' => now()];
                    $event = DomainEventTypes::REVIEW_CYCLE_EVALUATION_CLOSED;
                    break;
                case 'publish':
                    if (DB::table('calibration_sessions')->where('performance_cycle_id', $id)->where('status', '!=', 'closed')->exists()
                        || ! DB::table('calibration_sessions')->where('performance_cycle_id', $id)->where('status', 'closed')->exists()) {
                        throw ValidationException::withMessages(['calibration' => [(string) trans('performance.cycles.calibration_required')]]);
                    }
                    $payload['participants'] = $this->results->publish($c, $userId);
                    $extra = ['results_published_at' => now()];
                    $event = DomainEventTypes::REVIEW_PUBLISHED;
                    break;
                case 'close':
                    // OKR-5 · El cumplimiento de objetivos queda congelado al cerrar la campaña.
                    $payload['goals_frozen'] = $this->goals->freezeCycle($id);
                    $extra = ['closed_at' => now()];
                    $event = DomainEventTypes::REVIEW_CYCLE_CLOSED;
                    break;
                case 'cancel':
                    foreach (DB::table('performance_cycle_participants')->where('performance_cycle_id', $id)->pluck('id') as $pid) {
                        $this->network->cancelFor((string) $pid, (string) $reason);
                    }
                    $extra = ['cancelled_at' => now(), 'cancellation_reason' => $reason];
                    $payload['reason'] = $reason;
                    $event = DomainEventTypes::REVIEW_CYCLE_CANCELLED;
                    break;
            }
            DB::table('performance_cycles')->where('id', $id)->update(['status' => $next] + $extra);
            $this->audit->record('performance_cycle.'.$action, 'performance_cycle', $id, ['status' => (string) $c->status], ['status' => $next], $reason);
            if ($event !== null) {
                $this->outbox->record($event, 'performance_cycle', $id, $payload);
            }

            return $this->show($id);
        });
    }

    /**
     * RN-DES-08 · Recuerda a los evaluadores con evaluaciones pendientes (a lo sumo una vez por día).
     *
     * @return array<string, mixed>
     */
    public function remind(string $id): array
    {
        $c = $this->find($id);
        if ($c->status !== 'in_progress') {
            throw new InvalidTransitionException((string) $c->status, $this->machine->allowedActions((string) $c->status));
        }

        return ['reminded' => $this->network->remind($c, true)];
    }

    // ---------------------------------------------------------------- Lecturas

    /**
     * @return array<string, mixed>
     */
    public function show(string $id): array
    {
        return $this->present($this->find($id));
    }

    /**
     * @return array<string, mixed>
     */
    public function present(\stdClass $c): array
    {
        $counts = DB::table('performance_cycle_participants')->where('performance_cycle_id', $c->id)
            ->selectRaw("count(*) FILTER (WHERE status <> 'excluded') AS participants, count(*) FILTER (WHERE status = 'excluded') AS excluded, count(*) FILTER (WHERE acknowledged_at IS NOT NULL) AS acknowledged")->first();
        $reviews = DB::table('reviews as r')->join('performance_cycle_participants as p', 'p.id', '=', 'r.performance_cycle_participant_id')
            ->where('p.performance_cycle_id', $c->id)->where('r.nomination_status', 'approved')->whereNotIn('r.status', ['cancelled', 'declined'])
            ->selectRaw("count(*) AS total, count(*) FILTER (WHERE r.status NOT IN ('pending','in_progress')) AS submitted")->first();
        $allowed = $this->machine->allowedActions((string) $c->status);
        $legalEntity = $c->legal_entity_id === null ? null : DB::table('legal_entities')->where('id', $c->legal_entity_id)->selectRaw('coalesce(trade_name, legal_name) AS n')->value('n');

        return [
            'id' => (string) $c->id, 'name' => (string) $c->name, 'description' => $c->description, 'kind' => (string) $c->kind,
            'period_start' => (string) $c->period_start, 'period_end' => (string) $c->period_end, 'cutoff_date' => $c->cutoff_date,
            'evaluation_due_on' => $c->evaluation_due_on, 'feedback_due_on' => $c->feedback_due_on,
            'legal_entity_id' => $c->legal_entity_id, 'legal_entity_name' => $legalEntity,
            'review_template_id' => (string) $c->review_template_id, 'goal_cycle_id' => $c->goal_cycle_id,
            'goal_cycle_name' => $c->goal_cycle_id === null ? null : DB::table('goal_cycles')->where('id', $c->goal_cycle_id)->value('name'),
            'review_template_name' => DB::table('review_templates')->where('id', $c->review_template_id)->value('name'),
            'level_templates' => DB::table('performance_cycle_templates as t')->join('job_levels as l', 'l.id', '=', 't.job_level_id')
                ->where('t.performance_cycle_id', $c->id)->orderBy('l.rank')->get(['t.job_level_id', 'l.name as job_level_name', 't.review_template_id'])
                ->map(fn (\stdClass $r): array => ['job_level_id' => (string) $r->job_level_id, 'job_level_name' => (string) $r->job_level_name, 'review_template_id' => (string) $r->review_template_id])->all(),
            'self_weight' => $this->dec($c->self_weight), 'manager_weight' => $this->dec($c->manager_weight), 'peer_weight' => $this->dec($c->peer_weight),
            'report_weight' => $this->dec($c->report_weight), 'other_weight' => $this->dec($c->other_weight), 'goals_weight' => $this->dec($c->goals_weight),
            'anonymous_peers' => (bool) $c->anonymous_peers, 'min_anonymous_responses' => (int) $c->min_anonymous_responses,
            'min_tenure_days' => $c->min_tenure_days === null ? null : (int) $c->min_tenure_days,
            'population_filters' => $c->population_filters === null ? null : json_decode((string) $c->population_filters, true),
            'status' => (string) $c->status, 'cloned_from_cycle_id' => $c->cloned_from_cycle_id,
            'launched_at' => $this->ts($c->launched_at), 'evaluation_closed_at' => $this->ts($c->evaluation_closed_at),
            'results_published_at' => $this->ts($c->results_published_at), 'closed_at' => $this->ts($c->closed_at),
            'cancelled_at' => $this->ts($c->cancelled_at), 'cancellation_reason' => $c->cancellation_reason,
            'counts' => ['participants' => (int) ($counts->participants ?? 0), 'excluded' => (int) ($counts->excluded ?? 0),
                'acknowledged' => (int) ($counts->acknowledged ?? 0), 'reviews' => (int) ($reviews->total ?? 0), 'reviews_submitted' => (int) ($reviews->submitted ?? 0)],
            'allowed_actions' => array_merge($allowed, $c->status === 'in_progress' ? ['remind'] : []),
            'created_at' => $this->ts($c->created_at), 'updated_at' => $this->ts($c->updated_at),
        ];
    }

    /**
     * Avance por unidad (DES-4): evaluados, evaluaciones y enviadas, y las vencidas.
     *
     * @return array<string, mixed>
     */
    public function progress(string $id, ?string $userId): array
    {
        $c = $this->find($id);
        $q = DB::table('reviews as r')->join('performance_cycle_participants as p', 'p.id', '=', 'r.performance_cycle_participant_id')
            ->leftJoin('org_units as u', 'u.id', '=', 'p.org_unit_id')
            ->where('p.performance_cycle_id', $id)->where('p.status', '!=', 'excluded')->where('r.nomination_status', 'approved')->whereNotIn('r.status', ['cancelled', 'declined']);
        if ($userId !== null) {
            $this->access->applyScope($q, $userId, 'performance.cycles.view', 'p.employment_id');
        }
        $rows = $q->groupBy('p.org_unit_id', 'u.name')->selectRaw("p.org_unit_id, u.name AS org_unit_name, count(DISTINCT p.id) AS participants, count(*) AS reviews,
            count(*) FILTER (WHERE r.status NOT IN ('pending','in_progress')) AS submitted")->orderBy('u.name')->get();
        $byRel = (clone $q)->groupBy('r.relationship')->selectRaw("r.relationship, count(*) AS reviews, count(*) FILTER (WHERE r.status NOT IN ('pending','in_progress')) AS submitted")->get();
        $overdue = $c->evaluation_due_on !== null && CarbonImmutable::parse((string) $c->evaluation_due_on)->lt(LocalDate::today());
        $pct = fn ($s, $t): string => (int) $t === 0 ? '0.0' : number_format(100 * (int) $s / (int) $t, 1, '.', '');

        return ['cycle_id' => $id, 'evaluation_due_on' => $c->evaluation_due_on, 'overdue' => $overdue,
            'grace_days' => (int) ($this->parameters->value('desempeno.dias_gracia', $c->legal_entity_id) ?? 0),
            'by_org_unit' => $rows->map(fn (\stdClass $r): array => ['org_unit_id' => $r->org_unit_id, 'org_unit_name' => $r->org_unit_name,
                'participants' => (int) $r->participants, 'reviews' => (int) $r->reviews, 'submitted' => (int) $r->submitted, 'percent' => $pct($r->submitted, $r->reviews)])->all(),
            'by_relationship' => $byRel->map(fn (\stdClass $r): array => ['relationship' => (string) $r->relationship, 'reviews' => (int) $r->reviews,
                'submitted' => (int) $r->submitted, 'percent' => $pct($r->submitted, $r->reviews)])->all(),
            'total' => ['reviews' => (int) $rows->sum('reviews'), 'submitted' => (int) $rows->sum('submitted'), 'percent' => $pct($rows->sum('submitted'), $rows->sum('reviews'))]];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function participants(string $id, ?string $userId, ?string $status = null, ?string $term = null): array
    {
        $this->find($id);
        $q = DB::table('performance_cycle_participants as p')->join('employments as e', 'e.id', '=', 'p.employment_id')
            ->join('people as pe', 'pe.id', '=', 'e.person_id')->where('p.performance_cycle_id', $id);
        if ($userId !== null) {
            $this->access->applyScope($q, $userId, 'performance.cycles.view', 'p.employment_id');
        }
        if ($status !== null) {
            $q->where('p.status', $status);
        }
        if ($term !== null && $term !== '') {
            $q->where(fn ($w) => $w->where('pe.first_names', 'ilike', '%'.$term.'%')->orWhere('pe.paternal_surname', 'ilike', '%'.$term.'%')->orWhere('e.employee_code', 'ilike', '%'.$term.'%'));
        }

        return $q->orderBy('pe.paternal_surname')->limit(2000)->get(['p.*'])->map(fn (\stdClass $p): array => $this->presentParticipant($p))->all();
    }

    /**
     * @return array<string, mixed>
     */
    public function participant(string $participantId): array
    {
        return $this->presentParticipant($this->participantRow($participantId));
    }

    public function participantRow(string $participantId): \stdClass
    {
        $p = preg_match('/^[0-9a-f-]{36}$/i', $participantId) === 1 ? DB::table('performance_cycle_participants')->where('id', $participantId)->first() : null;
        if ($p === null || ! DB::table('performance_cycles')->where('id', $p->performance_cycle_id)->whereNull('deleted_at')->exists()) {
            throw new AyniException('not_found', 404, (string) trans('errors.not_found'));
        }

        return $p;
    }

    /**
     * @return array<string, mixed>
     */
    public function presentParticipant(\stdClass $p): array
    {
        $e = DB::table('employments as e')->join('people as pe', 'pe.id', '=', 'e.person_id')->where('e.id', $p->employment_id)
            ->first(['e.employee_code', 'pe.first_names', 'pe.paternal_surname', 'pe.maternal_surname']);
        $reviews = DB::table('reviews')->where('performance_cycle_participant_id', $p->id)->where('nomination_status', 'approved')->whereNotIn('status', ['cancelled', 'declined'])
            ->selectRaw("count(*) AS total, count(*) FILTER (WHERE status NOT IN ('pending','in_progress')) AS submitted")->first();
        $cycle = DB::table('performance_cycles')->where('id', $p->performance_cycle_id)->first(['name', 'status']);
        $allowed = [];
        if ($cycle !== null && in_array($cycle->status, ['draft', 'in_progress'], true)) {
            $allowed[] = $p->status === 'excluded' ? ($cycle->status === 'draft' ? 'include' : null) : 'exclude';
        }
        if ($cycle !== null && $cycle->status === 'results_published') {
            $allowed[] = 'feedback-meeting';
            $allowed[] = $p->acknowledged_at === null ? 'acknowledge' : null;
        }

        return [
            'id' => (string) $p->id, 'performance_cycle_id' => (string) $p->performance_cycle_id, 'cycle_name' => $cycle?->name,
            'employment_id' => (string) $p->employment_id, 'employee_code' => $e?->employee_code,
            'person_name' => $e === null ? null : trim($e->first_names.' '.$e->paternal_surname.' '.($e->maternal_surname ?? '')),
            'org_unit_id' => $p->org_unit_id, 'org_unit_name' => $p->org_unit_id === null ? null : DB::table('org_units')->where('id', $p->org_unit_id)->value('name'),
            'job_profile_id' => $p->job_profile_id, 'job_profile_name' => $p->job_profile_id === null ? null : DB::table('job_profiles')->where('id', $p->job_profile_id)->value('name'),
            'manager_employment_id' => $p->manager_employment_id, 'manager_name' => $this->access->nameOf($p->manager_employment_id),
            'review_template_id' => $p->review_template_id, 'status' => (string) $p->status, 'is_manual' => (bool) $p->is_manual,
            'exclusion_reason' => $p->exclusion_reason,
            'progress' => ['reviews' => (int) ($reviews->total ?? 0), 'submitted' => (int) ($reviews->submitted ?? 0)],
            'final_score' => $this->dec($p->final_score), 'final_rating_label' => $p->final_rating_label,
            'calibrated_score' => $this->dec($p->calibrated_score), 'calibrated_rating_label' => $p->calibrated_rating_label,
            'results_published_at' => $this->ts($p->results_published_at), 'feedback_held_at' => $this->ts($p->feedback_held_at),
            'acknowledged_at' => $this->ts($p->acknowledged_at), 'acknowledgement_comment' => $p->acknowledgement_comment,
            'report_document_id' => $p->report_document_id, 'allowed_actions' => array_values(array_filter($allowed)),
            'created_at' => $this->ts($p->created_at), 'updated_at' => $this->ts($p->updated_at),
        ];
    }

    public function find(string $id): \stdClass
    {
        $c = preg_match('/^[0-9a-f-]{36}$/i', $id) === 1 ? DB::table('performance_cycles')->where('id', $id)->whereNull('deleted_at')->first() : null;
        if ($c === null) {
            throw new AyniException('not_found', 404, (string) trans('errors.not_found'));
        }

        return $c;
    }

    // ---------------------------------------------------------------- Internos

    /**
     * Lanza la campaña: congela a cada evaluado y crea su red de evaluadores.
     */
    private function launch(\stdClass $c): int
    {
        $errors = [];
        if (! DB::table('review_templates')->where('id', $c->review_template_id)->where('status', 'published')->exists()
            || DB::table('performance_cycle_templates as t')->join('review_templates as r', 'r.id', '=', 't.review_template_id')
                ->where('t.performance_cycle_id', $c->id)->where('r.status', '!=', 'published')->exists()) {
            $errors['review_template_id'] = [(string) trans('performance.cycles.template_not_published')];
        }
        if ($c->evaluation_due_on === null || CarbonImmutable::parse((string) $c->evaluation_due_on)->lt(LocalDate::today())) {
            $errors['evaluation_due_on'] = [(string) trans('performance.cycles.due_required')];
        }
        $participants = DB::table('performance_cycle_participants')->where('performance_cycle_id', $c->id)->where('status', '!=', 'excluded')->pluck('id');
        if ($participants->isEmpty()) {
            $errors['participants'] = [(string) trans('performance.cycles.population_empty')];
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
        $c->cutoff_date = $this->cutoff($c);
        foreach ($participants as $pid) {
            $this->freeze($c, (string) $pid);
            $this->network->build($c, (string) $pid);
        }

        return $participants->count();
    }

    /**
     * RN-DES-01 · Congela puesto, unidad, jefe vigente a la fecha de corte y el formulario de su nivel de puesto.
     */
    private function freeze(\stdClass $c, string $participantId): void
    {
        $p = DB::table('performance_cycle_participants')->where('id', $participantId)->first();
        if ($p === null) {
            return;
        }
        $cutoff = $this->cutoff($c);
        $a = DB::table('employment_assignments')->where('employment_id', $p->employment_id)->whereNull('deleted_at')->where('valid_from', '<=', $cutoff)
            ->where(fn ($q) => $q->whereNull('valid_to')->orWhere('valid_to', '>=', $cutoff))->orderByDesc('valid_from')->first(['job_profile_id', 'org_unit_id']);
        $manager = $this->access->managerAt((string) $p->employment_id, $cutoff)['manager'];
        $level = $a === null ? null : DB::table('job_profiles')->where('id', $a->job_profile_id)->value('job_level_id');
        $template = $level === null ? null : DB::table('performance_cycle_templates')->where('performance_cycle_id', $c->id)->where('job_level_id', $level)->value('review_template_id');
        DB::table('performance_cycle_participants')->where('id', $participantId)->update(['job_profile_id' => $a?->job_profile_id, 'org_unit_id' => $a?->org_unit_id,
            'manager_employment_id' => $manager, 'review_template_id' => $template ?? $c->review_template_id]);
    }

    /**
     * @return array<int, string>
     */
    private function matchingEmployments(\stdClass $c, string $cutoff): array
    {
        $f = $c->population_filters === null ? [] : (array) json_decode((string) $c->population_filters, true);
        $q = DB::table('employments as e')
            ->join('employment_assignments as a', function ($j) use ($cutoff): void {
                $j->on('a.employment_id', '=', 'e.id')->whereNull('a.deleted_at')->where('a.valid_from', '<=', $cutoff)
                    ->where(fn ($w) => $w->whereNull('a.valid_to')->orWhere('a.valid_to', '>=', $cutoff));
            })
            ->leftJoin('job_profiles as jp', 'jp.id', '=', 'a.job_profile_id')
            ->whereNull('e.deleted_at')->whereIn('e.status', ['active', 'suspended', 'terminating'])->where('e.hire_date', '<=', $cutoff);
        if ($c->legal_entity_id !== null) {
            $q->where('e.legal_entity_id', $c->legal_entity_id);
        }
        if ($c->min_tenure_days !== null) {
            $q->where('e.hire_date', '<=', CarbonImmutable::parse($cutoff)->subDays((int) $c->min_tenure_days)->toDateString());
        }
        if (is_array($f['org_unit_ids'] ?? null) && $f['org_unit_ids'] !== []) {
            // La unidad incluye sus unidades hijas.
            $units = DB::select('WITH RECURSIVE t AS (SELECT id FROM org_units WHERE id = ANY(?::uuid[]) UNION SELECT o.id FROM org_units o JOIN t ON o.parent_id = t.id) SELECT id FROM t',
                ['{'.implode(',', array_map('strval', $f['org_unit_ids'])).'}']);
            $q->whereIn('a.org_unit_id', array_map(fn (\stdClass $r): string => (string) $r->id, $units));
        }
        foreach (['site_ids' => 'a.site_id', 'job_profile_ids' => 'a.job_profile_id', 'job_level_ids' => 'jp.job_level_id'] as $k => $col) {
            if (is_array($f[$k] ?? null) && $f[$k] !== []) {
                $q->whereIn($col, array_map('strval', $f[$k]));
            }
        }

        return $q->distinct()->pluck('e.id')->map(fn ($v): string => (string) $v)->all();
    }

    /**
     * RN-DES-08 · Se pasa a calibración cuando todo está enviado o vencido el plazo con sus días de gracia.
     */
    private function assertEvaluationFinished(\stdClass $c): void
    {
        $pending = DB::table('reviews as r')->join('performance_cycle_participants as p', 'p.id', '=', 'r.performance_cycle_participant_id')
            ->where('p.performance_cycle_id', $c->id)->where('p.status', '!=', 'excluded')->where('r.nomination_status', 'approved')
            ->whereIn('r.status', ['pending', 'in_progress'])->count();
        if ($pending === 0) {
            return;
        }
        $grace = (int) ($this->parameters->value('desempeno.dias_gracia', $c->legal_entity_id) ?? 0);
        $limit = $c->evaluation_due_on === null ? null : CarbonImmutable::parse((string) $c->evaluation_due_on)->addDays($grace);
        if ($limit === null || ! $limit->lt(LocalDate::today())) {
            throw new AyniException('evaluation_in_progress', 409, (string) trans('performance.cycles.evaluation_in_progress', ['pending' => $pending, 'date' => $limit?->toDateString() ?? '—']));
        }
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function validated(array $input, ?\stdClass $current): array
    {
        $data = array_intersect_key($input, array_flip(self::EDITABLE));
        $merged = array_merge($current === null ? [] : (array) $current, $data);
        $errors = [];
        if (trim((string) ($merged['name'] ?? '')) === '') {
            $errors['name'] = [(string) trans('validation.required', ['attribute' => 'name'])];
        }
        if (! in_array($merged['kind'] ?? null, ['d90', 'd180', 'd270', 'd360'], true)) {
            $errors['kind'] = [(string) trans('validation.in', ['attribute' => 'kind'])];
        }
        foreach (['period_start', 'period_end', 'cutoff_date', 'evaluation_due_on', 'feedback_due_on'] as $k) {
            $v = $merged[$k] ?? null;
            if ($v !== null && $v !== '' && (! is_string($v) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) !== 1)) {
                $errors[$k] = [(string) trans('validation.date', ['attribute' => $k])];
            }
        }
        if (! isset($errors['period_start'], $errors['period_end']) && (($merged['period_start'] ?? null) === null || ($merged['period_end'] ?? null) === null
            || (string) $merged['period_start'] > (string) $merged['period_end'])) {
            $errors['period_end'] = [(string) trans('performance.cycles.period_invalid')];
        }
        $template = $merged['review_template_id'] ?? null;
        if (array_key_exists('review_template_id', $data) || $current === null) {
            if (! is_string($template) || ! DB::table('review_templates')->where('id', $template)->whereNull('deleted_at')->where('status', 'published')->exists()) {
                $errors['review_template_id'] = [(string) trans('performance.cycles.template_not_published')];
            }
        }
        $entity = $merged['legal_entity_id'] ?? null;
        if ($entity !== null && (! is_string($entity) || ! DB::table('legal_entities')->where('id', $entity)->whereNull('deleted_at')->exists())) {
            $errors['legal_entity_id'] = [(string) trans('validation.exists', ['attribute' => 'legal_entity_id'])];
        }
        // OKR-5 · Ciclo de objetivos cuyo cumplimiento alimenta la sección de objetivos del formulario.
        $goalCycle = $merged['goal_cycle_id'] ?? null;
        if ($goalCycle !== null && (! is_string($goalCycle) || preg_match('/^[0-9a-f-]{36}$/i', $goalCycle) !== 1
            || ! DB::table('goal_cycles')->where('id', $goalCycle)->whereNull('deleted_at')->exists())) {
            $errors['goal_cycle_id'] = [(string) trans('validation.exists', ['attribute' => 'goal_cycle_id'])];
        }
        $sum = 0.0;
        $any = false;
        foreach (self::WEIGHT_FIELDS as $k) {
            $v = $merged[$k] ?? null;
            if ($v === null || $v === '') {
                continue;
            }
            if (! is_numeric($v) || (float) $v < 0 || (float) $v > 100) {
                $errors[$k] = [(string) trans('performance.forms.weight_invalid')];

                continue;
            }
            if ($k !== 'goals_weight') {
                $sum += (float) $v;
                $any = true;
            }
        }
        if ($any && abs($sum - 100) > 0.001) {
            $errors['manager_weight'] = [(string) trans('performance.cycles.weights_sum')];
        }
        $min = $merged['min_anonymous_responses'] ?? null;
        if ($min !== null && (! is_numeric($min) || (int) $min < 1 || (int) $min > 20)) {
            $errors['min_anonymous_responses'] = [(string) trans('validation.between.numeric', ['attribute' => 'min_anonymous_responses', 'min' => 1, 'max' => 20])];
        }
        $filters = $merged['population_filters'] ?? null;
        if (is_string($filters)) {
            $filters = json_decode($filters, true);
            $data['population_filters'] ??= null;
        }
        if ($filters !== null && ! is_array($filters)) {
            $errors['population_filters'] = [(string) trans('performance.cycles.filters_invalid')];
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
        if (array_key_exists('name', $data)) {
            $data['name'] = trim((string) $data['name']);
        }

        return $data;
    }

    /**
     * @return array<int, array{job_level_id: string, review_template_id: string}>
     */
    private function levelTemplates(mixed $rows): array
    {
        if ($rows === null) {
            return [];
        }
        if (! is_array($rows)) {
            throw ValidationException::withMessages(['level_templates' => [(string) trans('performance.cycles.level_templates_invalid')]]);
        }
        $out = [];
        foreach (array_values($rows) as $i => $r) {
            $level = is_array($r) ? ($r['job_level_id'] ?? null) : null;
            $template = is_array($r) ? ($r['review_template_id'] ?? null) : null;
            if (! is_string($level) || ! DB::table('job_levels')->where('id', $level)->whereNull('deleted_at')->exists()
                || ! is_string($template) || ! DB::table('review_templates')->where('id', $template)->where('status', 'published')->whereNull('deleted_at')->exists()
                || isset($out[$level])) {
                throw ValidationException::withMessages(["level_templates.{$i}" => [(string) trans('performance.cycles.level_templates_invalid')]]);
            }
            $out[$level] = ['job_level_id' => $level, 'review_template_id' => $template];
        }

        return array_values($out);
    }

    /**
     * @param  array<int, array{job_level_id: string, review_template_id: string}>  $rows
     */
    private function saveLevelTemplates(string $cycleId, array $rows): void
    {
        DB::table('performance_cycle_templates')->where('performance_cycle_id', $cycleId)->delete();
        foreach ($rows as $r) {
            DB::table('performance_cycle_templates')->insert(['tenant_id' => TenancyScope::requireTenant(), 'performance_cycle_id' => $cycleId] + $r);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function encode(array $data): array
    {
        if (array_key_exists('population_filters', $data)) {
            $data['population_filters'] = $data['population_filters'] === null ? null : json_encode($data['population_filters']);
        }
        foreach (['cutoff_date', 'evaluation_due_on', 'feedback_due_on', 'legal_entity_id', 'min_tenure_days', 'description'] as $k) {
            if (array_key_exists($k, $data) && $data[$k] === '') {
                $data[$k] = null;
            }
        }
        foreach (self::WEIGHT_FIELDS as $k) {
            if (array_key_exists($k, $data) && ($data[$k] === '' || $data[$k] === null)) {
                $data[$k] = null;
            } elseif (array_key_exists($k, $data)) {
                $data[$k] = (string) $data[$k];
            }
        }
        if (array_key_exists('anonymous_peers', $data)) {
            $data['anonymous_peers'] = (bool) $data['anonymous_peers'];
        }

        return $data;
    }

    private function cutoff(\stdClass $c): string
    {
        return (string) ($c->cutoff_date ?? $c->period_end);
    }

    private function dec(mixed $v): ?string
    {
        return $v === null ? null : (string) $v;
    }

    private function ts(mixed $v): ?string
    {
        return $v === null ? null : CarbonImmutable::parse((string) $v)->toIso8601String();
    }
}
