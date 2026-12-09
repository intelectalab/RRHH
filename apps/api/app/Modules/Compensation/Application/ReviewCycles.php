<?php

namespace App\Modules\Compensation\Application;

use App\Modules\Compensation\Domain\ProposalStateMachine;
use App\Modules\Compensation\Domain\ReviewCycleStateMachine;
use App\Modules\CoreHR\Application\CompensationService;
use App\Modules\CoreHR\Infrastructure\Models\Employment;
use App\Shared\Audit\AuditLogger;
use App\Shared\Exceptions\AyniException;
use App\Shared\Money\CurrencyConverter;
use App\Shared\Money\Money;
use App\Shared\Outbox\Contracts\OutboxWriter;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Settings\ParameterResolver;
use App\Shared\Tenancy\TenancyScope;
use App\Shared\Vigencia\EffectiveDated;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * COM-4 · COM-5 · COM-6 · Campañas de revisión salarial (ME-29) con presupuesto por unidad y cuatro niveles:
 * el jefe propone → RRHH revisa → finanzas aprueba → dirección aprueba → RRHH o planilla aplica.
 *
 * - Al lanzar se congela la población: una propuesta por colaborador con su sueldo vigente, banda, posición,
 *   último desempeño publicado y el lineamiento de referencia (RN-COM-11: la sugerencia no decide).
 * - Nadie propone ni aprueba su propio sueldo, ni el de su jefe (RN-COM-06).
 * - Una propuesta que excede el presupuesto de su unidad se marca y exige justificación, o se bloquea según
 *   compensaciones.exceso_presupuesto (RN-COM-02); fuera de banda exige justificación y, según
 *   compensaciones.fuera_de_banda_nivel_adicional, la confirmación expresa de dirección (RN-COM-03).
 * - Aplicar crea un registro de compensación con vigencia por aumento aprobado, con la campaña como motivo (RN-COM-01);
 *   la campaña aplicada ya no cambia (RN-COM-05). Ningún sueldo cambia sin la aprobación final de una persona.
 */
final class ReviewCycles
{
    public const OPEN_PROPOSAL = ['draft', 'submitted', 'hr_approved', 'finance_approved', 'approved'];

    public function __construct(
        private readonly ReviewCycleStateMachine $cycles,
        private readonly ProposalStateMachine $proposals,
        private readonly BandResolver $bands,
        private readonly CurrencyConverter $fx,
        private readonly ParameterResolver $parameters,
        private readonly CompensationService $compensation,
        private readonly CompensationAccess $access,
        private readonly AuditLogger $audit,
        private readonly OutboxWriter $outbox,
    ) {}

    // ------------------------------------------------------------------ Campaña

    public function find(string $id, bool $lock = false): \stdClass
    {
        $q = DB::table('compensation_review_cycles')->where('id', $id)->whereNull('deleted_at');
        $row = ($lock ? $q->lockForUpdate() : $q)->first();
        if ($row === null) {
            throw new AyniException('not_found', 404, (string) trans('compensation.cycles.not_found'));
        }

        return $row;
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function create(array $input, string $userId): \stdClass
    {
        $entity = DB::table('legal_entities')->where('id', $input['legal_entity_id'])->first(['id', 'currency']);
        if ($entity === null) {
            throw ValidationException::withMessages(['legal_entity_id' => [(string) trans('compensation.invalid_reference')]]);
        }
        $currency = strtoupper((string) ($input['budget']['currency'] ?? $entity->currency ?? 'PEN'));
        $id = (string) DB::table('compensation_review_cycles')->insertGetId([
            'tenant_id' => TenancyScope::requireTenant(),
            'name' => (string) $input['name'],
            'fiscal_year' => (int) $input['fiscal_year'],
            'legal_entity_id' => $entity->id,
            'effective_on' => (string) $input['effective_on'],
            'proposals_due_on' => $input['proposals_due_on'] ?? null,
            'budget_amount' => isset($input['budget']) ? (string) BigDecimal::of((string) $input['budget']['amount'])->toScale(2, RoundingMode::HALF_UP) : null,
            'budget_pct' => $input['budget_pct'] ?? null,
            'currency' => $currency,
            'guidelines' => isset($input['guidelines']) ? json_encode($this->guidelines($input['guidelines'])) : null,
            'population_filters' => isset($input['population_filters']) ? json_encode($input['population_filters']) : null,
            'status' => 'draft',
            'created_by_user_id' => $userId,
        ]);
        $cycle = $this->find($id);
        $this->audit->record('compensation_cycle.created', 'compensation_review_cycle', $id, null, ['name' => $cycle->name, 'effective_on' => $cycle->effective_on]);

        return $cycle;
    }

    /**
     * Solo en borrador (antes de lanzar se ajusta todo; después, las etapas no se reescriben).
     *
     * @param  array<string, mixed>  $input
     */
    public function update(\stdClass $cycle, array $input): \stdClass
    {
        if ($cycle->status !== 'draft') {
            throw new AyniException('invalid_transition', 409, (string) trans('compensation.cycles.not_editable'), [], ['status' => $cycle->status]);
        }
        $set = [];
        foreach (['name', 'fiscal_year', 'effective_on', 'proposals_due_on', 'budget_pct'] as $f) {
            if (array_key_exists($f, $input)) {
                $set[$f] = $input[$f];
            }
        }
        if (array_key_exists('budget', $input)) {
            $set['budget_amount'] = $input['budget'] === null ? null : (string) BigDecimal::of((string) $input['budget']['amount'])->toScale(2, RoundingMode::HALF_UP);
        }
        if (array_key_exists('guidelines', $input)) {
            $set['guidelines'] = $input['guidelines'] === null ? null : json_encode($this->guidelines($input['guidelines']));
        }
        if (array_key_exists('population_filters', $input)) {
            $set['population_filters'] = $input['population_filters'] === null ? null : json_encode($input['population_filters']);
        }
        if ($set !== []) {
            DB::table('compensation_review_cycles')->where('id', $cycle->id)->update($set + ['updated_at' => now()]);
            $this->audit->record('compensation_cycle.updated', 'compensation_review_cycle', (string) $cycle->id, null, ['fields' => array_keys($set)]);
        }

        return $this->find((string) $cycle->id);
    }

    /**
     * COM-5 · Presupuesto por unidad (antes de lanzar o mientras los jefes proponen).
     *
     * @param  list<array<string, mixed>>  $lines
     */
    public function setBudgets(\stdClass $cycle, array $lines): void
    {
        if (! in_array($cycle->status, ['draft', 'open'], true)) {
            throw new AyniException('invalid_transition', 409, (string) trans('compensation.cycles.budget_locked'), [], ['status' => $cycle->status]);
        }
        DB::transaction(function () use ($cycle, $lines): void {
            $units = [];
            foreach ($lines as $i => $l) {
                if (! DB::table('org_units')->where('id', $l['org_unit_id'])->exists()) {
                    throw ValidationException::withMessages(["budgets.{$i}.org_unit_id" => [(string) trans('compensation.invalid_reference')]]);
                }
                if (isset($l['budget']['currency']) && strtoupper((string) $l['budget']['currency']) !== $cycle->currency) {
                    throw ValidationException::withMessages(["budgets.{$i}.budget.currency" => [(string) trans('compensation.cycles.budget_currency')]]);
                }
                $units[] = (string) $l['org_unit_id'];
                DB::table('compensation_review_budgets')->upsert([[
                    'tenant_id' => TenancyScope::requireTenant(),
                    'compensation_review_cycle_id' => $cycle->id,
                    'org_unit_id' => $l['org_unit_id'],
                    'manager_user_id' => $l['manager_user_id'] ?? null,
                    'budget_amount' => (string) BigDecimal::of((string) $l['budget']['amount'])->toScale(2, RoundingMode::HALF_UP),
                    'currency' => $cycle->currency,
                ]], ['tenant_id', 'compensation_review_cycle_id', 'org_unit_id'], ['manager_user_id', 'budget_amount', 'currency']);
            }
            if ($cycle->status === 'draft') {
                DB::table('compensation_review_budgets')->where('compensation_review_cycle_id', $cycle->id)->whereNotIn('org_unit_id', $units)->delete();
            }
            $this->audit->record('compensation_cycle.budgets_set', 'compensation_review_cycle', (string) $cycle->id, null, ['units' => count($units)]);
        });
    }

    /**
     * COM-5 · Asignado, propuesto (incrementos de las propuestas vigentes) y disponible por unidad y total.
     *
     * @return array<string, mixed>
     */
    public function budgetStatus(\stdClass $cycle): array
    {
        $budgets = DB::table('compensation_review_budgets as b')->leftJoin('org_units as u', 'u.id', '=', 'b.org_unit_id')
            ->where('b.compensation_review_cycle_id', $cycle->id)->get(['b.org_unit_id', 'u.name', 'b.budget_amount', 'b.manager_user_id'])->keyBy('org_unit_id');
        $used = [];
        $exceeding = [];
        foreach (DB::table('compensation_review_proposals')->where('compensation_review_cycle_id', $cycle->id)->whereIn('status', self::OPEN_PROPOSAL)->get() as $p) {
            $unit = (string) $p->org_unit_id;
            $used[$unit] = ($used[$unit] ?? BigDecimal::zero())->plus($this->delta($p, $cycle));
            if ($p->exceeds_budget) {
                $exceeding[$unit] = ($exceeding[$unit] ?? 0) + 1;
            }
        }
        $lines = [];
        $tb = BigDecimal::zero();
        $tu = BigDecimal::zero();
        foreach (array_unique(array_merge($budgets->keys()->map(fn ($k): string => (string) $k)->all(), array_keys($used))) as $unit) {
            $b = $budgets->get($unit);
            $assigned = $b === null ? null : BigDecimal::of((string) $b->budget_amount);
            $u = $used[$unit] ?? BigDecimal::zero();
            $tb = $assigned === null ? $tb : $tb->plus($assigned);
            $tu = $tu->plus($u);
            $lines[] = [
                'org_unit_id' => $unit,
                'org_unit_name' => $b->name ?? DB::table('org_units')->where('id', $unit)->value('name'),
                'manager_user_id' => $b->manager_user_id ?? null,
                'budget' => $assigned === null ? null : self::money((string) $assigned, (string) $cycle->currency),
                'proposed' => self::money((string) $u, (string) $cycle->currency),
                'available' => $assigned === null ? null : self::money((string) $assigned->minus($u), (string) $cycle->currency),
                'exceeded' => $assigned !== null && $u->isGreaterThan($assigned),
                'proposals_over_budget' => $exceeding[$unit] ?? 0,
            ];
        }
        usort($lines, fn (array $a, array $b): int => strcmp((string) $a['org_unit_name'], (string) $b['org_unit_name']));
        $global = $cycle->budget_amount === null ? $tb : BigDecimal::of((string) $cycle->budget_amount);

        return [
            'cycle_id' => $cycle->id,
            'units' => $lines,
            'total' => [
                'budget' => self::money((string) $global, (string) $cycle->currency),
                'proposed' => self::money((string) $tu, (string) $cycle->currency),
                'available' => self::money((string) $global->minus($tu), (string) $cycle->currency),
                'exceeded' => $tu->isGreaterThan($global),
            ],
        ];
    }

    // ------------------------------------------------------------------ Transiciones de la campaña

    public function launch(\stdClass $cycle, string $userId): \stdClass
    {
        return DB::transaction(function () use ($cycle, $userId): \stdClass {
            $cycle = $this->find((string) $cycle->id, true);
            $next = $this->cycles->getNextState((string) $cycle->status, ReviewCycleStateMachine::LAUNCH);
            $hasBudget = $cycle->budget_amount !== null || DB::table('compensation_review_budgets')->where('compensation_review_cycle_id', $cycle->id)->exists();
            if (! $hasBudget) {
                throw new AyniException('business_rule_violated', 422, (string) trans('compensation.cycles.budget_required'), [], ['rule' => 'budget_required']);
            }
            $population = $this->population($cycle);
            if ($population === []) {
                throw new AyniException('business_rule_violated', 422, (string) trans('compensation.cycles.empty_population'), [], ['rule' => 'empty_population']);
            }
            $date = substr((string) $cycle->effective_on, 0, 10);
            $guidelines = json_decode((string) ($cycle->guidelines ?? '[]'), true) ?: [];
            $count = 0;
            foreach ($population as $e) {
                $comp = $this->bands->compensationAt((string) $e->id, now()->toDateString()) ?? $this->bands->compensationAt((string) $e->id, $date);
                if ($comp === null) {
                    continue;
                }
                $assignment = $this->bands->assignmentAt((string) $e->id, now()->toDateString());
                $manager = $assignment?->manager_employment_id === null ? null
                    : DB::table('users as u')->join('employments as m', 'm.person_id', '=', 'u.person_id')->where('m.id', $assignment->manager_employment_id)->value('u.id');
                $found = $this->bands->forEmployment((string) $e->id, $date);
                $placed = $found === null ? null : $this->placeMonthly($found['band'], (string) $comp->base_salary, (string) $comp->salary_basis, (string) $comp->currency, $date, (string) $e->legal_entity_id);
                $score = DB::table('performance_cycle_participants')->where('employment_id', $e->id)->whereNotNull('results_published_at')
                    ->orderByDesc('results_published_at')->selectRaw('coalesce(calibrated_score, final_score) as score')->value('score');
                DB::table('compensation_review_proposals')->insert([
                    'tenant_id' => TenancyScope::requireTenant(),
                    'compensation_review_cycle_id' => $cycle->id,
                    'employment_id' => $e->id,
                    'proposed_by_user_id' => $manager ?? $userId,
                    'manager_user_id' => $manager,
                    'org_unit_id' => $assignment?->org_unit_id,
                    'current_salary' => (string) $comp->base_salary,
                    'proposed_salary' => (string) $comp->base_salary,
                    'increase_pct' => '0',
                    'currency' => (string) $comp->currency,
                    'reason' => 'merit',
                    'salary_band_id' => $found['band']->id ?? null,
                    'band_position' => $placed['band_position'] ?? ($found === null ? 'no_band' : null),
                    'band_position_pct' => $placed['penetration_pct'] ?? null,
                    'compa_ratio' => $placed['compa_ratio'] ?? null,
                    'performance_score' => $score === null ? null : (string) $score,
                    'guideline_pct' => $this->suggest($guidelines, $score === null ? null : (string) $score, $placed['band_position'] ?? null),
                    'status' => 'draft',
                ]);
                $count++;
            }
            if ($count === 0) {
                throw new AyniException('business_rule_violated', 422, (string) trans('compensation.cycles.empty_population'), [], ['rule' => 'empty_population']);
            }
            $this->moveCycle($cycle, $next, ReviewCycleStateMachine::LAUNCH, $userId, null, ['launched_at' => now()]);
            $this->outbox->record(DomainEventTypes::COMPENSATION_CYCLE_LAUNCHED, 'compensation_review_cycle', (string) $cycle->id, ['cycle_id' => (string) $cycle->id, 'participants' => $count]);

            return $this->find((string) $cycle->id);
        });
    }

    public function closeProposals(\stdClass $cycle, string $userId): \stdClass
    {
        return DB::transaction(function () use ($cycle, $userId): \stdClass {
            $cycle = $this->find((string) $cycle->id, true);
            $next = $this->cycles->getNextState((string) $cycle->status, ReviewCycleStateMachine::CLOSE_PROPOSALS);
            $pending = DB::table('compensation_review_proposals')->where('compensation_review_cycle_id', $cycle->id)->where('status', 'draft');
            $due = $cycle->proposals_due_on !== null && substr((string) $cycle->proposals_due_on, 0, 10) < now()->toDateString();
            if (! $due && (clone $pending)->whereColumn('proposed_salary', '<>', 'current_salary')->exists()) {
                throw new AyniException('business_rule_violated', 422, (string) trans('compensation.cycles.proposals_pending'), [], ['rule' => 'proposals_pending', 'pending' => (clone $pending)->whereColumn('proposed_salary', '<>', 'current_salary')->count()]);
            }
            // Las propuestas que no se enviaron quedan sin aumento (no hay propuesta que revisar).
            foreach ((clone $pending)->get(['id']) as $p) {
                $this->decideProposal((string) $p->id, 'rejected', $userId, 'proposals', 'not_submitted', (string) trans('compensation.proposals.not_submitted'));
            }
            $this->moveCycle($cycle, $next, ReviewCycleStateMachine::CLOSE_PROPOSALS, $userId, null, ['proposals_closed_at' => now()]);
            $this->outbox->record(DomainEventTypes::COMPENSATION_CYCLE_PROPOSALS_SUBMITTED, 'compensation_review_cycle', (string) $cycle->id, ['cycle_id' => (string) $cycle->id]);

            return $this->find((string) $cycle->id);
        });
    }

    public function sendToFinance(\stdClass $cycle, string $userId, ?string $comment): \stdClass
    {
        return DB::transaction(function () use ($cycle, $userId, $comment): \stdClass {
            $cycle = $this->find((string) $cycle->id, true);
            $next = $this->cycles->getNextState((string) $cycle->status, ReviewCycleStateMachine::SEND_TO_FINANCE);
            $q = DB::table('compensation_review_proposals')->where('compensation_review_cycle_id', $cycle->id);
            if ((clone $q)->where('status', 'submitted')->exists()) {
                throw new AyniException('business_rule_violated', 422, (string) trans('compensation.cycles.undecided'), [], ['rule' => 'undecided_proposals', 'pending' => (clone $q)->where('status', 'submitted')->count()]);
            }
            // Fuera de banda: cada propuesta se justifica. Sobre presupuesto: el exceso es de la unidad, basta una justificación
            // entre sus propuestas excedidas (la que llevó a la unidad por encima del presupuesto la exige al enviarse).
            $blank = fn ($w) => $w->whereNull('justification')->orWhere('justification', '');
            $unjustified = (clone $q)->where('status', 'hr_approved')->where('out_of_band', true)->where($blank)->count();
            $overUnits = (clone $q)->where('status', 'hr_approved')->where('exceeds_budget', true)
                ->groupBy('org_unit_id')->havingRaw("bool_and(justification IS NULL OR justification = '')")->pluck('org_unit_id');
            $unjustified += $overUnits->count();
            if ($unjustified > 0) {
                throw new AyniException('business_rule_violated', 422, (string) trans('compensation.cycles.exceptions_unjustified'), [], ['rule' => 'exceptions_unjustified', 'count' => $unjustified]);
            }
            $this->moveCycle($cycle, $next, ReviewCycleStateMachine::SEND_TO_FINANCE, $userId, $comment);

            return $this->find((string) $cycle->id);
        });
    }

    /**
     * Aprueba la etapa en curso: finanzas (→ dirección) o dirección (→ aprobada).
     */
    public function approve(\stdClass $cycle, string $userId, ?string $comment, bool $confirmOutOfBand): \stdClass
    {
        return DB::transaction(function () use ($cycle, $userId, $comment, $confirmOutOfBand): \stdClass {
            $cycle = $this->find((string) $cycle->id, true);
            $stage = (string) $cycle->status;
            $next = $this->cycles->getNextState($stage, ReviewCycleStateMachine::APPROVE);
            $this->guardOwnSalary($cycle, $userId);
            $history = json_decode((string) ($cycle->stage_history ?? '[]'), true) ?: [];
            if ($stage === 'executive_review') {
                $financeBy = null;
                foreach ($history as $h) {
                    if (is_array($h) && ($h['action'] ?? null) === ReviewCycleStateMachine::APPROVE && ($h['from'] ?? null) === 'finance_review') {
                        $financeBy = $h['user_id'] ?? null;
                    }
                }
                if ($financeBy === $userId) {
                    throw new AyniException('business_rule_violated', 422, (string) trans('compensation.cycles.same_approver'), [], ['rule' => 'same_approver']);
                }
                $outOfBand = DB::table('compensation_review_proposals')->where('compensation_review_cycle_id', $cycle->id)
                    ->where('status', 'finance_approved')->where('out_of_band', true)->count();
                if ($outOfBand > 0 && $this->parameters->value('compensaciones.fuera_de_banda_nivel_adicional', $cycle->legal_entity_id) !== false && ! $confirmOutOfBand) {
                    throw new AyniException('business_rule_violated', 422, (string) trans('compensation.cycles.confirm_out_of_band'), [], ['rule' => 'confirm_out_of_band', 'count' => $outOfBand]);
                }
            }
            [$from, $action] = $stage === 'finance_review' ? ['hr_approved', ProposalStateMachine::FINANCE_APPROVE] : ['finance_approved', ProposalStateMachine::EXECUTIVE_APPROVE];
            foreach (DB::table('compensation_review_proposals')->where('compensation_review_cycle_id', $cycle->id)->where('status', $from)->get(['id', 'status']) as $p) {
                $to = $this->proposals->getNextState((string) $p->status, $action);
                $this->decideProposal((string) $p->id, $to, $userId, $stage, 'approve', $comment);
            }
            $this->moveCycle($cycle, $next, ReviewCycleStateMachine::APPROVE, $userId, $comment, [], ['out_of_band_confirmed' => $confirmOutOfBand]);
            if ($next === 'approved') {
                $this->outbox->record(DomainEventTypes::COMPENSATION_CYCLE_APPROVED, 'compensation_review_cycle', (string) $cycle->id, ['cycle_id' => (string) $cycle->id]);
            }

            return $this->find((string) $cycle->id);
        });
    }

    public function returnToProposals(\stdClass $cycle, string $userId, string $reason): \stdClass
    {
        return DB::transaction(function () use ($cycle, $userId, $reason): \stdClass {
            $cycle = $this->find((string) $cycle->id, true);
            $stage = (string) $cycle->status;
            $next = $this->cycles->getNextState($stage, ReviewCycleStateMachine::RETURN);
            foreach (DB::table('compensation_review_proposals')->where('compensation_review_cycle_id', $cycle->id)
                ->whereIn('status', ['submitted', 'hr_approved', 'finance_approved'])->get(['id', 'status']) as $p) {
                $this->decideProposal((string) $p->id, $this->proposals->getNextState((string) $p->status, ProposalStateMachine::REOPEN), $userId, $stage, 'return', $reason);
            }
            $this->moveCycle($cycle, $next, ReviewCycleStateMachine::RETURN, $userId, $reason);

            return $this->find((string) $cycle->id);
        });
    }

    /**
     * COM-6 · Aplica los aumentos aprobados como registros de compensación con vigencia desde effective_on.
     */
    public function apply(\stdClass $cycle, string $userId): \stdClass
    {
        return DB::transaction(function () use ($cycle, $userId): \stdClass {
            $cycle = $this->find((string) $cycle->id, true);
            $next = $this->cycles->getNextState((string) $cycle->status, ReviewCycleStateMachine::APPLY);
            $date = substr((string) $cycle->effective_on, 0, 10);
            $closed = DB::table('payroll_periods as p')->join('payroll_groups as g', 'g.id', '=', 'p.payroll_group_id')
                ->where('g.legal_entity_id', $cycle->legal_entity_id)->where('p.kind', 'regular')
                ->where('p.starts_on', '<=', $date)->where('p.ends_on', '>=', $date)
                ->whereIn('p.status', ['closed', 'paid', 'accounted'])->exists();
            if ($closed) {
                throw new AyniException('business_rule_violated', 422, (string) trans('compensation.cycles.period_closed'), [], ['rule' => 'payroll_period_closed', 'effective_on' => $date]);
            }
            $applied = 0;
            foreach (DB::table('compensation_review_proposals')->where('compensation_review_cycle_id', $cycle->id)->where('status', 'approved')->get() as $p) {
                $next = $this->proposals->getNextState((string) $p->status, ProposalStateMachine::APPLY);
                if (BigDecimal::of((string) $p->proposed_salary)->isEqualTo((string) $p->current_salary)) {
                    continue;
                }
                $employment = Employment::query()->whereKey($p->employment_id)->firstOrFail();
                $compensationId = $this->compensation->applyReviewIncrease($employment, (string) $p->proposed_salary, (string) $p->currency, $date, (string) $p->id, $userId);
                DB::table('compensation_review_proposals')->where('id', $p->id)->update([
                    'status' => $next, 'applied_compensation_id' => $compensationId, 'applied_at' => now(), 'updated_at' => now(),
                ]);
                $this->event((string) $p->id, 'apply', 'apply', $userId, null);
                $applied++;
            }
            $this->moveCycle($cycle, 'applied', ReviewCycleStateMachine::APPLY, $userId, null, ['applied_at' => now()]);
            $this->outbox->record(DomainEventTypes::COMPENSATION_CYCLE_APPLIED, 'compensation_review_cycle', (string) $cycle->id, ['cycle_id' => (string) $cycle->id, 'applied' => $applied]);

            return $this->find((string) $cycle->id);
        });
    }

    public function cancel(\stdClass $cycle, string $userId, string $reason): \stdClass
    {
        return DB::transaction(function () use ($cycle, $userId, $reason): \stdClass {
            $cycle = $this->find((string) $cycle->id, true);
            $next = $this->cycles->getNextState((string) $cycle->status, ReviewCycleStateMachine::CANCEL);
            $this->moveCycle($cycle, $next, ReviewCycleStateMachine::CANCEL, $userId, $reason, ['cancelled_at' => now(), 'cancellation_reason' => $reason]);
            $this->outbox->record(DomainEventTypes::COMPENSATION_CYCLE_CANCELLED, 'compensation_review_cycle', (string) $cycle->id, ['cycle_id' => (string) $cycle->id, 'reason' => $reason]);

            return $this->find((string) $cycle->id);
        });
    }

    // ------------------------------------------------------------------ Propuestas

    public function findProposal(string $id): \stdClass
    {
        $p = DB::table('compensation_review_proposals')->where('id', $id)->first();
        if ($p === null) {
            throw new AyniException('not_found', 404, (string) trans('compensation.proposals.not_found'));
        }

        return $p;
    }

    /**
     * El jefe (o RRHH) ajusta el monto propuesto, el motivo y la justificación.
     *
     * @param  array<string, mixed>  $input
     */
    public function updateProposal(\stdClass $p, array $input, string $userId): \stdClass
    {
        return DB::transaction(function () use ($p, $input, $userId): \stdClass {
            $cycle = $this->find((string) $p->compensation_review_cycle_id, true);
            $p = DB::table('compensation_review_proposals')->where('id', $p->id)->lockForUpdate()->first() ?? $p;
            $hrStage = $cycle->status === 'hr_review' && in_array($p->status, ['submitted', 'hr_approved'], true)
                && $this->access->organizationWide($userId, 'compensation.proposals.approve');
            if (! (($cycle->status === 'open' && $p->status === 'draft') || $hrStage)) {
                throw new AyniException('invalid_transition', 409, (string) trans('compensation.proposals.not_editable'), [], ['status' => $p->status, 'cycle_status' => $cycle->status]);
            }
            $this->guardProposer($p, $userId);
            $current = BigDecimal::of((string) $p->current_salary);
            if (isset($input['proposed'])) {
                if (strtoupper((string) $input['proposed']['currency']) !== $p->currency) {
                    throw ValidationException::withMessages(['proposed.currency' => [(string) trans('compensation.proposals.currency')]]);
                }
                $proposed = BigDecimal::of((string) $input['proposed']['amount'])->toScale(2, RoundingMode::HALF_UP);
            } elseif (isset($input['increase_pct'])) {
                $proposed = $current->multipliedBy(BigDecimal::of((string) $input['increase_pct'])->plus(100))->dividedBy(100, 2, RoundingMode::HALF_UP);
            } else {
                $proposed = BigDecimal::of((string) $p->proposed_salary);
            }
            if ($proposed->isLessThan($current)) {
                throw ValidationException::withMessages(['proposed.amount' => [(string) trans('compensation.proposals.below_current')]]);
            }
            $set = [
                'proposed_salary' => (string) $proposed,
                'increase_pct' => $current->isZero() ? null : (string) $proposed->minus($current)->multipliedBy(100)->dividedBy($current, 3, RoundingMode::HALF_UP),
                'proposed_by_user_id' => $userId,
                'updated_at' => now(),
            ];
            foreach (['reason', 'justification'] as $f) {
                if (array_key_exists($f, $input)) {
                    $set[$f] = $input[$f];
                }
            }
            $date = substr((string) $cycle->effective_on, 0, 10);
            if ($p->salary_band_id !== null && ($band = $this->bands->versionAt((string) $p->salary_band_id, $date)) !== null) {
                $placed = $this->placeMonthly($band, (string) $proposed, $this->basisOf((string) $p->employment_id), (string) $p->currency, $date, (string) $cycle->legal_entity_id);
                $set['out_of_band'] = in_array($placed['band_position'], ['below', 'above'], true);
            }
            DB::table('compensation_review_proposals')->where('id', $p->id)->update($set);
            $this->refreshBudgetFlags($cycle, (string) $p->org_unit_id);
            $this->audit->record('compensation_proposal.updated', 'compensation_review_proposal', (string) $p->id,
                ['proposed_salary' => (string) $p->proposed_salary], ['proposed_salary' => (string) $proposed], $input['justification'] ?? null);
            if (isset($input['comment']) && $input['comment'] !== '') {
                $this->event((string) $p->id, (string) $cycle->status, 'comment', $userId, (string) $input['comment']);
            }

            return $this->findProposal((string) $p->id);
        });
    }

    public function submitProposal(\stdClass $p, string $userId, ?string $comment): \stdClass
    {
        return DB::transaction(function () use ($p, $userId, $comment): \stdClass {
            $cycle = $this->find((string) $p->compensation_review_cycle_id, true);
            if ($cycle->status !== 'open') {
                throw new AyniException('invalid_transition', 409, (string) trans('compensation.proposals.cycle_not_open'), [], ['cycle_status' => $cycle->status]);
            }
            $p = DB::table('compensation_review_proposals')->where('id', $p->id)->lockForUpdate()->first() ?? $p;
            $next = $this->proposals->getNextState((string) $p->status, ProposalStateMachine::SUBMIT);
            $this->guardProposer($p, $userId);
            $this->refreshBudgetFlags($cycle, (string) $p->org_unit_id);
            $p = $this->findProposal((string) $p->id);
            $justified = trim((string) $p->justification) !== '';
            if ($p->out_of_band && ! $justified) {
                throw new AyniException('business_rule_violated', 422, (string) trans('compensation.proposals.out_of_band_justify'), [['field' => 'justification', 'rule' => 'required', 'message' => (string) trans('compensation.proposals.out_of_band_justify')]], ['rule' => 'out_of_band']);
            }
            if ($p->exceeds_budget) {
                if ($this->parameters->value('compensaciones.exceso_presupuesto') === 'block') {
                    throw new AyniException('business_rule_violated', 422, (string) trans('compensation.proposals.over_budget_blocked'), [], ['rule' => 'over_budget']);
                }
                if (! $justified) {
                    throw new AyniException('business_rule_violated', 422, (string) trans('compensation.proposals.over_budget_justify'), [['field' => 'justification', 'rule' => 'required', 'message' => (string) trans('compensation.proposals.over_budget_justify')]], ['rule' => 'over_budget']);
                }
            }
            DB::table('compensation_review_proposals')->where('id', $p->id)->update(['status' => $next, 'submitted_at' => now(), 'updated_at' => now()]);
            $this->event((string) $p->id, 'open', 'submit', $userId, $comment);
            $this->audit->record('compensation_proposal.submitted', 'compensation_review_proposal', (string) $p->id, ['status' => $p->status], ['status' => $next]);

            return $this->findProposal((string) $p->id);
        });
    }

    public function decide(\stdClass $p, string $action, string $userId, ?string $reason): \stdClass
    {
        return DB::transaction(function () use ($p, $action, $userId, $reason): \stdClass {
            $cycle = $this->find((string) $p->compensation_review_cycle_id, true);
            if ($cycle->status !== 'hr_review') {
                throw new AyniException('invalid_transition', 409, (string) trans('compensation.proposals.not_in_review'), [], ['cycle_status' => $cycle->status]);
            }
            $p = DB::table('compensation_review_proposals')->where('id', $p->id)->lockForUpdate()->first() ?? $p;
            $to = $this->proposals->getNextState((string) $p->status, $action);
            if (in_array((string) $p->employment_id, $this->access->ownEmployments($userId), true)) {
                throw new AyniException('business_rule_violated', 422, (string) trans('compensation.proposals.own_salary'), [], ['rule' => 'own_salary']);
            }
            $this->decideProposal((string) $p->id, $to, $userId, 'hr_review', $action, $reason);

            return $this->findProposal((string) $p->id);
        });
    }

    public function comment(\stdClass $p, string $userId, string $comment): void
    {
        $cycle = $this->find((string) $p->compensation_review_cycle_id);
        if (in_array($cycle->status, ['applied', 'cancelled'], true)) {
            throw new AyniException('invalid_transition', 409, (string) trans('compensation.cycles.not_editable'), [], ['status' => $cycle->status]);
        }
        $this->event((string) $p->id, (string) $cycle->status, 'comment', $userId, $comment);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function events(\stdClass $p): array
    {
        return array_values(DB::table('compensation_review_proposal_events as e')->leftJoin('users as u', 'u.id', '=', 'e.user_id')
            ->leftJoin('people as pp', 'pp.id', '=', 'u.person_id')
            ->where('e.compensation_review_proposal_id', $p->id)->orderBy('e.created_at')
            ->get(['e.id', 'e.stage', 'e.action', 'e.comment', 'e.user_id', 'e.created_at', DB::raw("concat_ws(' ', pp.first_names, pp.paternal_surname) as user_name")])
            ->map(fn (\stdClass $e): array => (array) $e)->all());
    }

    /**
     * @return array<string, mixed>
     */
    public function presentCycle(\stdClass $c): array
    {
        $counts = DB::table('compensation_review_proposals')->where('compensation_review_cycle_id', $c->id)->groupBy('status')
            ->selectRaw('status, count(*) as n')->pluck('n', 'status')->map(fn ($n): int => (int) $n)->all();

        $out = [
            'id' => $c->id,
            'name' => $c->name,
            'fiscal_year' => (int) $c->fiscal_year,
            'legal_entity_id' => $c->legal_entity_id,
            'effective_on' => substr((string) $c->effective_on, 0, 10),
            'proposals_due_on' => $c->proposals_due_on === null ? null : substr((string) $c->proposals_due_on, 0, 10),
            'budget' => $c->budget_amount === null ? null : self::money((string) $c->budget_amount, (string) $c->currency),
            'budget_pct' => $c->budget_pct === null ? null : (string) $c->budget_pct,
            'currency' => $c->currency,
            'guidelines' => $c->guidelines === null ? null : json_decode((string) $c->guidelines, true),
            'population_filters' => $c->population_filters === null ? null : json_decode((string) $c->population_filters, true),
            'status' => $c->status,
            'allowed_actions' => $this->cycles->allowedActions((string) $c->status),
            'stage_history' => json_decode((string) ($c->stage_history ?? '[]'), true) ?: [],
            'counts' => $counts,
            'launched_at' => $c->launched_at,
            'applied_at' => $c->applied_at,
            'cancelled_at' => $c->cancelled_at,
            'cancellation_reason' => $c->cancellation_reason,
            'created_at' => (string) $c->created_at,
            'updated_at' => (string) $c->updated_at,
        ];
        // Un Money opcional sin valor se omite (el contrato no admite null en una referencia a Money).
        if ($out['budget'] === null) {
            unset($out['budget']);
        }

        return $out;
    }

    /**
     * @return array<string, mixed>
     */
    public function presentProposal(\stdClass $p): array
    {
        $person = DB::table('employments as e')->join('people as pp', 'pp.id', '=', 'e.person_id')->where('e.id', $p->employment_id)
            ->first([DB::raw("concat_ws(' ', pp.first_names, pp.paternal_surname, pp.maternal_surname) as full_name"), 'e.employee_code']);

        return [
            'id' => $p->id,
            'cycle_id' => $p->compensation_review_cycle_id,
            'employment_id' => $p->employment_id,
            'full_name' => $person?->full_name,
            'employee_code' => $person?->employee_code,
            'org_unit_id' => $p->org_unit_id,
            'manager_user_id' => $p->manager_user_id,
            'current' => self::money((string) $p->current_salary, (string) $p->currency),
            'proposed' => self::money((string) $p->proposed_salary, (string) $p->currency),
            'increase_pct' => $p->increase_pct === null ? null : (string) $p->increase_pct,
            'reason' => $p->reason,
            'justification' => $p->justification,
            'status' => $p->status,
            'salary_band_id' => $p->salary_band_id,
            'band_position' => $p->band_position,
            'compa_ratio' => $p->compa_ratio === null ? null : (string) $p->compa_ratio,
            'performance_score' => $p->performance_score === null ? null : (string) $p->performance_score,
            'guideline_pct' => $p->guideline_pct === null ? null : (string) $p->guideline_pct,
            'exceeds_budget' => (bool) $p->exceeds_budget,
            'out_of_band' => (bool) $p->out_of_band,
            'submitted_at' => $p->submitted_at,
            'decided_at' => $p->decided_at,
            'decision_reason' => $p->decision_reason,
            'applied_compensation_id' => $p->applied_compensation_id,
            'allowed_actions' => $this->proposals->allowedActions((string) $p->status),
            'created_at' => (string) $p->created_at,
            'updated_at' => (string) $p->updated_at,
        ];
    }

    // ------------------------------------------------------------------ Internos

    /**
     * Población de la campaña: relaciones activas de la razón social ingresadas hasta la fecha efectiva, con filtros
     * por unidad (con subunidades), sede, nivel y antigüedad mínima.
     *
     * @return list<\stdClass>
     */
    private function population(\stdClass $cycle): array
    {
        $f = json_decode((string) ($cycle->population_filters ?? '{}'), true) ?: [];
        $date = substr((string) $cycle->effective_on, 0, 10);
        $today = now()->toDateString();
        $q = DB::table('employments as e')->join('employment_assignments as a', 'a.employment_id', '=', 'e.id')
            ->leftJoin('job_profiles as jp', 'jp.id', '=', 'a.job_profile_id')
            ->where('e.legal_entity_id', $cycle->legal_entity_id)->whereIn('e.status', ['active', 'suspended'])
            ->whereNull('e.deleted_at')->whereNull('a.deleted_at')->where('e.hire_date', '<=', $date);
        EffectiveDated::applyAsOf($q, $today, 'a.valid_from', 'a.valid_to');
        if (! empty($f['org_unit_ids'])) {
            $placeholders = implode(',', array_fill(0, count($f['org_unit_ids']), '?'));
            $q->whereRaw("a.org_unit_id IN (WITH RECURSIVE t AS (SELECT id FROM org_units WHERE id IN ({$placeholders}) UNION ALL SELECT o.id FROM org_units o JOIN t ON o.parent_id = t.id) SELECT id FROM t)", array_values($f['org_unit_ids']));
        }
        if (! empty($f['site_ids'])) {
            $q->whereIn('a.site_id', $f['site_ids']);
        }
        if (! empty($f['job_level_ids'])) {
            $q->whereIn('jp.job_level_id', $f['job_level_ids']);
        }
        if (! empty($f['min_tenure_days'])) {
            $q->where('e.hire_date', '<=', now()->parse($date)->subDays((int) $f['min_tenure_days'])->toDateString());
        }

        /** @var list<\stdClass> */
        return array_values($q->distinct()->get(['e.id', 'e.legal_entity_id'])->all());
    }

    /**
     * @return array<string, mixed>
     */
    private function placeMonthly(\stdClass $band, string $amount, string $basis, string $currency, string $date, string $legalEntityId): array
    {
        $monthly = $this->bands->monthlyEquivalent($amount, $basis, $legalEntityId);

        return $monthly === null ? ['band_position' => 'not_comparable'] : $this->bands->place($band, $monthly, $currency, $date);
    }

    private function basisOf(string $employmentId): string
    {
        return (string) ($this->bands->compensationAt($employmentId, now()->toDateString())->salary_basis ?? 'monthly');
    }

    /**
     * Lineamiento de referencia: el primero que calza con el desempeño y la posición en banda (RN-COM-11).
     *
     * @param  array<int, array<string, mixed>>  $rules
     */
    private function suggest(array $rules, ?string $score, ?string $position): ?string
    {
        foreach ($rules as $r) {
            if (isset($r['band_position']) && $r['band_position'] !== $position) {
                continue;
            }
            if ($score === null && (isset($r['min_score']) || isset($r['max_score']))) {
                continue;
            }
            if (isset($r['min_score']) && BigDecimal::of((string) $score)->isLessThan((string) $r['min_score'])) {
                continue;
            }
            if (isset($r['max_score']) && BigDecimal::of((string) $score)->isGreaterThan((string) $r['max_score'])) {
                continue;
            }

            return (string) BigDecimal::of((string) $r['increase_pct'])->toScale(3, RoundingMode::HALF_UP);
        }

        return null;
    }

    /**
     * @param  mixed  $raw
     * @return list<array<string, mixed>>
     */
    private function guidelines($raw): array
    {
        if (! is_array($raw)) {
            throw ValidationException::withMessages(['guidelines' => [(string) trans('compensation.cycles.invalid_guidelines')]]);
        }
        $out = [];
        foreach (array_values($raw) as $i => $r) {
            if (! is_array($r) || ! isset($r['increase_pct']) || ! is_numeric($r['increase_pct'])
                || (isset($r['band_position']) && ! in_array($r['band_position'], ['below', 'within', 'above'], true))
                || (isset($r['min_score']) && ! is_numeric($r['min_score'])) || (isset($r['max_score']) && ! is_numeric($r['max_score']))) {
                throw ValidationException::withMessages(["guidelines.{$i}" => [(string) trans('compensation.cycles.invalid_guidelines')]]);
            }
            $out[] = array_intersect_key($r, array_flip(['min_score', 'max_score', 'band_position', 'increase_pct']));
        }

        return $out;
    }

    /** Incremento propuesto en la moneda de la campaña (tipo de cambio de la fecha efectiva). */
    private function delta(\stdClass $p, \stdClass $cycle): BigDecimal
    {
        $delta = BigDecimal::of((string) $p->proposed_salary)->minus((string) $p->current_salary);
        if ($p->currency === $cycle->currency || $delta->isZero()) {
            return $delta;
        }
        try {
            return BigDecimal::of($this->fx->convert(new Money((string) $delta, (string) $p->currency), (string) $cycle->currency, substr((string) $cycle->effective_on, 0, 10))['converted']->amount);
        } catch (AyniException) {
            return $delta;
        }
    }

    /** COM-5 · Recalcula qué propuestas de la unidad dejan su presupuesto excedido. */
    private function refreshBudgetFlags(\stdClass $cycle, string $unit): void
    {
        $budget = DB::table('compensation_review_budgets')->where('compensation_review_cycle_id', $cycle->id)->where('org_unit_id', $unit)->value('budget_amount');
        $q = DB::table('compensation_review_proposals')->where('compensation_review_cycle_id', $cycle->id)->where('org_unit_id', $unit);
        if ($budget === null) {
            (clone $q)->update(['exceeds_budget' => false]);

            return;
        }
        $sum = BigDecimal::zero();
        foreach ((clone $q)->whereIn('status', self::OPEN_PROPOSAL)->get() as $p) {
            $sum = $sum->plus($this->delta($p, $cycle));
        }
        $over = $sum->isGreaterThan((string) $budget);
        (clone $q)->update(['exceeds_budget' => DB::raw($over ? '(proposed_salary > current_salary)' : 'false')]);
    }

    /** RN-COM-06 · Nadie propone su propio sueldo ni el de su jefe; el jefe solo propone sobre su equipo. */
    private function guardProposer(\stdClass $p, string $userId): void
    {
        $own = $this->access->ownEmployments($userId);
        if (in_array((string) $p->employment_id, $own, true)) {
            throw new AyniException('business_rule_violated', 422, (string) trans('compensation.proposals.own_salary'), [], ['rule' => 'own_salary']);
        }
        foreach ($own as $e) {
            $a = $this->bands->assignmentAt($e, now()->toDateString());
            if ($a !== null && $a->manager_employment_id === $p->employment_id) {
                throw new AyniException('business_rule_violated', 422, (string) trans('compensation.proposals.own_manager'), [], ['rule' => 'own_manager']);
            }
        }
        if ($p->manager_user_id !== $userId && ! $this->access->organizationWide($userId, 'compensation.proposals.update')) {
            $q = DB::table('employments')->where('id', $p->employment_id);
            $this->access->applyScope($q, $userId, 'compensation.proposals.update', 'id');
            if (! $q->exists()) {
                throw new AyniException('not_found', 404, (string) trans('compensation.proposals.not_found'));
            }
        }
    }

    /** RN-COM-06 · Quien tiene un aumento propio en la campaña no aprueba sus etapas. */
    private function guardOwnSalary(\stdClass $cycle, string $userId): void
    {
        $own = $this->access->ownEmployments($userId);
        if ($own !== [] && DB::table('compensation_review_proposals')->where('compensation_review_cycle_id', $cycle->id)->whereIn('employment_id', $own)
            ->whereIn('status', self::OPEN_PROPOSAL)->whereColumn('proposed_salary', '>', 'current_salary')->exists()) {
            throw new AyniException('business_rule_violated', 422, (string) trans('compensation.cycles.own_salary_in_cycle'), [], ['rule' => 'own_salary']);
        }
    }

    private function decideProposal(string $id, string $to, string $userId, string $stage, string $action, ?string $comment): void
    {
        $before = DB::table('compensation_review_proposals')->where('id', $id)->value('status');
        DB::table('compensation_review_proposals')->where('id', $id)->update([
            'status' => $to, 'decided_at' => now(), 'decided_by_user_id' => $userId,
            'decision_reason' => in_array($action, ['reject', 'return', 'not_submitted'], true) ? $comment : null, 'updated_at' => now(),
        ]);
        $this->event($id, $stage, $action, $userId, $comment);
        $this->audit->record('compensation_proposal.'.$action, 'compensation_review_proposal', $id, ['status' => $before], ['status' => $to], $comment);
    }

    private function event(string $proposalId, string $stage, string $action, string $userId, ?string $comment): void
    {
        DB::table('compensation_review_proposal_events')->insert([
            'tenant_id' => TenancyScope::requireTenant(),
            'compensation_review_proposal_id' => $proposalId,
            'stage' => $stage,
            'action' => $action,
            'comment' => $comment,
            'user_id' => $userId,
        ]);
    }

    /**
     * @param  array<string, mixed>  $extra
     * @param  array<string, mixed>  $meta
     */
    private function moveCycle(\stdClass $cycle, string $to, string $action, string $userId, ?string $comment, array $extra = [], array $meta = []): void
    {
        $history = json_decode((string) ($cycle->stage_history ?? '[]'), true) ?: [];
        $history[] = array_filter(['from' => $cycle->status, 'to' => $to, 'action' => $action, 'user_id' => $userId, 'comment' => $comment, 'at' => now()->toIso8601String()] + $meta, fn ($v) => $v !== null);
        DB::table('compensation_review_cycles')->where('id', $cycle->id)->update($extra + ['status' => $to, 'stage_history' => json_encode($history), 'updated_at' => now()]);
        $this->audit->record('compensation_cycle.'.$action, 'compensation_review_cycle', (string) $cycle->id, ['status' => $cycle->status], ['status' => $to], $comment);
    }

    /**
     * @return array{amount: string, currency: string}
     */
    private static function money(string $amount, string $currency): array
    {
        return ['amount' => (string) BigDecimal::of($amount)->toScale(2, RoundingMode::HALF_UP), 'currency' => $currency];
    }
}
