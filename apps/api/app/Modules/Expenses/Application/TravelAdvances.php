<?php

namespace App\Modules\Expenses\Application;

use App\Modules\Expenses\Domain\TravelAdvanceStateMachine as M;
use App\Shared\Audit\AuditLogger;
use App\Shared\Exceptions\AyniException;
use App\Shared\Labor\MasterData;
use App\Shared\Notifications\Notifier;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\OutboxService;
use App\Shared\Settings\ParameterResolver;
use App\Shared\Tenancy\TenancyScope;
use App\Shared\Time\LocalDate;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * GAS-4 · Solicitud de viáticos con monto sugerido por la política y anticipo (ME-33) · GAS-5 · Rendición, saldo y plazo.
 *
 *  - El monto sugerido sale de los topes por día y por viaje de las categorías de viático de la política vigente, para
 *    el puesto y nivel vigentes y la zona de destino. El tope diario referencial legal es un parámetro «por validar».
 *  - El anticipo entregado es saldo por rendir del colaborador; vence a los días de la política (o del parámetro
 *    gastos.dias_para_rendir) desde el fin del viaje. Vencido, se avisa al colaborador y a su jefe y, si el parámetro
 *    gastos.bloquear_anticipos_vencidos lo indica, no se aceptan anticipos nuevos (RN-GAS-05).
 *  - La rendición es un informe de gastos vinculado al viaje; al aprobarlo finanzas se calcula el saldo: por devolver
 *    (devolución o descuento autorizado por el trabajador, RN-GAS-06), a favor (lo reembolsa el informe) o cero.
 */
final class TravelAdvances
{
    public function __construct(
        private readonly ExpensesAccess $access,
        private readonly ExpensePolicies $policies,
        private readonly M $machine,
        private readonly MasterData $master,
        private readonly ParameterResolver $parameters,
        private readonly AuditLogger $audit,
        private readonly OutboxService $outbox,
        private readonly Notifier $notifier,
    ) {}

    /**
     * @param  array<string, string>  $filters
     * @return list<array<string, mixed>>
     */
    public function list(string $userId, array $filters): array
    {
        $q = DB::table('expense_advances');
        $this->access->applyScope($q, $userId, 'expenses.advances.view', 'employment_id', true);
        foreach (['status', 'employment_id'] as $f) {
            if (isset($filters[$f])) {
                $q->where($f, $filters[$f]);
            }
        }
        $queue = $filters['queue'] ?? null;
        if ($queue === 'mine') {
            $q->whereIn('employment_id', $this->access->ownEmployments($userId));
        } elseif ($queue === 'approval') {
            $q->where('status', 'requested')->whereNotIn('employment_id', $this->access->ownEmployments($userId));
        } elseif ($queue === 'delivery') {
            $q->where('status', 'approved');
        } elseif ($queue === 'settlement') {
            $q->whereIn('status', ['pending_settlement', 'overdue', 'settled']);
        }

        return array_values($q->orderByDesc('created_at')->limit(500)->get()->map(fn (\stdClass $a): array => $this->present($a, $userId))->all());
    }

    /** @return array<string, mixed> */
    public function show(string $userId, string $id): array
    {
        return $this->present($this->visible($userId, $id, 'expenses.advances.view'), $userId);
    }

    /**
     * Monto sugerido para un viaje (no crea nada).
     *
     * @param  array<string, mixed>  $in
     * @return array<string, mixed>
     */
    public function simulate(string $userId, array $in): array
    {
        [$employment, $from, $to, $zone] = $this->tripInput($userId, $in);

        return $this->suggestion($employment, $from, $to, $zone);
    }

    /**
     * @param  array<string, mixed>  $in
     * @return array<string, mixed>
     */
    public function create(string $userId, array $in): array
    {
        [$employment, $from, $to, $zone] = $this->tripInput($userId, $in);
        foreach (['purpose', 'destination'] as $f) {
            if (! is_string($in[$f] ?? null) || trim($in[$f]) === '') {
                throw ExpensesAccess::invalid($f, (string) trans('expenses.validation.required', ['field' => $f]));
            }
        }
        // RN-GAS-05 · Con anticipos vencidos sin rendir no se aceptan anticipos nuevos (si la organización lo decide).
        $pos = $this->policies->positionOf($employment, $from);
        if ((bool) ($this->parameters->value('gastos.bloquear_anticipos_vencidos', $pos['legal_entity_id']) ?? true)
            && DB::table('expense_advances')->where('employment_id', $employment)->where('status', 'overdue')->exists()) {
            throw ExpensesAccess::conflict('overdue_advances', (string) trans('expenses.advances.overdue_block'));
        }
        $s = $this->suggestion($employment, $from, $to, $zone);
        $currency = (string) $s['currency'];
        $amount = $s['suggested']['amount'];
        if (array_key_exists('amount', $in) && $in['amount'] !== null) {
            $m = $in['amount'];
            $raw = is_array($m) ? ($m['amount'] ?? null) : null;
            if (! is_scalar($raw) || ! is_numeric((string) $raw) || ! BigDecimal::of((string) $raw)->isPositive()) {
                throw ExpensesAccess::invalid('amount', (string) trans('expenses.validation.money'));
            }
            if (is_string($m['currency'] ?? null) && $m['currency'] !== $currency) {
                throw ExpensesAccess::invalid('amount', (string) trans('expenses.advances.currency_mismatch', ['currency' => $currency]));
            }
            $amount = (string) BigDecimal::of((string) $raw)->toScale(2, RoundingMode::HALF_UP);
        }
        if (! BigDecimal::of($amount)->isPositive()) {
            throw ExpensesAccess::invalid('amount', (string) trans('expenses.advances.amount_required'));
        }
        $assignment = $this->master->at($employment, $from);
        $manager = $this->master->managerAt($employment, LocalDate::string());

        return DB::transaction(function () use ($in, $employment, $from, $to, $zone, $s, $currency, $amount, $assignment, $manager, $userId): array {
            $tenant = TenancyScope::requireTenant();
            $travel = (string) DB::table('travel_requests')->insertGetId([
                'tenant_id' => $tenant, 'employment_id' => $employment, 'purpose' => mb_substr(trim((string) $in['purpose']), 0, 500),
                'destination' => mb_substr(trim((string) $in['destination']), 0, 200), 'destination_zone' => $zone, 'starts_on' => $from, 'ends_on' => $to,
                'days' => $s['days'], 'suggested_amount' => $s['suggested']['amount'], 'estimated_amount' => $s['suggested']['amount'], 'advance_amount' => $amount,
                'currency' => $currency, 'expense_policy_id' => $s['expense_policy_id'], 'cost_center_id' => $assignment['cost_center_id'] ?? null, 'status' => 'pending',
            ]);
            $id = (string) DB::table('expense_advances')->insertGetId(['tenant_id' => $tenant, 'employment_id' => $employment, 'travel_request_id' => $travel,
                'amount' => $amount, 'currency' => $currency, 'status' => 'requested', 'settled_amount' => '0']);
            $this->audit->record('travel_advance.requested', 'expense_advance', $id, null, ['travel_request_id' => $travel, 'amount' => $amount, 'currency' => $currency,
                'suggested' => $s['suggested']['amount'], 'starts_on' => $from, 'ends_on' => $to]);
            if ($manager !== null) {
                $this->notifier->notify('advance.requested', $this->access->usersOf($manager), ['employee' => $this->employeeName($employment),
                    'destination' => trim((string) $in['destination'])], 'expense_advance', $id);
            }

            return $this->present($this->find($id), $userId);
        });
    }

    /** @return array<string, mixed> */
    public function approve(string $userId, string $id, ?string $comment): array
    {
        $a = $this->decidable($userId, $id, 'expenses.advances.approve');
        $next = $this->machine->getNextState((string) $a->status, M::APPROVE);

        return DB::transaction(function () use ($a, $next, $comment, $userId): array {
            DB::table('expense_advances')->where('id', $a->id)->update(['status' => $next, 'approved_by_user_id' => $userId, 'approved_at' => now(), 'decision_reason' => $comment, 'updated_at' => now()]);
            DB::table('travel_requests')->where('id', $a->travel_request_id)->update(['status' => 'approved', 'updated_at' => now()]);
            $this->audit->record('travel_advance.approved', 'expense_advance', (string) $a->id, ['status' => (string) $a->status], ['status' => $next], $comment);
            $this->notifyEmployee($a, 'approved');

            return $this->present($this->find((string) $a->id), $userId);
        });
    }

    /** @return array<string, mixed> */
    public function reject(string $userId, string $id, ?string $reason): array
    {
        $a = $this->decidable($userId, $id, 'expenses.advances.reject');
        $next = $this->machine->getNextState((string) $a->status, M::REJECT);
        if ($reason === null) {
            throw ExpensesAccess::invalid('reason', (string) trans('expenses.validation.reason_required'));
        }

        return DB::transaction(function () use ($a, $next, $reason, $userId): array {
            DB::table('expense_advances')->where('id', $a->id)->update(['status' => $next, 'approved_by_user_id' => $userId, 'approved_at' => now(), 'decision_reason' => $reason, 'updated_at' => now()]);
            DB::table('travel_requests')->where('id', $a->travel_request_id)->update(['status' => 'rejected', 'updated_at' => now()]);
            $this->audit->record('travel_advance.rejected', 'expense_advance', (string) $a->id, ['status' => (string) $a->status], ['status' => $next], $reason);
            $this->notifyEmployee($a, 'rejected');

            return $this->present($this->find((string) $a->id), $userId);
        });
    }

    /**
     * Entrega del anticipo: queda como saldo por rendir.
     *
     * @return array<string, mixed>
     */
    public function deliver(string $userId, string $id, ?string $paidOn): array
    {
        $a = $this->decidable($userId, $id, 'expenses.advances.mark_paid');
        $next = $this->machine->getNextState((string) $a->status, M::DELIVER);
        $date = $paidOn ?? LocalDate::string();
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1) {
            throw ExpensesAccess::invalid('paid_on', (string) trans('expenses.validation.date'));
        }
        $travel = DB::table('travel_requests')->where('id', $a->travel_request_id)->first();
        $due = $this->dueOn($a, $travel);

        return DB::transaction(function () use ($a, $next, $date, $due, $userId): array {
            DB::table('expense_advances')->where('id', $a->id)->update(['status' => $next, 'paid_on' => $date, 'paid_by_user_id' => $userId, 'due_on' => $due, 'updated_at' => now()]);
            DB::table('travel_requests')->where('id', $a->travel_request_id)->update(['status' => 'advanced', 'updated_at' => now()]);
            $this->audit->record('travel_advance.delivered', 'expense_advance', (string) $a->id, ['status' => (string) $a->status], ['status' => $next, 'paid_on' => $date, 'due_on' => $due]);
            $this->outbox->record(DomainEventTypes::TRAVEL_ADVANCE_GRANTED, 'expense_advance', (string) $a->id, ['advance_id' => (string) $a->id,
                'employment_id' => (string) $a->employment_id, 'amount' => ['amount' => (string) $a->amount, 'currency' => (string) $a->currency], 'due_on' => $due]);
            $this->notifyEmployee($a, 'delivered');

            return $this->present($this->find((string) $a->id), $userId);
        });
    }

    /**
     * RN-GAS-06 · El trabajador autoriza descontar por planilla el saldo por devolver.
     *
     * @return array<string, mixed>
     */
    public function authorizeDeduction(string $userId, string $id): array
    {
        $a = $this->find($id);
        if (! in_array((string) $a->employment_id, $this->access->ownEmployments($userId), true)) {
            throw ExpensesAccess::notFound();
        }
        if ($a->status !== 'settled' || $a->settlement_outcome !== 'return_to_company' || $a->deduction_authorized_at !== null) {
            throw new AyniException('invalid_transition', 409, (string) trans('expenses.advances.deduction_not_applicable'));
        }

        return DB::transaction(function () use ($a, $userId): array {
            DB::table('expense_advances')->where('id', $a->id)->update(['deduction_authorized_at' => now(), 'updated_at' => now()]);
            $this->audit->record('travel_advance.deduction_authorized', 'expense_advance', (string) $a->id, null,
                ['balance' => (string) $a->balance, 'currency' => (string) $a->currency, 'authorized_by' => $userId]);

            return $this->present($this->find((string) $a->id), $userId);
        });
    }

    /**
     * Cierre del anticipo con el saldo resuelto (devuelto, descontado o reembolsado).
     *
     * @return array<string, mixed>
     */
    public function close(string $userId, string $id, ?string $resolution, ?string $reason): array
    {
        $a = $this->visible($userId, $id, 'expenses.advances.mark_paid');
        $next = $this->machine->getNextState((string) $a->status, M::CLOSE);
        $resolution ??= match ($a->settlement_outcome) {
            'return_to_company' => $a->deduction_authorized_at !== null ? 'deducted' : null,
            'reimburse_employee' => 'reimbursed',
            default => 'none',
        };
        if (! in_array($resolution, ['returned', 'deducted', 'reimbursed', 'none'], true)) {
            throw ExpensesAccess::invalid('resolution', (string) trans('expenses.advances.resolution_required'));
        }
        if ($resolution === 'deducted' && $a->deduction_authorized_at === null) {
            throw ExpensesAccess::conflict('deduction_not_authorized', (string) trans('expenses.advances.deduction_not_authorized'));
        }
        if ($resolution === 'reimbursed' && DB::table('expense_reports')->where('id', $a->expense_report_id)->value('status') !== 'paid') {
            throw ExpensesAccess::conflict('reimbursement_pending', (string) trans('expenses.advances.reimbursement_pending'));
        }

        return DB::transaction(function () use ($a, $next, $resolution, $reason, $userId): array {
            DB::table('expense_advances')->where('id', $a->id)->update(['status' => $next, 'closed_at' => now(), 'updated_at' => now()]);
            DB::table('travel_requests')->where('id', $a->travel_request_id)->update(['status' => 'settled', 'updated_at' => now()]);
            $this->audit->record('travel_advance.closed', 'expense_advance', (string) $a->id, ['status' => (string) $a->status], ['status' => $next, 'resolution' => $resolution], $reason);
            $this->outbox->record(DomainEventTypes::TRAVEL_ADVANCE_CLOSED, 'expense_advance', (string) $a->id, ['advance_id' => (string) $a->id,
                'employment_id' => (string) $a->employment_id, 'resolution' => $resolution]);
            if ($resolution === 'deducted') {
                // RN-GAS-06 · Descuento autorizado: lo consume la planilla como incidencia del periodo abierto.
                $this->outbox->record(DomainEventTypes::TRAVEL_ADVANCE_SETTLED, 'expense_advance', (string) $a->id, ['advance_id' => (string) $a->id,
                    'employment_id' => (string) $a->employment_id, 'balance' => ['amount' => (string) $a->balance, 'currency' => (string) $a->currency],
                    'outcome' => 'payroll_deduction']);
            }

            return $this->present($this->find((string) $a->id), $userId);
        });
    }

    /** GAS-5 · Rendición aprobada por finanzas: saldo y resultado. Dentro de la transacción. */
    public function settleWith(\stdClass $a, \stdClass $report): void
    {
        $next = $this->machine->getNextState((string) $a->status, M::SETTLE);
        $eligible = BigDecimal::of((string) (DB::table('expense_items')->where('expense_report_id', $report->id)->where('is_reimbursable', true)->sum('reimbursable_amount')));
        $balance = BigDecimal::of((string) $a->amount)->minus($eligible)->toScale(2, RoundingMode::HALF_UP);
        $outcome = $balance->isPositive() ? 'return_to_company' : ($balance->isNegative() ? 'reimburse_employee' : 'none');
        DB::table('expense_advances')->where('id', $a->id)->update(['status' => $next, 'settled_amount' => (string) $eligible->toScale(2, RoundingMode::HALF_UP),
            'balance' => (string) $balance, 'settlement_outcome' => $outcome, 'expense_report_id' => $report->id, 'updated_at' => now()]);
        $this->audit->record('travel_advance.settled', 'expense_advance', (string) $a->id, ['status' => (string) $a->status],
            ['status' => $next, 'balance' => (string) $balance, 'outcome' => $outcome, 'expense_report_id' => (string) $report->id]);
        $this->outbox->record(DomainEventTypes::TRAVEL_ADVANCE_SETTLED, 'expense_advance', (string) $a->id, ['advance_id' => (string) $a->id,
            'employment_id' => (string) $a->employment_id, 'balance' => ['amount' => (string) $balance, 'currency' => (string) $a->currency], 'outcome' => $outcome]);
    }

    /**
     * Tarea diaria: viaje terminado → por rendir; plazo vencido → vencido con aviso al colaborador y a su jefe.
     */
    public function sweep(): int
    {
        $today = LocalDate::string();
        $count = 0;
        $rows = DB::table('expense_advances as a')->join('travel_requests as t', 't.id', '=', 'a.travel_request_id')
            ->whereIn('a.status', ['paid', 'pending_settlement'])->get(['a.*', 't.ends_on as trip_ends_on']);
        foreach ($rows as $a) {
            DB::transaction(function () use ($a, $today, &$count): void {
                $status = (string) $a->status;
                if ($status === 'paid' && substr((string) $a->trip_ends_on, 0, 10) < $today) {
                    $status = $this->machine->getNextState($status, M::START_SETTLEMENT);
                    DB::table('expense_advances')->where('id', $a->id)->update(['status' => $status, 'updated_at' => now()]);
                    $this->audit->record('travel_advance.pending_settlement', 'expense_advance', (string) $a->id, ['status' => 'paid'], ['status' => $status]);
                    $count++;
                }
                if ($status === 'pending_settlement' && $a->due_on !== null && substr((string) $a->due_on, 0, 10) < $today) {
                    $next = $this->machine->getNextState($status, M::EXPIRE);
                    DB::table('expense_advances')->where('id', $a->id)->update(['status' => $next, 'overdue_notified_at' => now(), 'updated_at' => now()]);
                    $this->audit->record('travel_advance.overdue', 'expense_advance', (string) $a->id, ['status' => $status], ['status' => $next]);
                    $this->outbox->record(DomainEventTypes::TRAVEL_ADVANCE_OVERDUE, 'expense_advance', (string) $a->id, ['advance_id' => (string) $a->id,
                        'employment_id' => (string) $a->employment_id, 'due_on' => substr((string) $a->due_on, 0, 10)]);
                    $manager = $this->master->managerAt((string) $a->employment_id, $today);
                    $users = array_values(array_unique(array_merge($this->access->usersOf((string) $a->employment_id), $manager === null ? [] : $this->access->usersOf($manager))));
                    $this->notifier->notify('advance.overdue', $users, ['employee' => $this->employeeName((string) $a->employment_id),
                        'date' => substr((string) $a->due_on, 0, 10)], 'expense_advance', (string) $a->id);
                    $count++;
                }
            });
        }

        return $count;
    }

    // ---------------------------------------------------------------- presentación y apoyo

    /** @return array<string, mixed> */
    public function present(\stdClass $a, ?string $userId = null): array
    {
        $t = DB::table('travel_requests')->where('id', $a->travel_request_id)->first();
        $cur = (string) $a->currency;
        $money = fn ($v) => $v === null ? null : ['amount' => (string) BigDecimal::of((string) $v)->toScale(2), 'currency' => $cur];
        $own = $userId !== null && in_array((string) $a->employment_id, $this->access->ownEmployments($userId), true);
        $actions = array_values(array_filter($this->machine->allowedActions((string) $a->status),
            fn (string $x): bool => in_array($x, [M::APPROVE, M::REJECT, M::DELIVER, M::CLOSE], true) && ! $own));
        if ($own && $a->status === 'settled' && $a->settlement_outcome === 'return_to_company' && $a->deduction_authorized_at === null) {
            $actions[] = 'authorize_deduction';
        }
        $report = $a->expense_report_id ?? ($t === null ? null : DB::table('expense_reports')->where('travel_request_id', $t->id)->whereNull('deleted_at')->whereNotIn('status', ['cancelled', 'rejected'])->value('id'));

        return array_filter([
            'id' => (string) $a->id, 'employment_id' => (string) $a->employment_id, 'employee_name' => $this->employeeName((string) $a->employment_id),
            'status' => (string) $a->status, 'amount' => $money($a->amount), 'currency' => $cur,
            'travel_request_id' => $t === null ? null : (string) $t->id, 'purpose' => $t->purpose ?? null, 'destination' => $t->destination ?? null,
            'destination_zone' => $t->destination_zone ?? null, 'starts_on' => $t === null ? null : substr((string) $t->starts_on, 0, 10),
            'ends_on' => $t === null ? null : substr((string) $t->ends_on, 0, 10), 'days' => $t?->days === null ? null : (int) $t->days,
            'suggested' => $t === null ? null : $money($t->suggested_amount), 'paid_on' => $a->paid_on === null ? null : substr((string) $a->paid_on, 0, 10),
            'due_on' => $a->due_on === null ? null : substr((string) $a->due_on, 0, 10), 'settled' => $money($a->settled_amount), 'balance' => $money($a->balance),
            'settlement_outcome' => $a->settlement_outcome, 'deduction_authorized_at' => $a->deduction_authorized_at === null ? null : (string) $a->deduction_authorized_at,
            'expense_report_id' => $report === null ? null : (string) $report, 'decision_reason' => $a->decision_reason,
            'closed_at' => $a->closed_at === null ? null : (string) $a->closed_at,
            'allowed_actions' => array_map(fn (string $x): string => str_replace('_', '-', $x), $actions),
        ], fn ($v) => $v !== null);
    }

    public function find(string $id): \stdClass
    {
        $a = DB::table('expense_advances')->where('id', $id)->first();
        if ($a === null) {
            throw ExpensesAccess::notFound();
        }

        return $a;
    }

    private function visible(string $userId, string $id, string $permission): \stdClass
    {
        $a = $this->find($id);
        $own = in_array((string) $a->employment_id, $this->access->ownEmployments($userId), true);
        if (! ($permission === 'expenses.advances.view' && $own) && ! $this->access->reaches($userId, $permission, (string) $a->employment_id)) {
            throw ExpensesAccess::notFound();
        }

        return $a;
    }

    private function decidable(string $userId, string $id, string $permission): \stdClass
    {
        $a = $this->find($id);
        if (in_array((string) $a->employment_id, $this->access->ownEmployments($userId), true)) {
            if (! $this->access->has($userId, $permission)) {
                throw ExpensesAccess::notFound();
            }
            throw ExpensesAccess::conflict('self_approval', (string) trans('expenses.reports.self_approval'));
        }
        if (! $this->access->reaches($userId, $permission, (string) $a->employment_id)) {
            throw ExpensesAccess::notFound();
        }

        return $a;
    }

    /**
     * @param  array<string, mixed>  $in
     * @return array{0: string, 1: string, 2: string, 3: ?string}
     */
    private function tripInput(string $userId, array $in): array
    {
        $own = $this->access->ownEmployments($userId);
        $employment = is_string($in['employment_id'] ?? null) ? $in['employment_id'] : ($own[0] ?? null);
        if ($employment === null || ! in_array($employment, $own, true)) {
            throw ExpensesAccess::invalid('employment_id', (string) trans('expenses.reports.own_only'));
        }
        foreach (['starts_on', 'ends_on'] as $f) {
            if (! is_string($in[$f] ?? null) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $in[$f]) !== 1) {
                throw ExpensesAccess::invalid($f, (string) trans('expenses.validation.date'));
            }
        }
        if ($in['ends_on'] < $in['starts_on']) {
            throw ExpensesAccess::invalid('ends_on', (string) trans('expenses.validation.range'));
        }
        $zone = is_string($in['destination_zone'] ?? null) && trim($in['destination_zone']) !== '' ? mb_substr(trim($in['destination_zone']), 0, 60) : null;

        return [$employment, (string) $in['starts_on'], (string) $in['ends_on'], $zone];
    }

    /** @return array<string, mixed> */
    private function suggestion(string $employment, string $from, string $to, ?string $zone): array
    {
        $days = (int) CarbonImmutable::parse($from)->diffInDays(CarbonImmutable::parse($to)) + 1;
        $pos = $this->policies->positionOf($employment, $from);
        $policy = $this->policies->applicable($pos['legal_entity_id'], $from);
        $currency = (string) ($policy->currency ?? (DB::table('legal_entities')->where('id', $pos['legal_entity_id'])->value('currency') ?? 'PEN'));
        $lines = [];
        $total = BigDecimal::zero();
        if ($policy !== null) {
            foreach (DB::table('expense_categories')->where('is_per_diem', true)->whereNull('deleted_at')->orderBy('name')->get() as $c) {
                $limit = $this->policies->limitFor($policy, (string) $c->id, $pos['job_profile_id'], $pos['job_level_id'], $zone);
                if ($limit === null || ! in_array($limit->limit_period, ['per_day', 'per_trip'], true) || (string) $limit->currency !== $currency) {
                    continue;
                }
                $amount = BigDecimal::of((string) $limit->limit_amount)->multipliedBy($limit->limit_period === 'per_day' ? $days : 1)->toScale(2, RoundingMode::HALF_UP);
                $total = $total->plus($amount);
                $lines[] = ['expense_category_id' => (string) $c->id, 'category_name' => (string) $c->name, 'limit_period' => (string) $limit->limit_period,
                    'limit' => ['amount' => (string) BigDecimal::of((string) $limit->limit_amount)->toScale(2), 'currency' => $currency],
                    'amount' => ['amount' => (string) $amount, 'currency' => $currency]];
            }
        }
        // Tope diario referencial legal (parámetro «por validar»): solo se informa.
        $ref = $this->parameters->value('gastos.tope_viatico_diario_referencial', $pos['legal_entity_id']);

        return ['employment_id' => $employment, 'days' => $days, 'currency' => $currency, 'destination_zone' => $zone,
            'expense_policy_id' => $policy === null ? null : (string) $policy->id, 'lines' => $lines,
            'suggested' => ['amount' => (string) $total->toScale(2), 'currency' => $currency],
            'legal_daily_reference' => $ref === null || ! is_numeric((string) $ref) ? null : ['amount' => (string) BigDecimal::of((string) $ref)->toScale(2), 'currency' => $currency]];
    }

    private function dueOn(\stdClass $a, ?\stdClass $travel): ?string
    {
        if ($travel === null) {
            return null;
        }
        $days = $travel->expense_policy_id === null ? null : DB::table('expense_policies')->where('id', $travel->expense_policy_id)->value('settlement_deadline_days');
        if ($days === null) {
            $pos = $this->policies->positionOf((string) $a->employment_id, substr((string) $travel->ends_on, 0, 10));
            $days = $this->parameters->value('gastos.dias_para_rendir', $pos['legal_entity_id']);
        }

        return CarbonImmutable::parse(substr((string) $travel->ends_on, 0, 10))->addDays((int) ($days ?? 0))->toDateString();
    }

    private function notifyEmployee(\stdClass $a, string $decision): void
    {
        $this->notifier->notify('advance.decided', $this->access->usersOf((string) $a->employment_id),
            ['decision' => (string) trans('expenses.advances.decision.'.$decision)], 'expense_advance', (string) $a->id);
    }

    private function employeeName(string $employmentId): string
    {
        $p = DB::table('employments as e')->join('people as p', 'p.id', '=', 'e.person_id')->where('e.id', $employmentId)
            ->first(['p.first_names', 'p.paternal_surname', 'p.maternal_surname']);

        return $p === null ? '' : trim($p->first_names.' '.$p->paternal_surname.' '.($p->maternal_surname ?? ''));
    }
}
