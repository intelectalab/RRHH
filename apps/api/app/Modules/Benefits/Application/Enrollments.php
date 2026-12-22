<?php

namespace App\Modules\Benefits\Application;

use App\Modules\Benefits\Domain\BenefitEnrollmentStateMachine as M;
use App\Shared\Audit\AuditLogger;
use App\Shared\Exceptions\AyniException;
use App\Shared\Notifications\Notifier;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\OutboxService;
use App\Shared\Settings\ParameterResolver;
use App\Shared\Tenancy\TenancyScope;
use App\Shared\Time\LocalDate;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * BNF-3 · Inscripción y dependientes · BNF-4 · Mis beneficios.
 *
 *  - RN-BNF-01 · Solo se inscribe a lo que le corresponde: la elegibilidad se evalúa a la fecha de inicio.
 *  - RN-BNF-02 · Un beneficio con costo para el trabajador exige su aceptación expresa del descuento, que queda con
 *    el monto, la fecha y el texto aceptado.
 *  - RN-BNF-03 · Con «beneficios.inscripcion_exige_ventana», fuera de una ventana abierta el colaborador no puede
 *    inscribirse salvo evento de vida (ingreso, nacimiento, matrimonio); RRHH puede hacerlo con una excepción.
 *  - RN-BNF-04 · Si deja de ser elegible (cambio de puesto, traslado) o cesa, la inscripción termina en la fecha del
 *    cambio y su concepto de planilla deja de generarse (BNF-5).
 *  - RN-BNF-06 · Los dependientes se eligen de los derechohabientes registrados de la persona.
 *  - Con aprobación, la inscripción queda solicitada hasta que RRHH la apruebe o rechace; sin aprobación queda activa.
 */
final class Enrollments
{
    public const LIFE_EVENTS = ['hire', 'birth', 'marriage', 'other'];

    private M $machine;

    public function __construct(
        private readonly BenefitsAccess $access,
        private readonly BenefitCatalog $catalog,
        private readonly Eligibility $eligibility,
        private readonly ParameterResolver $parameters,
        private readonly AuditLogger $audit,
        private readonly OutboxService $outbox,
        private readonly Notifier $notifier,
    ) {
        $this->machine = new M;
    }

    /**
     * @param  array<string, string>  $filters
     * @return list<array<string, mixed>>
     */
    public function list(array $filters, string $userId): array
    {
        $q = DB::table('benefit_enrollments as e')->join('benefits as b', 'b.id', '=', 'e.benefit_id')->select('e.*');
        foreach (['employment_id', 'benefit_id', 'status'] as $f) {
            if (isset($filters[$f])) {
                $q->where('e.'.$f, $filters[$f]);
            }
        }
        if (isset($filters['q'])) {
            $q->where('b.name', 'ilike', '%'.$filters['q'].'%');
        }
        $this->access->applyScope($q, $userId, 'benefits.enrollments.view', 'e.employment_id', true);

        return array_values($q->orderByDesc('e.created_at')->limit(500)->get()->map(fn (\stdClass $e): array => $this->present($e, $userId))->all());
    }

    /**
     * @return array<string, mixed>
     */
    public function show(string $id, string $userId): array
    {
        return $this->present($this->findVisible($id, $userId, 'benefits.enrollments.view'), $userId);
    }

    /**
     * Inscripción pedida por RRHH (o por quien tiene el permiso sobre la relación) o por el propio colaborador.
     *
     * @param  array<string, mixed>  $in
     * @return array<string, mixed>
     */
    public function request(array $in, string $userId, bool $self): array
    {
        $employment = is_string($in['employment_id'] ?? null) ? $in['employment_id'] : null;
        $own = $this->access->ownEmployments($userId);
        if ($self) {
            $employment = $employment !== null && in_array($employment, $own, true) ? $employment : ($own[0] ?? null);
            if ($employment === null) {
                throw BenefitsAccess::invalid('employment_id', (string) trans('benefits.enrollments.no_employment'));
            }
        } elseif ($employment === null || ! $this->access->reaches($userId, 'benefits.enrollments.create', $employment, true)) {
            throw BenefitsAccess::invalid('employment_id', (string) trans('benefits.enrollments.employment_invalid'));
        }
        $benefit = $this->catalog->find((string) ($in['benefit_id'] ?? ''), 'benefit_id');
        $today = LocalDate::string();
        $startsOn = $this->date($in['starts_on'] ?? null) ?? $today;
        if (! (bool) $benefit->requires_enrollment) {
            throw BenefitsAccess::invalid('benefit_id', (string) trans('benefits.enrollments.not_enrollable'));
        }
        // RN-BNF-01 · Elegibilidad con los datos vigentes a la fecha de inicio.
        $check = $this->eligibility->evaluate($benefit, $this->eligibility->facts($employment, $startsOn), $startsOn);
        if (! $check['eligible']) {
            throw new AyniException('not_eligible', 422, (string) trans('benefits.enrollments.not_eligible', ['reason' => (string) trans('benefits.enrollments.reasons.'.$check['reason'])]),
                [['field' => 'benefit_id', 'rule' => 'not_eligible', 'message' => (string) trans('benefits.enrollments.reasons.'.$check['reason'])]]);
        }
        $plan = $this->plan($benefit, $in['benefit_plan_id'] ?? null);
        $dependents = $this->dependents($benefit, $employment, $in['dependent_ids'] ?? []);
        $lifeEvent = $in['life_event'] ?? null;
        if ($lifeEvent !== null && ! in_array($lifeEvent, self::LIFE_EVENTS, true)) {
            throw BenefitsAccess::invalid('life_event', (string) trans('benefits.enrollments.life_event_invalid'));
        }
        // RN-BNF-03 · Ventana de inscripción (parámetro).
        $entity = (string) DB::table('employments')->where('id', $employment)->value('legal_entity_id');
        $outside = $this->parameters->value('beneficios.inscripcion_exige_ventana', $entity) === true && ! $this->windowOpen((string) $benefit->id, $entity, $today);
        $exception = is_string($in['exception_reason'] ?? null) && trim($in['exception_reason']) !== '' ? trim($in['exception_reason']) : null;
        $exempt = in_array($lifeEvent, ['hire', 'birth', 'marriage'], true);
        if ($outside && ! $exempt) {
            if ($self) {
                throw new AyniException('outside_enrollment_window', 422, (string) trans('benefits.enrollments.outside_window'),
                    [['field' => 'starts_on', 'rule' => 'outside_enrollment_window', 'message' => (string) trans('benefits.enrollments.outside_window')]]);
            }
            if ($exception === null) {
                throw BenefitsAccess::invalid('exception_reason', (string) trans('benefits.enrollments.exception_required'));
            }
        }
        // RN-BNF-02 · Aceptación expresa del descuento.
        $currency = $this->catalog->currency($plan !== null ? ($plan->currency ?? $benefit->currency) : $benefit->currency);
        $employeeCost = $plan !== null ? $plan->cost_employee : $benefit->cost_employee;
        $acceptance = null;
        if ($employeeCost !== null && BigDecimal::of((string) $employeeCost)->isPositive()) {
            if (($in['accept_cost'] ?? false) !== true) {
                throw new AyniException('cost_acceptance_required', 422, (string) trans('benefits.enrollments.cost_acceptance_required'),
                    [['field' => 'accept_cost', 'rule' => 'accepted', 'message' => (string) trans('benefits.enrollments.cost_acceptance_required')]]);
            }
            $acceptance = (string) trans('benefits.enrollments.acceptance_text', ['amount' => (string) BigDecimal::of((string) $employeeCost)->toScale(2), 'currency' => $currency, 'benefit' => (string) $benefit->name]);
        }

        return DB::transaction(function () use ($benefit, $employment, $plan, $startsOn, $dependents, $lifeEvent, $outside, $exception, $acceptance, $userId): array {
            DB::table('benefits')->where('id', $benefit->id)->lockForUpdate()->first();
            $dup = DB::table('benefit_enrollments')->where('benefit_id', $benefit->id)->where('employment_id', $employment)->whereIn('status', ['requested', 'active'])
                ->where(fn ($w) => $w->whereNull('ends_on')->orWhere('ends_on', '>=', $startsOn))->exists();
            if ($dup) {
                throw BenefitsAccess::conflict('already_enrolled', (string) trans('benefits.enrollments.already_enrolled'));
            }
            $this->capacity($benefit);
            $status = (bool) $benefit->requires_approval ? 'requested' : 'active';
            $tenant = TenancyScope::requireTenant();
            $id = (string) DB::table('benefit_enrollments')->insertGetId(['tenant_id' => $tenant, 'benefit_id' => $benefit->id, 'employment_id' => $employment,
                'benefit_plan_id' => $plan?->id, 'option_code' => $plan?->code, 'status' => $status, 'starts_on' => $startsOn,
                'cost_accepted_at' => $acceptance === null ? null : now(), 'cost_acceptance_text' => $acceptance,
                'outside_window' => $outside, 'life_event' => $lifeEvent, 'exception_reason' => $exception, 'requested_by_user_id' => $userId,
                'decided_by_user_id' => $status === 'active' ? $userId : null, 'decided_at' => $status === 'active' ? now() : null]);
            foreach ($dependents as $d) {
                DB::table('benefit_enrollment_dependents')->insert(['tenant_id' => $tenant, 'benefit_enrollment_id' => $id, 'dependent_id' => $d]);
            }
            $row = $this->reload($id);
            $after = $this->present($row, $userId);
            $this->audit->record('benefit_enrollment.requested', 'benefit_enrollment', $id, null, ['benefit_id' => $benefit->id, 'employment_id' => $employment,
                'status' => $status, 'starts_on' => $startsOn, 'dependents' => $dependents, 'outside_window' => $outside, 'exception_reason' => $exception, 'cost_acceptance' => $acceptance]);
            if ($status === 'active') {
                $this->enrolled($row, $benefit);
            }

            return $after;
        });
    }

    /**
     * @param  array<string, mixed>  $in
     * @return array<string, mixed>
     */
    public function transition(string $id, string $action, array $in, string $userId, bool $self = false): array
    {
        $permission = $self ? 'benefits.enrollments.create' : 'benefits.enrollments.'.$action;
        $e = $this->findVisible($id, $userId, $self ? 'benefits.enrollments.view' : $permission, $self);
        if ($self && ! in_array((string) $e->employment_id, $this->access->ownEmployments($userId), true)) {
            throw BenefitsAccess::notFound();
        }
        $to = $this->machine->getNextState((string) $e->status, $action);
        $reason = is_string($in['reason'] ?? null) && trim($in['reason']) !== '' ? trim($in['reason']) : null;
        if (in_array($action, [M::REJECT, M::END], true) && $reason === null) {
            throw BenefitsAccess::invalid('reason', (string) trans('benefits.enrollments.reason_required'));
        }
        $endsOn = null;
        if ($action === M::END) {
            $endsOn = $this->date($in['ends_on'] ?? null) ?? LocalDate::string();
            if ($e->starts_on !== null && $endsOn < substr((string) $e->starts_on, 0, 10)) {
                throw BenefitsAccess::invalid('ends_on', (string) trans('benefits.enrollments.ends_before_starts'));
            }
        }
        $benefit = DB::table('benefits')->where('id', $e->benefit_id)->first();

        return DB::transaction(function () use ($e, $action, $to, $reason, $endsOn, $userId, $benefit): array {
            if ($action === M::APPROVE && $benefit !== null) {
                DB::table('benefits')->where('id', $benefit->id)->lockForUpdate()->first();
                $this->capacity($benefit, (string) $e->id);
            }
            $changes = ['status' => $to];
            if (in_array($action, [M::APPROVE, M::REJECT], true)) {
                $changes += ['decided_by_user_id' => $userId, 'decided_at' => now(), 'decision_reason' => $reason];
            }
            if ($action === M::END) {
                $changes += ['ends_on' => $endsOn, 'end_reason' => $reason, 'ended_by' => 'manual'];
            }
            if ($action === M::CANCEL) {
                $changes += ['end_reason' => $reason];
            }
            DB::table('benefit_enrollments')->where('id', $e->id)->update($changes);
            $this->audit->record('benefit_enrollment.'.$action, 'benefit_enrollment', (string) $e->id, ['status' => $e->status], $changes);
            $row = $this->reload((string) $e->id);
            if ($action === M::APPROVE && $benefit !== null) {
                $this->enrolled($row, $benefit);
            }
            if ($action === M::END) {
                $this->ended($row, 'manual');
            }
            if (in_array($action, [M::APPROVE, M::REJECT], true) && $benefit !== null) {
                $this->notifier->notify('benefit.enrollment_decided', $this->access->usersOf((string) $e->employment_id),
                    ['benefit' => (string) $benefit->name, 'decision' => (string) trans('benefits.enrollments.decisions.'.$action)], 'benefit_enrollment', (string) $e->id);
            }

            return $this->present($row, $userId);
        });
    }

    /**
     * RN-BNF-04 · Termina (o cancela si estaba solicitada) lo que la relación ya no puede tener: al cesar, todo; al
     * cambiar de puesto o trasladarse, lo que deja de ser elegible. Idempotente: lo ya terminado no se toca.
     */
    public function reevaluate(string $employmentId, string $effectiveOn, string $cause): int
    {
        $count = 0;
        $dayBefore = CarbonImmutable::parse($effectiveOn)->subDay()->toDateString();
        $facts = $cause === 'termination' ? null : $this->eligibility->facts($employmentId, $effectiveOn);
        $rows = DB::table('benefit_enrollments')->where('employment_id', $employmentId)->whereIn('status', ['requested', 'active'])->lockForUpdate()->get();
        foreach ($rows as $e) {
            $benefit = DB::table('benefits')->where('id', $e->benefit_id)->first();
            if ($benefit === null) {
                continue;
            }
            if ($cause !== 'termination' && $this->eligibility->evaluate($benefit, $facts, $effectiveOn)['eligible']) {
                continue;
            }
            // Al cesar, la inscripción llega hasta el día del cese; al cambiar de puesto, hasta el día anterior al cambio.
            $endsOn = $cause === 'termination' ? $effectiveOn : $dayBefore;
            if ((string) $e->status === 'requested') {
                DB::table('benefit_enrollments')->where('id', $e->id)->update(['status' => 'cancelled', 'end_reason' => $cause, 'ended_by' => $cause === 'termination' ? 'termination' : 'eligibility']);
            } else {
                $endsOn = $e->starts_on !== null && $endsOn < substr((string) $e->starts_on, 0, 10) ? substr((string) $e->starts_on, 0, 10) : $endsOn;
                DB::table('benefit_enrollments')->where('id', $e->id)->update(['status' => 'ended', 'ends_on' => $endsOn, 'end_reason' => $cause,
                    'ended_by' => $cause === 'termination' ? 'termination' : 'eligibility']);
                $this->ended($this->reload((string) $e->id), $cause === 'termination' ? 'termination' : 'eligibility');
            }
            $this->audit->record('benefit_enrollment.ended_automatically', 'benefit_enrollment', (string) $e->id, ['status' => $e->status], ['ends_on' => $endsOn, 'cause' => $cause]);
            if ($cause !== 'termination') {
                $this->outbox->record(DomainEventTypes::BENEFIT_ELIGIBILITY_CHANGED, 'benefit_enrollment', (string) $e->id,
                    ['employment_id' => $employmentId, 'benefit_id' => (string) $e->benefit_id, 'eligible' => false, 'effective_on' => $effectiveOn]);
            }
            $count++;
        }

        return $count;
    }

    /**
     * BNF-4 · Mis beneficios: vigentes, solicitudes en curso y disponibles (con su forma de uso). El valor del
     * beneficio para la empresa se muestra solo si la política lo permite.
     *
     * @return array<string, mixed>
     */
    public function mine(string $userId): array
    {
        $own = $this->access->ownEmployments($userId);
        $today = LocalDate::string();
        $out = ['employments' => []];
        foreach ($own as $employment) {
            $entity = (string) DB::table('employments')->where('id', $employment)->value('legal_entity_id');
            $showValue = $this->parameters->value('beneficios.colaborador_ve_valor', $entity) !== false;
            $rows = DB::table('benefit_enrollments')->where('employment_id', $employment)->orderByDesc('created_at')->get();
            $taken = $rows->whereIn('status', ['requested', 'active'])->pluck('benefit_id')->map(fn ($v): string => (string) $v)->all();
            $present = function (array $e) use ($showValue): array {
                if (! $showValue || ! ($e['show_value'] ?? false)) {
                    unset($e['cost_employer']);
                }
                unset($e['show_value']);

                return $e;
            };
            $available = [];
            foreach ($this->eligibility->eligibleBenefits($employment, $today) as $b) {
                if (in_array((string) $b->id, $taken, true)) {
                    continue;
                }
                $p = $this->catalog->present($b);
                $item = ['id' => $p['id'], 'code' => $p['code'], 'name' => $p['name'], 'category' => $p['category'], 'description' => $p['description'],
                    'provider_name' => $p['provider_name'], 'is_legal' => $p['is_legal'], 'requires_enrollment' => $p['requires_enrollment'],
                    'requires_approval' => $p['requires_approval'], 'allows_dependents' => $p['allows_dependents'], 'max_dependents' => $p['max_dependents'],
                    'usage_instructions' => $p['usage_instructions'], 'cost_employee' => $p['cost_employee'], 'show_value' => $p['show_value'],
                    'cost_employer' => $p['cost_employer'],
                    'plans' => array_map(fn (array $pl): array => ['id' => $pl['id'], 'code' => $pl['code'], 'name' => $pl['name'], 'description' => $pl['description'],
                        'cost_employee' => $pl['cost_employee'], 'cost_employer' => $showValue && $p['show_value'] ? $pl['cost_employer'] : null],
                        array_values(array_filter($p['plans'], fn (array $pl): bool => $pl['status'] === 'active')))];
                $available[] = $present($item);
            }
            $mine = array_map(fn (\stdClass $e): array => $present($this->present($e, $userId) + ['show_value' => (bool) DB::table('benefits')->where('id', $e->benefit_id)->value('show_value')]), $rows->all());
            $out['employments'][] = [
                'employment_id' => $employment,
                'legal_entity_name' => DB::table('legal_entities')->where('id', $entity)->value('legal_name'),
                'active' => array_values(array_filter($mine, fn (array $e): bool => $e['status'] === 'active')),
                'requested' => array_values(array_filter($mine, fn (array $e): bool => $e['status'] === 'requested')),
                'history' => array_values(array_filter($mine, fn (array $e): bool => ! in_array($e['status'], ['active', 'requested'], true))),
                'available' => $available,
                'dependents' => $this->ownDependents($employment),
                'window_open' => $this->parameters->value('beneficios.inscripcion_exige_ventana', $entity) !== true || $this->windowOpen(null, $entity, $today),
            ];
        }

        return $out;
    }

    /**
     * BNF-2 · Beneficios para los que una relación es elegible hoy (con el motivo de los que no).
     *
     * @return list<array<string, mixed>>
     */
    public function eligibilityOf(string $employmentId, string $userId): array
    {
        if (! $this->access->reaches($userId, 'benefits.benefits.view', $employmentId, true)) {
            throw BenefitsAccess::notFound();
        }
        $today = LocalDate::string();
        $facts = $this->eligibility->facts($employmentId, $today);
        $out = [];
        foreach (DB::table('benefits')->whereNull('deleted_at')->where('status', 'active')->orderBy('name')->get() as $b) {
            $r = $this->eligibility->evaluate($b, $facts, $today);
            $out[] = ['benefit_id' => (string) $b->id, 'benefit_name' => (string) $b->name, 'category' => (string) $b->category, 'eligible' => $r['eligible'],
                'reason' => $r['reason'], 'reason_text' => $r['reason'] === null ? null : (string) trans('benefits.enrollments.reasons.'.$r['reason'])];
        }

        return $out;
    }

    /**
     * Ficha → pestaña Beneficios: inscripciones de una relación (con el alcance del permiso).
     *
     * @return list<array<string, mixed>>
     */
    public function ofEmployment(string $employmentId, string $userId): array
    {
        if (! $this->access->reaches($userId, 'benefits.enrollments.view', $employmentId, true)) {
            throw BenefitsAccess::notFound();
        }

        return $this->list(['employment_id' => $employmentId], $userId);
    }

    /**
     * @return array<string, mixed>
     */
    public function present(\stdClass $e, string $userId): array
    {
        $b = DB::table('benefits')->where('id', $e->benefit_id)->first(['id', 'name', 'category', 'currency', 'cost_employer', 'cost_employee', 'is_legal', 'usage_instructions', 'payroll_concept_id']);
        $plan = $e->benefit_plan_id === null ? null : DB::table('benefit_plans')->where('id', $e->benefit_plan_id)->first();
        $currency = $this->catalog->currency($plan->currency ?? $b?->currency);
        $person = DB::table('employments as em')->join('people as p', 'p.id', '=', 'em.person_id')->where('em.id', $e->employment_id)
            ->first(['em.employee_code', 'p.first_names', 'p.paternal_surname', 'p.maternal_surname', 'em.person_id']);
        $own = in_array((string) $e->employment_id, $this->access->ownEmployments($userId), true);
        $names = $own || $this->access->has($userId, 'people.dependents.view');
        $deps = DB::table('benefit_enrollment_dependents as x')->join('dependents as d', 'd.id', '=', 'x.dependent_id')->where('x.benefit_enrollment_id', $e->id)
            ->get(['d.id', 'd.full_name', 'd.relationship']);

        return [
            'id' => (string) $e->id, 'benefit_id' => (string) $e->benefit_id, 'benefit_name' => $b?->name, 'benefit_category' => $b?->category,
            'is_legal' => (bool) ($b->is_legal ?? false), 'usage_instructions' => $b?->usage_instructions,
            'employment_id' => (string) $e->employment_id, 'employee_code' => $person?->employee_code,
            'person_name' => $person === null ? null : trim($person->first_names.' '.$person->paternal_surname.' '.($person->maternal_surname ?? '')),
            'benefit_plan_id' => $e->benefit_plan_id === null ? null : (string) $e->benefit_plan_id, 'plan_name' => $plan?->name,
            'status' => (string) $e->status,
            'starts_on' => $e->starts_on === null ? null : substr((string) $e->starts_on, 0, 10), 'ends_on' => $e->ends_on === null ? null : substr((string) $e->ends_on, 0, 10),
            'cost_employee' => $this->catalog->money($plan !== null ? $plan->cost_employee : $b?->cost_employee, $currency),
            'cost_employer' => $this->catalog->money($plan !== null ? $plan->cost_employer : $b?->cost_employer, $currency),
            'cost_accepted_at' => $e->cost_accepted_at, 'cost_acceptance_text' => $e->cost_acceptance_text,
            'outside_window' => (bool) $e->outside_window, 'life_event' => $e->life_event, 'exception_reason' => $e->exception_reason,
            'dependents' => array_values($deps->map(fn (\stdClass $d): array => ['id' => (string) $d->id, 'relationship' => (string) $d->relationship,
                'full_name' => $names ? (string) $d->full_name : null])->all()),
            'decided_at' => $e->decided_at, 'decision_reason' => $e->decision_reason, 'end_reason' => $e->end_reason, 'ended_by' => $e->ended_by,
            'has_payroll_effect' => $b !== null && $b->payroll_concept_id !== null,
            'allowed_actions' => $this->machine->allowedActions((string) $e->status),
            'created_at' => $e->created_at, 'updated_at' => $e->updated_at,
        ];
    }

    private function findVisible(string $id, string $userId, string $permission, bool $includeOwn = true): \stdClass
    {
        $e = preg_match('/^[0-9a-f-]{36}$/i', $id) === 1 ? DB::table('benefit_enrollments')->where('id', $id)->first() : null;
        if ($e === null || ! $this->access->reaches($userId, $permission, (string) $e->employment_id, $includeOwn)) {
            throw BenefitsAccess::notFound();
        }

        return $e;
    }

    private function plan(\stdClass $benefit, mixed $planId): ?\stdClass
    {
        $plans = DB::table('benefit_plans')->where('benefit_id', $benefit->id)->whereNull('deleted_at')->where('status', 'active')->get();
        if ($plans->isEmpty()) {
            return null;
        }
        $plan = is_string($planId) ? $plans->firstWhere('id', $planId) : null;
        if ($plan === null) {
            throw BenefitsAccess::invalid('benefit_plan_id', (string) trans('benefits.enrollments.plan_required'));
        }

        return $plan;
    }

    /**
     * RN-BNF-06 · Dependientes: derechohabientes registrados (no dados de baja) de la persona de la relación.
     *
     * @return list<string>
     */
    private function dependents(\stdClass $benefit, string $employmentId, mixed $ids): array
    {
        if (! is_array($ids) || $ids === []) {
            return [];
        }
        if (! (bool) $benefit->allows_dependents) {
            throw BenefitsAccess::invalid('dependent_ids', (string) trans('benefits.enrollments.dependents_not_allowed'));
        }
        $ids = array_values(array_unique(array_map('strval', $ids)));
        if ($benefit->max_dependents !== null && count($ids) > (int) $benefit->max_dependents) {
            throw BenefitsAccess::invalid('dependent_ids', (string) trans('benefits.enrollments.too_many_dependents', ['max' => (int) $benefit->max_dependents]));
        }
        $person = DB::table('employments')->where('id', $employmentId)->value('person_id');
        $valid = DB::table('dependents')->where('person_id', $person)->whereNull('deleted_at')->where('registry_status', '!=', 'deregistered')
            ->whereIn('id', array_filter($ids, fn (string $v): bool => preg_match('/^[0-9a-f-]{36}$/i', $v) === 1))->count();
        if ($valid !== count($ids)) {
            throw BenefitsAccess::invalid('dependent_ids', (string) trans('benefits.enrollments.dependent_not_registered'));
        }

        return $ids;
    }

    /**
     * @return list<array{id: string, full_name: string, relationship: string}>
     */
    private function ownDependents(string $employmentId): array
    {
        $person = DB::table('employments')->where('id', $employmentId)->value('person_id');

        return array_values(DB::table('dependents')->where('person_id', $person)->whereNull('deleted_at')->where('registry_status', '!=', 'deregistered')
            ->orderBy('full_name')->get(['id', 'full_name', 'relationship'])
            ->map(fn (\stdClass $d): array => ['id' => (string) $d->id, 'full_name' => (string) $d->full_name, 'relationship' => (string) $d->relationship])->all());
    }

    private function capacity(\stdClass $benefit, ?string $except = null): void
    {
        if ($benefit->capacity === null) {
            return;
        }
        $used = DB::table('benefit_enrollments')->where('benefit_id', $benefit->id)->where('status', 'active')
            ->when($except !== null, fn ($q) => $q->where('id', '!=', $except))->count();
        if ($used >= (int) $benefit->capacity) {
            throw BenefitsAccess::conflict('capacity_full', (string) trans('benefits.enrollments.capacity_full'));
        }
    }

    private function windowOpen(?string $benefitId, string $entityId, string $date): bool
    {
        return DB::table('benefit_enrollment_windows')->whereNull('deleted_at')->where('status', 'active')
            ->where('opens_on', '<=', $date)->where('closes_on', '>=', $date)
            ->where(fn ($w) => $w->whereNull('benefit_id')->when($benefitId !== null, fn ($x) => $x->orWhere('benefit_id', $benefitId)))
            ->where(fn ($w) => $w->whereNull('legal_entity_id')->orWhere('legal_entity_id', $entityId))->exists();
    }

    private function enrolled(\stdClass $row, \stdClass $benefit): void
    {
        $this->outbox->record(DomainEventTypes::BENEFIT_ENROLLED, 'benefit_enrollment', (string) $row->id, ['enrollment_id' => (string) $row->id,
            'benefit_id' => (string) $benefit->id, 'employment_id' => (string) $row->employment_id, 'starts_on' => substr((string) $row->starts_on, 0, 10)]);
    }

    private function ended(\stdClass $row, string $cause): void
    {
        $this->outbox->record(DomainEventTypes::BENEFIT_ENDED, 'benefit_enrollment', (string) $row->id, ['enrollment_id' => (string) $row->id,
            'benefit_id' => (string) $row->benefit_id, 'employment_id' => (string) $row->employment_id, 'ends_on' => substr((string) $row->ends_on, 0, 10), 'cause' => $cause]);
    }

    private function date(mixed $v): ?string
    {
        if ($v === null || $v === '') {
            return null;
        }
        $s = substr(is_scalar($v) ? (string) $v : '', 0, 10);
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $s) !== 1 || ! checkdate((int) substr($s, 5, 2), (int) substr($s, 8, 2), (int) substr($s, 0, 4))) {
            throw BenefitsAccess::invalid('date', (string) trans('benefits.catalog.date_invalid'));
        }

        return $s;
    }

    private function reload(string $id): \stdClass
    {
        $row = DB::table('benefit_enrollments')->where('id', $id)->first();
        if ($row === null) {
            throw BenefitsAccess::notFound();
        }

        return $row;
    }
}
