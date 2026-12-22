<?php

namespace App\Modules\Payroll\Application\Loans;

use App\Modules\Payroll\Domain\LoanStateMachine;
use App\Shared\Audit\AuditLogger;
use App\Shared\Exceptions\AyniException;
use App\Shared\Exceptions\InvalidTransitionException;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\OutboxService;
use App\Shared\Tenancy\TenancyScope;
use App\Shared\Time\LocalDate;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * PRE-1 · Préstamo con cronograma (ME-21): solicitud, aprobación, desembolso con cronograma de cuotas (fecha,
 * periodo en que se descuenta y saldo), refinanciación enlazada (RN-PRE-08) y pago anticipado con registro.
 *
 * El cronograma reparte el capital en cuotas iguales (el redondeo va a la última) y, si se pactó una tasa mensual
 * de convenio, suma el interés sobre el saldo de cada mes. La tasa es un dato del préstamo, no un valor legal.
 */
final class Loans
{
    public function __construct(
        private readonly LoanStateMachine $machine,
        private readonly DeductionCapacity $capacity,
        private readonly AuditLogger $audit,
        private readonly OutboxService $outbox,
    ) {}

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function create(array $input, ?string $userId): array
    {
        $data = $this->validate($input, true);
        $emp = DB::table('employments')->where('id', $data['employment_id'])->whereNull('deleted_at')->first(['id', 'status', 'probation_ends_on', 'hire_date', 'legal_entity_id']);
        if ($emp === null || ! in_array((string) $emp->status, ['active', 'suspended'], true)) {
            throw ValidationException::withMessages(['employment_id' => [(string) trans('payroll.loans.not_eligible')]]);
        }
        // RN-PRE-06 · Antigüedad mínima de la política vigente y periodo de prueba.
        $this->capacity->assertEligible($emp);

        return DB::transaction(function () use ($data, $userId, $emp): array {
            $tenant = TenancyScope::requireTenant();
            $year = now()->format('Y');
            $seq = DB::table('loans')->where('number', 'like', "PR-{$year}-%")->count() + 1;
            $currency = (string) (DB::table('legal_entities')->where('id', $emp->legal_entity_id)->value('currency') ?? 'PEN');
            $id = (string) DB::table('loans')->insertGetId(['tenant_id' => $tenant, 'employment_id' => $data['employment_id'],
                'number' => sprintf('PR-%s-%05d', $year, $seq), 'principal' => $data['principal'], 'interest_rate' => $data['interest_rate'] ?? '0',
                'currency' => $currency, 'installments_count' => $data['installments_count'], 'first_due_on' => $data['first_due_on'],
                'status' => 'requested', 'balance' => $data['principal'], 'purpose' => $data['purpose'] ?? null, 'requested_by_user_id' => $userId]);
            $this->audit->record('loan.requested', 'loan', $id, null, ['principal' => $data['principal'], 'installments_count' => $data['installments_count']]);

            return $this->show($id);
        });
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function update(string $id, array $input): array
    {
        $data = $this->validate($input, false);

        return DB::transaction(function () use ($id, $data): array {
            $l = $this->lock($id);
            if ((string) $l->status !== 'requested') {
                throw new InvalidTransitionException((string) $l->status, $this->machine->allowedActions((string) $l->status));
            }
            unset($data['employment_id']);
            if (isset($data['principal'])) {
                $data['balance'] = $data['principal'];
            }
            DB::table('loans')->where('id', $id)->update($data);
            $this->audit->record('loan.updated', 'loan', $id, ['principal' => (string) $l->principal, 'installments_count' => (int) $l->installments_count], $data);

            return $this->show($id);
        });
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function validate(array $input, bool $creating): array
    {
        $errors = [];
        $out = [];
        if ($creating) {
            if (! is_string($input['employment_id'] ?? null) || ! DB::table('employments')->where('id', $input['employment_id'])->exists()) {
                $errors['employment_id'] = [(string) trans('validation.exists', ['attribute' => 'employment_id'])];
            } else {
                $out['employment_id'] = $input['employment_id'];
            }
        }
        $principal = $input['principal'] ?? null;
        if (is_array($principal)) {
            $principal = $principal['amount'] ?? null;
        }
        if ($principal !== null || $creating) {
            if (! is_numeric($principal) || BigDecimal::of((string) $principal)->isLessThanOrEqualTo(0) || BigDecimal::of((string) $principal)->getScale() > 2) {
                $errors['principal'] = [(string) trans('payroll.loans.invalid_amount')];
            } else {
                $out['principal'] = (string) BigDecimal::of((string) $principal)->toScale(2);
            }
        }
        $count = $input['installments'] ?? $input['installments_count'] ?? null;
        if ($count !== null || $creating) {
            if (! is_int($count) || $count < 1 || $count > 120) {
                $errors['installments'] = [(string) trans('payroll.loans.invalid_installments')];
            } else {
                $out['installments_count'] = $count;
            }
        }
        if (array_key_exists('interest_rate', $input)) {
            if (! is_numeric($input['interest_rate']) || BigDecimal::of((string) $input['interest_rate'])->isNegative() || BigDecimal::of((string) $input['interest_rate'])->isGreaterThan(100)) {
                $errors['interest_rate'] = [(string) trans('validation.numeric', ['attribute' => 'interest_rate'])];
            } else {
                $out['interest_rate'] = (string) $input['interest_rate'];
            }
        }
        if (array_key_exists('first_due_on', $input) || $creating) {
            $d = $input['first_due_on'] ?? null;
            if ($d === null) {
                $out['first_due_on'] = LocalDate::today()->addMonthNoOverflow()->endOfMonth()->toDateString();
            } elseif (! is_string($d) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) !== 1) {
                $errors['first_due_on'] = [(string) trans('validation.date', ['attribute' => 'first_due_on'])];
            } else {
                $out['first_due_on'] = $d;
            }
        }
        if (array_key_exists('purpose', $input)) {
            $out['purpose'] = is_string($input['purpose']) ? mb_substr(trim($input['purpose']), 0, 500) : null;
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $out;
    }

    /**
     * Transiciones simples de ME-21 (aprobar, rechazar, cancelar).
     *
     * @return array<string, mixed>
     */
    public function transition(string $id, string $action, ?string $userId, ?string $reason): array
    {
        return DB::transaction(function () use ($id, $action, $userId, $reason): array {
            $l = $this->lock($id);
            if (! $this->machine->can((string) $l->status, $action)) {
                throw new InvalidTransitionException((string) $l->status, $this->machine->allowedActions((string) $l->status));
            }
            if ($action === 'approve') {
                // RN-PRE-03 · Las cuotas no pueden superar la capacidad de descuento sobre el neto.
                $this->capacity->assertCapacity((string) $l->employment_id, $this->installmentAmount($l), $id);
            }
            $next = $this->machine->getNextState((string) $l->status, $action);
            $extra = match ($action) {
                'approve' => ['approved_by_user_id' => $userId],
                'reject', 'cancel' => ['closed_on' => LocalDate::string(), 'closed_reason' => $reason],
                default => [],
            };
            DB::table('loans')->where('id', $id)->update(['status' => $next] + $extra);
            $this->audit->record('loan.'.$action, 'loan', $id, ['status' => (string) $l->status], ['status' => $next], $reason);

            return $this->show($id);
        });
    }

    /**
     * Desembolso: genera el cronograma (cuotas con fecha y periodo de descuento).
     *
     * @return array<string, mixed>
     */
    public function disburse(string $id, ?string $disbursedOn): array
    {
        return DB::transaction(function () use ($id, $disbursedOn): array {
            $l = $this->lock($id);
            if (! $this->machine->can((string) $l->status, 'disburse')) {
                throw new InvalidTransitionException((string) $l->status, $this->machine->allowedActions((string) $l->status));
            }
            $this->schedule($id, BigDecimal::of((string) $l->principal), (int) $l->installments_count, (string) ($l->first_due_on ?? LocalDate::today()->endOfMonth()->toDateString()),
                BigDecimal::of((string) $l->interest_rate), (string) $l->currency);
            DB::table('loans')->where('id', $id)->update(['status' => 'disbursed', 'disbursed_on' => $disbursedOn ?? LocalDate::string(), 'balance' => (string) $l->principal]);
            $this->audit->record('loan.disburse', 'loan', $id, ['status' => (string) $l->status], ['status' => 'disbursed']);
            $this->outbox->record(DomainEventTypes::LOAN_DISBURSED, 'loan', $id, ['loan_id' => $id, 'employment_id' => (string) $l->employment_id]);

            return $this->show($id);
        });
    }

    private function schedule(string $loanId, BigDecimal $principal, int $count, string $firstDue, BigDecimal $rate, string $currency): void
    {
        $tenant = TenancyScope::requireTenant();
        $part = $principal->dividedBy($count, 2, RoundingMode::DOWN);
        $balance = $principal;
        $first = CarbonImmutable::parse($firstDue);
        for ($i = 1; $i <= $count; $i++) {
            $cap = $i === $count ? $balance : $part;
            $interest = $balance->multipliedBy($rate)->dividedBy(100, 2, RoundingMode::HALF_UP);
            DB::table('loan_installments')->insert(['tenant_id' => $tenant, 'loan_id' => $loanId, 'installment_number' => $i,
                'due_on' => $first->addMonthsNoOverflow($i - 1)->toDateString(), 'amount' => (string) $cap->plus($interest),
                'principal_part' => (string) $cap, 'interest_part' => (string) $interest, 'currency' => $currency, 'status' => 'pending']);
            $balance = $balance->minus($cap);
        }
    }

    /**
     * RN-PRE-08 · Refinanciación: cierra el cronograma pendiente y crea un préstamo nuevo enlazado por el saldo.
     *
     * @return array<string, mixed>
     */
    public function refinance(string $id, int $installments, ?string $firstDueOn, ?string $reason, ?string $userId): array
    {
        if ($installments < 1 || $installments > 120) {
            throw ValidationException::withMessages(['installments' => [(string) trans('payroll.loans.invalid_installments')]]);
        }

        return DB::transaction(function () use ($id, $installments, $firstDueOn, $reason, $userId): array {
            $l = $this->lock($id);
            if (! $this->machine->can((string) $l->status, 'refinance')) {
                throw new InvalidTransitionException((string) $l->status, $this->machine->allowedActions((string) $l->status));
            }
            $this->assertNoScheduled($id);
            $balance = BigDecimal::of((string) $l->balance);
            DB::table('loan_installments')->where('loan_id', $id)->where('status', 'pending')->update(['status' => 'cancelled', 'notes' => (string) trans('payroll.loans.refinanced_note')]);
            DB::table('loans')->where('id', $id)->update(['status' => 'refinanced', 'closed_on' => LocalDate::string(), 'closed_reason' => $reason]);
            $tenant = TenancyScope::requireTenant();
            $year = now()->format('Y');
            $seq = DB::table('loans')->where('number', 'like', "PR-{$year}-%")->count() + 1;
            $first = $firstDueOn ?? LocalDate::today()->addMonthNoOverflow()->endOfMonth()->toDateString();
            $newId = (string) DB::table('loans')->insertGetId(['tenant_id' => $tenant, 'employment_id' => $l->employment_id,
                'number' => sprintf('PR-%s-%05d', $year, $seq), 'principal' => (string) $balance, 'interest_rate' => $l->interest_rate, 'currency' => $l->currency,
                'installments_count' => $installments, 'first_due_on' => $first, 'status' => 'disbursed', 'balance' => (string) $balance,
                'purpose' => $l->purpose, 'requested_by_user_id' => $userId, 'approved_by_user_id' => $userId, 'disbursed_on' => LocalDate::string(),
                'refinanced_from_loan_id' => $id, 'payroll_concept_id' => $l->payroll_concept_id]);
            $this->schedule($newId, $balance, $installments, $first, BigDecimal::of((string) $l->interest_rate), (string) $l->currency);
            $this->audit->record('loan.refinance', 'loan', $id, ['status' => (string) $l->status, 'balance' => (string) $balance], ['status' => 'refinanced', 'new_loan_id' => $newId], $reason);
            $this->audit->record('loan.created_by_refinance', 'loan', $newId, null, ['refinanced_from_loan_id' => $id, 'principal' => (string) $balance, 'installments_count' => $installments], $reason);

            return $this->show($newId);
        });
    }

    /**
     * Pago anticipado total con registro: las cuotas pendientes quedan pagadas directamente y el préstamo pagado.
     *
     * @return array<string, mixed>
     */
    public function prepay(string $id, ?string $reference, ?string $reason): array
    {
        return DB::transaction(function () use ($id, $reference, $reason): array {
            $l = $this->lock($id);
            if (! $this->machine->can((string) $l->status, 'prepay')) {
                throw new InvalidTransitionException((string) $l->status, $this->machine->allowedActions((string) $l->status));
            }
            $this->assertNoScheduled($id);
            $note = trim((string) trans('payroll.loans.prepaid_note').' '.($reference ?? ''));
            DB::table('loan_installments')->where('loan_id', $id)->where('status', 'pending')->update(['status' => 'paid_direct', 'deducted_amount' => DB::raw('principal_part'), 'notes' => $note]);
            DB::table('loans')->where('id', $id)->update(['status' => 'paid', 'balance' => '0', 'closed_on' => LocalDate::string(), 'closed_reason' => $reason ?? $reference]);
            $this->audit->record('loan.prepay', 'loan', $id, ['status' => (string) $l->status, 'balance' => (string) $l->balance], ['status' => 'paid', 'balance' => '0', 'reference' => $reference], $reason);
            $this->outbox->record(DomainEventTypes::LOAN_PAID_OFF, 'loan', $id, ['loan_id' => $id, 'employment_id' => (string) $l->employment_id]);

            return $this->show($id);
        });
    }

    /** Una cuota ya programada en un periodo abierto debe descontarse o anularse antes de cambiar el préstamo. */
    private function assertNoScheduled(string $id): void
    {
        if (DB::table('loan_installments')->where('loan_id', $id)->where('status', 'scheduled')->exists()) {
            throw new AyniException('installment_scheduled', 409, (string) trans('payroll.loans.installment_scheduled'));
        }
    }

    private function installmentAmount(\stdClass $l): BigDecimal
    {
        $count = max(1, (int) $l->installments_count);

        return BigDecimal::of((string) $l->principal)->dividedBy($count, 2, RoundingMode::UP)
            ->plus(BigDecimal::of((string) $l->principal)->multipliedBy(BigDecimal::of((string) $l->interest_rate))->dividedBy(100, 2, RoundingMode::HALF_UP));
    }

    private function lock(string $id): \stdClass
    {
        $l = DB::table('loans')->where('id', $id)->whereNull('deleted_at')->lockForUpdate()->first();
        if ($l === null) {
            throw new AyniException('not_found', 404, (string) trans('errors.not_found'));
        }

        return $l;
    }

    /**
     * @return array<string, mixed>
     */
    public function show(string $id): array
    {
        $l = DB::table('loans AS l')->join('employments AS e', 'e.id', '=', 'l.employment_id')->join('people AS p', 'p.id', '=', 'e.person_id')
            ->where('l.id', $id)->whereNull('l.deleted_at')->first(['l.*', 'p.first_names', 'p.paternal_surname']);
        if ($l === null) {
            throw new AyniException('not_found', 404, (string) trans('errors.not_found'));
        }

        return $this->present($l, true);
    }

    /**
     * @return array<string, mixed>
     */
    public function present(\stdClass $l, bool $withSchedule): array
    {
        $cur = (string) $l->currency;
        $out = [
            'id' => (string) $l->id, 'employment_id' => (string) $l->employment_id, 'number' => (string) $l->number,
            'employee_name' => trim(($l->first_names ?? '').' '.($l->paternal_surname ?? '')),
            'principal' => ['amount' => (string) BigDecimal::of((string) $l->principal)->toScale(2), 'currency' => $cur],
            'interest_rate' => (string) $l->interest_rate, 'installments' => (int) $l->installments_count,
            'first_due_on' => $l->first_due_on === null ? null : substr((string) $l->first_due_on, 0, 10), 'purpose' => $l->purpose,
            'balance' => ['amount' => (string) BigDecimal::of((string) ($l->balance ?? '0'))->toScale(2), 'currency' => $cur],
            'status' => (string) $l->status, 'refinanced_from_loan_id' => $l->refinanced_from_loan_id === null ? null : (string) $l->refinanced_from_loan_id,
            'disbursed_on' => $l->disbursed_on === null ? null : substr((string) $l->disbursed_on, 0, 10),
            'closed_on' => $l->closed_on === null ? null : substr((string) $l->closed_on, 0, 10), 'closed_reason' => $l->closed_reason,
            'allowed_actions' => $this->machine->allowedActions((string) $l->status),
        ];
        if ($withSchedule) {
            $periodIds = DB::table('loan_installments')->where('loan_id', $l->id)->whereNotNull('payroll_period_id')->pluck('payroll_period_id')->all();
            $periods = DB::table('payroll_periods')->whereIn('id', $periodIds)->get(['id', 'period_year', 'period_number'])
                ->mapWithKeys(fn ($p) => [(string) $p->id => sprintf('%04d-%02d', (int) $p->period_year, (int) $p->period_number)]);
            $balance = BigDecimal::of((string) $l->principal);
            $schedule = [];
            foreach (DB::table('loan_installments')->where('loan_id', $l->id)->orderBy('installment_number')->get() as $i) {
                // Saldo proyectado: capital menos el capital de las cuotas hasta esta (las anuladas no cuentan).
                if ((string) $i->status !== 'cancelled' && (string) $i->status !== 'skipped') {
                    $balance = $balance->minus(BigDecimal::of((string) ($i->principal_part ?? $i->amount)));
                }
                $schedule[] = ['id' => (string) $i->id, 'installment_number' => (int) $i->installment_number, 'due_on' => substr((string) $i->due_on, 0, 10),
                    'period' => $i->payroll_period_id !== null ? ($periods[$i->payroll_period_id] ?? null) : substr((string) $i->due_on, 0, 7),
                    'payroll_period_id' => $i->payroll_period_id === null ? null : (string) $i->payroll_period_id,
                    'amount' => ['amount' => (string) BigDecimal::of((string) $i->amount)->toScale(2), 'currency' => $cur],
                    'principal_part' => ['amount' => (string) BigDecimal::of((string) ($i->principal_part ?? $i->amount))->toScale(2), 'currency' => $cur],
                    'interest_part' => ['amount' => (string) BigDecimal::of((string) ($i->interest_part ?? '0'))->toScale(2), 'currency' => $cur],
                    'deducted_amount' => $i->deducted_amount === null ? null : ['amount' => (string) BigDecimal::of((string) $i->deducted_amount)->toScale(2), 'currency' => $cur],
                    'status' => (string) $i->status, 'rescheduled_from_installment_id' => $i->rescheduled_from_installment_id === null ? null : (string) $i->rescheduled_from_installment_id,
                    'notes' => $i->notes, 'balance_after' => ['amount' => (string) $balance->toScale(2), 'currency' => $cur]];
            }
            $out['schedule'] = $schedule;
        }

        return $out;
    }
}
