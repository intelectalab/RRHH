<?php

namespace App\Modules\Payroll\Application\Loans;

use App\Modules\Payroll\Application\PayrollEngine;
use App\Modules\Payroll\Domain\SalaryAdvanceStateMachine;
use App\Shared\Audit\AuditLogger;
use App\Shared\Exceptions\AyniException;
use App\Shared\Exceptions\InvalidTransitionException;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\OutboxService;
use App\Shared\Settings\ParameterResolver;
use App\Shared\Tenancy\TenancyScope;
use App\Shared\Time\AttendanceRecords;
use App\Shared\Time\LocalDate;
use App\Shared\Vigencia\EffectiveDated;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * PRE-2 · Adelantos (ME-22): programado (de quincena, de gratificación, extraordinario) o de sueldo sobre lo ya
 * devengado (RN-PRE-01, tope de la política de la organización). Se indica el periodo en que se descuenta
 * (AAAA-MM); si ese periodo ya está en aprobación o cerrado, se imputa al siguiente (RN-PRE-07). El descuento
 * es completo en ese periodo (RN-PRE-02) y entra como incidencia al calcular (PRE-3).
 *
 * PRE-4 · El adelanto de sueldo (earned_wage) se calcula sobre los días devengados: con el módulo de asistencia, las
 * faltas injustificadas del cálculo diario (ASI-8) no cuentan. La política vigente (advance_policies de la empresa o
 * de la organización; sin ella, los parámetros prestamos.*) fija el tope, el monto máximo, cuántos adelantos se
 * piden por periodo y si dentro de esos límites se aprueba solo (ME-22: «Sistema (cumple política)»).
 */
final class SalaryAdvances
{
    private const LOCKED_PERIOD = ['in_review', 'approved', 'closed', 'paid', 'accounted'];

    public function __construct(
        private readonly SalaryAdvanceStateMachine $machine,
        private readonly DeductionCapacity $capacity,
        private readonly PayrollEngine $engine,
        private readonly ParameterResolver $parameters,
        private readonly AuditLogger $audit,
        private readonly OutboxService $outbox,
        private readonly AttendanceRecords $attendance,
    ) {}

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function create(array $input, ?string $userId): array
    {
        $errors = [];
        $empId = $input['employment_id'] ?? null;
        $emp = is_string($empId) ? DB::table('employments')->where('id', $empId)->whereNull('deleted_at')->first(['id', 'status', 'probation_ends_on', 'hire_date', 'legal_entity_id']) : null;
        if ($emp === null) {
            $errors['employment_id'] = [(string) trans('validation.exists', ['attribute' => 'employment_id'])];
        }
        $amount = $input['amount'] ?? null;
        if (is_array($amount)) {
            $amount = $amount['amount'] ?? null;
        }
        if (! is_numeric($amount) || BigDecimal::of((string) $amount)->isLessThanOrEqualTo(0) || BigDecimal::of((string) $amount)->getScale() > 2) {
            $errors['amount'] = [(string) trans('payroll.loans.invalid_amount')];
        }
        $kind = $input['kind'] ?? 'scheduled_advance';
        if (! in_array($kind, ['scheduled_advance', 'earned_wage'], true)) {
            $errors['kind'] = [(string) trans('validation.in', ['attribute' => 'kind'])];
        }
        $channel = $input['channel'] ?? 'bank';
        if (! in_array($channel, ['bank', 'wallet'], true)) {
            $errors['channel'] = [(string) trans('validation.in', ['attribute' => 'channel'])];
        }
        $period = $input['period_code'] ?? LocalDate::today()->format('Y-m');
        if (! is_string($period) || preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $period) !== 1) {
            $errors['period_code'] = [(string) trans('payroll.provisions.invalid_period')];
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
        if (! in_array((string) $emp->status, ['active', 'suspended'], true)) {
            throw new AyniException('not_eligible', 422, (string) trans('payroll.loans.not_eligible'));
        }
        $this->capacity->assertEligible($emp);
        $amount = BigDecimal::of((string) $amount)->toScale(2);
        $moved = false;
        [$period, $periodId, $moved] = $this->targetPeriod((string) $emp->id, (string) $period);
        $earned = null;
        $auto = false;
        $policyId = null;
        if ($kind === 'earned_wage') {
            // RN-PRE-01 · Máximo: % de la política sobre el neto devengado a la fecha, menos lo ya otorgado en el periodo.
            $available = $this->available((string) $emp->id, (string) $emp->legal_entity_id, $period);
            $earned = $available['earned_to_date'];
            $policyId = $available['policy_id'];
            if (! in_array($channel, $available['channels'], true)) {
                throw ValidationException::withMessages(['channel' => [(string) trans('payroll.advances.channel_not_allowed')]]);
            }
            if ($available['requests_limit'] !== null && $available['requests_used'] >= $available['requests_limit']) {
                throw new AyniException('advance_frequency_exceeded', 422, (string) trans('payroll.advances.frequency_exceeded', ['count' => $available['requests_limit']]), [],
                    ['requests_used' => $available['requests_used'], 'requests_limit' => $available['requests_limit']]);
            }
            if ($amount->isGreaterThan(BigDecimal::of($available['available']['amount']))) {
                throw new AyniException('exceeds_available', 422, (string) trans('payroll.advances.exceeds_available'), [], ['available' => $available['available']]);
            }
            // PRE-4 · Dentro del tope y de la frecuencia, la política aprueba sola (ME-22: Sistema, cumple política).
            $auto = $available['auto_approval'];
        }

        return DB::transaction(function () use ($emp, $amount, $kind, $channel, $period, $periodId, $earned, $userId, $moved, $auto, $policyId): array {
            $currency = (string) (DB::table('legal_entities')->where('id', $emp->legal_entity_id)->value('currency') ?? 'PEN');
            $id = (string) DB::table('salary_advances')->insertGetId(['tenant_id' => TenancyScope::requireTenant(), 'employment_id' => $emp->id,
                'payroll_period_id' => $periodId, 'kind' => $kind, 'requested_amount' => (string) $amount, 'earned_to_date' => $earned === null ? null : $earned['amount'],
                'currency' => $currency, 'status' => 'requested', 'payout_channel' => $channel, 'period_code' => $period, 'requested_by_user_id' => $userId,
                'advance_policy_id' => $policyId]);
            $this->audit->record('salary_advance.requested', 'salary_advance', $id, null, ['amount' => (string) $amount, 'period_code' => $period, 'moved_to_next_period' => $moved]);
            if ($auto) {
                DB::table('salary_advances')->where('id', $id)->update(['status' => $this->machine->getNextState('requested', 'approve'),
                    'approved_amount' => (string) $amount, 'decided_at' => now(), 'decision_reason' => 'policy']);
                $this->audit->record('salary_advance.approve', 'salary_advance', $id, ['status' => 'requested'], ['status' => 'approved', 'approved_by' => 'policy']);
            }

            return $this->show($id) + ['moved_to_next_period' => $moved];
        });
    }

    /**
     * PRE-4 · Política de adelantos vigente: la de la empresa, si no la general de la organización (advance_policies);
     * sin ninguna, los parámetros de la organización (prestamos.*).
     *
     * @return array{policy_id: string|null, percentage: string|null, max_amount: string|null, requests_limit: int|null, auto_approval: bool, channels: list<string>}
     */
    public function policy(string $legalEntityId): array
    {
        $q = DB::table('advance_policies')->whereNull('deleted_at')
            ->where(fn ($w) => $w->whereNull('legal_entity_id')->orWhere('legal_entity_id', $legalEntityId));
        EffectiveDated::applyAsOf($q, LocalDate::string(), 'valid_from', 'valid_to');
        $p = $q->orderByRaw('legal_entity_id IS NULL')->first();
        $pct = $p->max_percentage_of_earned ?? $this->parameters->value('prestamos.adelanto_tope_pct_devengado', $legalEntityId);
        $limit = $p->max_requests_per_period ?? $this->parameters->value('prestamos.adelantos_por_periodo', $legalEntityId);
        $auto = $p !== null ? ! (bool) $p->requires_approval : (bool) ($this->parameters->value('prestamos.adelanto_aprobacion_automatica', $legalEntityId) ?? false);
        $channels = $p === null || $p->payout_channels === null ? ['bank', 'wallet']
            : array_values(array_filter(explode(',', trim((string) $p->payout_channels, '{}')), fn ($c) => in_array($c, ['bank', 'wallet'], true)));

        return ['policy_id' => $p === null ? null : (string) $p->id, 'percentage' => $pct === null ? null : (string) $pct,
            'max_amount' => $p?->max_amount === null ? null : (string) $p->max_amount, 'requests_limit' => $limit === null ? null : (int) $limit,
            'auto_approval' => $auto, 'channels' => $channels === [] ? ['bank'] : $channels];
    }

    /**
     * RN-PRE-07 · Periodo regular del grupo de la relación con ese código; si ya está en aprobación o cerrado, el
     * siguiente mes.
     *
     * @return array{0: string, 1: string|null, 2: bool}
     */
    private function targetPeriod(string $employmentId, string $period): array
    {
        $moved = false;
        for ($i = 0; $i < 12; $i++) {
            $p = $this->periodFor($employmentId, $period);
            if ($p === null || ! in_array((string) $p->status, self::LOCKED_PERIOD, true)) {
                return [$period, $p === null ? null : (string) $p->id, $moved];
            }
            $period = CarbonImmutable::parse($period.'-01')->addMonthNoOverflow()->format('Y-m');
            $moved = true;
        }

        return [$period, null, $moved];
    }

    public function periodFor(string $employmentId, string $period): ?\stdClass
    {
        [$y, $m] = array_map('intval', explode('-', $period));

        return DB::table('payroll_periods AS p')->join('payroll_group_members AS gm', 'gm.payroll_group_id', '=', 'p.payroll_group_id')
            ->where('gm.employment_id', $employmentId)->where('p.kind', 'regular')
            ->whereColumn('gm.valid_from', '<=', 'p.ends_on')->where(fn ($w) => $w->whereNull('gm.valid_to')->orWhereColumn('gm.valid_to', '>=', 'p.starts_on'))
            ->where('p.period_year', $y)->where('p.period_number', $m)->orderBy('p.starts_on')->first(['p.id', 'p.status']);
    }

    /**
     * Monto disponible para un adelanto de sueldo (RN-PRE-01, PRE-4): neto estimado de los días devengados del periodo
     * (sin las faltas injustificadas que calculó la asistencia) por el porcentaje de la política, con su monto máximo,
     * menos lo ya otorgado en el periodo. Si ya se pidieron los adelantos que permite la política, no queda disponible.
     *
     * @return array{period_code: string, earned_to_date: array{amount: string, currency: string}, percentage: string|null, granted: array{amount: string, currency: string}, available: array{amount: string, currency: string}, earned_days: int, elapsed_days: int, unjustified_absences: int, requests_used: int, requests_limit: int|null, auto_approval: bool, max_amount: array{amount: string, currency: string}|null, channels: list<string>, policy_id: string|null}
     */
    public function available(string $employmentId, string $legalEntityId, string $period): array
    {
        $start = CarbonImmutable::parse($period.'-01');
        $today = CarbonImmutable::now();
        $to = $today->isBefore($start) ? $start : ($today->isAfter($start->endOfMonth()) ? $start->endOfMonth() : $today);
        $zero = array_fill_keys(DeductionCapacity::DEDUCTION_CODES, ['amount' => '0']);
        $calc = $this->engine->calculate($employmentId, $start->toDateString(), $to->toDateString(), 'regular', null, [], $zero);
        $net = ($calc['result']['status'] ?? '') === 'calculated' ? BigDecimal::max(BigDecimal::of((string) $calc['result']['totals']['net']), BigDecimal::zero()) : BigDecimal::zero();
        $currency = (string) ($calc['context']['currency'] ?? 'PEN');
        // Días devengados: con asistencia, las faltas injustificadas del cálculo diario (ASI-8) no se adelantan.
        $elapsed = (int) $start->diffInDays($to) + 1;
        $absences = 0;
        if ($this->attendance->isActive()) {
            foreach ($this->attendance->days($employmentId, $start->toDateString(), $to->toDateString()) as $d) {
                if ($d['status'] === 'absent' && ! $d['absence_justified']) {
                    $absences++;
                }
            }
        }
        $earnedDays = max(0, $elapsed - $absences);
        if ($absences > 0) {
            $net = $net->multipliedBy($earnedDays)->dividedBy($elapsed, 2, RoundingMode::DOWN);
        }
        $policy = $this->policy($legalEntityId);
        $max = $policy['percentage'] === null ? BigDecimal::zero() : $net->multipliedBy(BigDecimal::of($policy['percentage']))->dividedBy(100, 2, RoundingMode::DOWN);
        if ($policy['max_amount'] !== null) {
            $max = BigDecimal::min($max, BigDecimal::of($policy['max_amount']));
        }
        $periodAdvances = DB::table('salary_advances')->where('employment_id', $employmentId)->whereNull('deleted_at')->where('period_code', $period)
            ->whereIn('status', ['requested', 'approved', 'paid', 'deducted']);
        $granted = BigDecimal::of((string) ((clone $periodAdvances)->sum(DB::raw('COALESCE(approved_amount, requested_amount)')) ?: '0'));
        $used = (clone $periodAdvances)->where('kind', 'earned_wage')->count();
        $available = BigDecimal::max($max->minus($granted), BigDecimal::zero());
        if ($policy['requests_limit'] !== null && $used >= $policy['requests_limit']) {
            $available = BigDecimal::zero();
        }

        return ['period_code' => $period, 'earned_to_date' => ['amount' => (string) $net->toScale(2), 'currency' => $currency], 'percentage' => $policy['percentage'],
            'granted' => ['amount' => (string) $granted->toScale(2), 'currency' => $currency], 'available' => ['amount' => (string) $available->toScale(2), 'currency' => $currency],
            'earned_days' => $earnedDays, 'elapsed_days' => $elapsed, 'unjustified_absences' => $absences, 'requests_used' => $used,
            'requests_limit' => $policy['requests_limit'], 'auto_approval' => $policy['auto_approval'],
            'max_amount' => $policy['max_amount'] === null ? null : ['amount' => (string) BigDecimal::of($policy['max_amount'])->toScale(2), 'currency' => $currency],
            'channels' => $policy['channels'], 'policy_id' => $policy['policy_id']];
    }

    /**
     * @return array<string, mixed>
     */
    public function transition(string $id, string $action, ?string $userId, ?string $reason, ?string $reference = null): array
    {
        return DB::transaction(function () use ($id, $action, $userId, $reason, $reference): array {
            $a = DB::table('salary_advances')->where('id', $id)->whereNull('deleted_at')->lockForUpdate()->first();
            if ($a === null) {
                throw new AyniException('not_found', 404, (string) trans('errors.not_found'));
            }
            if (! $this->machine->can((string) $a->status, $action) || $action === 'deduct') {
                throw new InvalidTransitionException((string) $a->status, $this->allowed((string) $a->status));
            }
            $next = $this->machine->getNextState((string) $a->status, $action);
            $extra = match ($action) {
                'approve' => ['approved_amount' => $a->requested_amount, 'decided_by_user_id' => $userId, 'decided_at' => now()],
                'reject' => ['decided_by_user_id' => $userId, 'decided_at' => now(), 'decision_reason' => $reason],
                'cancel' => ['decision_reason' => $reason],
                'pay' => ['paid_at' => now(), 'payment_reference' => $reference],
                default => [],
            };
            if ($action === 'pay') {
                // RN-PRE-07 · Si el periodo indicado ya se cerró o está en aprobación, el descuento pasa al siguiente.
                [$period, $periodId] = $this->targetPeriod((string) $a->employment_id, (string) $a->period_code);
                $extra += ['period_code' => $period, 'payroll_period_id' => $periodId];
            }
            DB::table('salary_advances')->where('id', $id)->update(['status' => $next] + $extra);
            $this->audit->record('salary_advance.'.$action, 'salary_advance', $id, ['status' => (string) $a->status], ['status' => $next] + array_intersect_key($extra, array_flip(['period_code', 'payment_reference'])), $reason);
            if ($action === 'pay') {
                $this->outbox->record(DomainEventTypes::ADVANCE_PAID, 'salary_advance', $id, ['advance_id' => $id, 'employment_id' => (string) $a->employment_id]);
            }

            return $this->show($id);
        });
    }

    /**
     * @return list<string>
     */
    public function allowed(string $status): array
    {
        return array_values(array_filter($this->machine->allowedActions($status), fn ($a) => $a !== 'deduct'));
    }

    /**
     * @return array<string, mixed>
     */
    public function show(string $id): array
    {
        $a = DB::table('salary_advances')->where('id', $id)->whereNull('deleted_at')->first();
        if ($a === null) {
            throw new AyniException('not_found', 404, (string) trans('errors.not_found'));
        }

        return $this->present($a);
    }

    /**
     * @return array<string, mixed>
     */
    public function present(\stdClass $a): array
    {
        $cur = (string) $a->currency;

        return array_filter(['id' => (string) $a->id, 'employment_id' => (string) $a->employment_id, 'kind' => (string) $a->kind,
            'amount' => ['amount' => (string) BigDecimal::of((string) ($a->approved_amount ?? $a->requested_amount))->toScale(2), 'currency' => $cur],
            'accrued_basis' => $a->earned_to_date === null ? null : ['amount' => (string) BigDecimal::of((string) $a->earned_to_date)->toScale(2), 'currency' => $cur],
            'channel' => (string) $a->payout_channel, 'period_code' => (string) $a->period_code,
            'payroll_period_id' => $a->payroll_period_id === null ? null : (string) $a->payroll_period_id, 'status' => (string) $a->status,
            'decision_reason' => $a->decision_reason, 'payment_reference' => $a->payment_reference,
            'paid_at' => $a->paid_at === null ? null : CarbonImmutable::parse((string) $a->paid_at)->toIso8601String(),
            // PRE-5 · Medio de pago y resultado de la billetera.
            'payout' => $a->payout_status === null ? null : ['status' => (string) $a->payout_status, 'provider' => $a->payout_provider,
                'account' => $a->payout_account_masked, 'external_id' => $a->payout_external_id, 'failure_reason' => $a->payout_failure_reason,
                'requested_at' => $a->payout_requested_at === null ? null : CarbonImmutable::parse((string) $a->payout_requested_at)->toIso8601String()],
            'approved_by_policy' => $a->decision_reason === 'policy' && $a->decided_by_user_id === null && $a->decided_at !== null,
            'allowed_actions' => $this->allowed((string) $a->status)], fn ($v, $k) => $v !== null || $k !== 'accrued_basis', ARRAY_FILTER_USE_BOTH);
    }

    /**
     * PRE-2 · Saldo pendiente del trabajador: préstamos vigentes y adelantos pagados que aún no se descuentan.
     *
     * @return array<string, mixed>
     */
    public function balance(string $employmentId): array
    {
        $currency = (string) (DB::table('employments AS e')->join('legal_entities AS le', 'le.id', '=', 'e.legal_entity_id')->where('e.id', $employmentId)->value('le.currency') ?? 'PEN');
        $loans = [];
        $loanTotal = BigDecimal::zero();
        foreach (DB::table('loans')->where('employment_id', $employmentId)->whereNull('deleted_at')->whereIn('status', ['disbursed', 'active'])->orderBy('disbursed_on')->get() as $l) {
            $next = DB::table('loan_installments')->where('loan_id', $l->id)->whereIn('status', ['pending', 'scheduled'])->orderBy('due_on')->first(['due_on', 'amount']);
            $loanTotal = $loanTotal->plus(BigDecimal::of((string) $l->balance));
            $loans[] = ['loan_id' => (string) $l->id, 'number' => (string) $l->number, 'status' => (string) $l->status,
                'balance' => ['amount' => (string) BigDecimal::of((string) $l->balance)->toScale(2), 'currency' => (string) $l->currency],
                'next_installment' => $next === null ? null : ['due_on' => substr((string) $next->due_on, 0, 10), 'amount' => ['amount' => (string) BigDecimal::of((string) $next->amount)->toScale(2), 'currency' => (string) $l->currency]]];
        }
        $advances = [];
        $advTotal = BigDecimal::zero();
        foreach (DB::table('salary_advances')->where('employment_id', $employmentId)->whereNull('deleted_at')->whereIn('status', ['approved', 'paid'])->orderBy('period_code')->get() as $a) {
            $amt = BigDecimal::of((string) ($a->approved_amount ?? $a->requested_amount));
            $advTotal = $advTotal->plus($amt);
            $advances[] = ['advance_id' => (string) $a->id, 'status' => (string) $a->status, 'period_code' => (string) $a->period_code, 'amount' => ['amount' => (string) $amt->toScale(2), 'currency' => (string) $a->currency]];
        }

        return ['employment_id' => $employmentId, 'loans' => $loans, 'advances' => $advances,
            'loans_balance' => ['amount' => (string) $loanTotal->toScale(2), 'currency' => $currency],
            'advances_pending' => ['amount' => (string) $advTotal->toScale(2), 'currency' => $currency],
            'total' => ['amount' => (string) $loanTotal->plus($advTotal)->toScale(2), 'currency' => $currency]];
    }
}
