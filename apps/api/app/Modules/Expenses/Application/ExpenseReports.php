<?php

namespace App\Modules\Expenses\Application;

use App\Modules\Expenses\Domain\ExpenseReportStateMachine as M;
use App\Shared\Audit\AuditLogger;
use App\Shared\Exceptions\AyniException;
use App\Shared\Files\FileService;
use App\Shared\Files\Models\StoredFile;
use App\Shared\Labor\MasterData;
use App\Shared\Money\CurrencyConverter;
use App\Shared\Money\Money;
use App\Shared\Notifications\Notifier;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\OutboxService;
use App\Shared\Tenancy\TenancyScope;
use App\Shared\Time\LocalDate;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * GAS-1 · Informes de gastos con comprobante · GAS-2 · Validación contra la política · GAS-3 · Aprobación
 * colaborador → jefe → finanzas con devolución para corrección (ME-32).
 *
 *  - Cada gasto se convierte a la moneda del informe con el tipo de cambio de su fecha (RN-GAS-08).
 *  - El tope aplicable es el de la política vigente a la fecha del gasto para el puesto vigente y el destino; el exceso
 *    se justifica o se reembolsa solo hasta el tope, según la política (RN-GAS-02).
 *  - Un mismo comprobante (emisor, serie y número) registrado antes se marca como posible duplicado y finanzas lo
 *    resuelve al aprobar (RN-GAS-03); un gasto fuera de plazo exige una excepción (RN-GAS-04); sin comprobante, cuando
 *    la categoría o el monto lo exigen, no se envía (RN-GAS-01).
 *  - Quien registró el informe no lo aprueba (RN-GAS-07); pagado, no se modifica (RN-GAS-10).
 */
final class ExpenseReports
{
    private const OPEN = ['draft', 'observed'];

    public function __construct(
        private readonly ExpensesAccess $access,
        private readonly ExpensePolicies $policies,
        private readonly M $machine,
        private readonly CurrencyConverter $fx,
        private readonly MasterData $master,
        private readonly FileService $files,
        private readonly AuditLogger $audit,
        private readonly OutboxService $outbox,
        private readonly Notifier $notifier,
    ) {}

    // ---------------------------------------------------------------- consultas

    /**
     * @param  array<string, string>  $filters
     * @return list<array<string, mixed>>
     */
    public function list(string $userId, array $filters): array
    {
        $q = DB::table('expense_reports')->whereNull('deleted_at');
        $this->access->applyScope($q, $userId, 'expenses.reports.view', 'employment_id', true);
        foreach (['status', 'employment_id', 'payment_channel', 'legal_entity_id'] as $f) {
            if (isset($filters[$f])) {
                $q->where($f, $filters[$f]);
            }
        }
        // Bandejas: la del jefe (enviados de su equipo, sin los propios) y la de finanzas (aprobados por el jefe).
        if (($filters['queue'] ?? null) === 'manager') {
            $q->where('status', 'submitted')->whereNotIn('employment_id', $this->access->ownEmployments($userId));
        } elseif (($filters['queue'] ?? null) === 'finance') {
            $q->where('status', 'manager_approved');
        } elseif (($filters['queue'] ?? null) === 'mine') {
            $q->whereIn('employment_id', $this->access->ownEmployments($userId));
        }
        if (isset($filters['q'])) {
            $like = '%'.mb_strtolower($filters['q']).'%';
            $q->where(fn ($w) => $w->whereRaw('lower(number) LIKE ?', [$like])->orWhereRaw('lower(title) LIKE ?', [$like]));
        }

        return array_values($q->orderByDesc('created_at')->limit(500)->get()->map(fn (\stdClass $r): array => $this->present($r, false, $userId))->all());
    }

    /** @return array<string, mixed> */
    public function show(string $userId, string $id): array
    {
        return $this->present($this->visible($userId, $id), true, $userId);
    }

    // ---------------------------------------------------------------- registro (GAS-1)

    /**
     * @param  array<string, mixed>  $in
     * @return array<string, mixed>
     */
    public function create(string $userId, array $in): array
    {
        $own = $this->access->ownEmployments($userId);
        $employment = is_string($in['employment_id'] ?? null) ? $in['employment_id'] : ($own[0] ?? null);
        if ($employment === null || ! in_array($employment, $own, true)) {
            throw ExpensesAccess::invalid('employment_id', (string) trans('expenses.reports.own_only'));
        }
        $title = is_string($in['title'] ?? null) ? trim($in['title']) : '';
        if ($title === '') {
            throw ExpensesAccess::invalid('title', (string) trans('expenses.validation.required', ['field' => 'title']));
        }
        $today = LocalDate::string();
        $pos = $this->policies->positionOf($employment, $today);
        $policy = $this->policies->applicable($pos['legal_entity_id'], $today);
        $currency = $in['currency'] ?? ($policy->currency ?? $this->entityCurrency($pos['legal_entity_id']));
        if (! is_string($currency) || preg_match('/^[A-Z]{3}$/', $currency) !== 1) {
            throw ExpensesAccess::invalid('currency', (string) trans('expenses.validation.currency'));
        }
        $travel = null;
        if (is_string($in['travel_advance_id'] ?? null) && $in['travel_advance_id'] !== '') {
            $adv = DB::table('expense_advances')->where('id', $in['travel_advance_id'])->where('employment_id', $employment)->first();
            if ($adv === null || ! in_array($adv->status, ['paid', 'pending_settlement', 'overdue'], true)) {
                throw ExpensesAccess::invalid('travel_advance_id', (string) trans('expenses.advances.not_settleable'));
            }
            if (DB::table('expense_reports')->where('travel_request_id', $adv->travel_request_id)->whereNull('deleted_at')->whereNotIn('status', ['cancelled', 'rejected'])->exists()) {
                throw ExpensesAccess::conflict('settlement_exists', (string) trans('expenses.advances.settlement_exists'));
            }
            $travel = $adv->travel_request_id;
            $currency = (string) $adv->currency;
        }
        $assignment = $this->master->at($employment, $today);

        return DB::transaction(function () use ($employment, $title, $currency, $policy, $pos, $travel, $assignment, $userId): array {
            $tenant = TenancyScope::requireTenant();
            $seq = (int) DB::table('expense_reports')->count() + 1;
            $id = (string) DB::table('expense_reports')->insertGetId([
                'tenant_id' => $tenant, 'employment_id' => $employment, 'number' => sprintf('GAS-%06d', $seq), 'title' => mb_substr($title, 0, 200),
                'currency' => $currency, 'expense_policy_id' => $policy?->id, 'legal_entity_id' => $pos['legal_entity_id'], 'travel_request_id' => $travel,
                'cost_center_id' => $assignment['cost_center_id'] ?? null, 'status' => 'draft', 'total_amount' => '0', 'reimbursable_amount' => '0',
            ]);
            $this->audit->record('expense_report.created', 'expense_report', $id, null, ['employment_id' => $employment, 'currency' => $currency, 'travel_request_id' => $travel]);

            return $this->present($this->find($id), true, $userId);
        });
    }

    /**
     * @param  array<string, mixed>  $in
     * @return array<string, mixed>
     */
    public function update(string $userId, string $id, array $in): array
    {
        $r = $this->editable($userId, $id);
        $data = [];
        if (array_key_exists('title', $in)) {
            $t = is_string($in['title']) ? trim($in['title']) : '';
            if ($t === '') {
                throw ExpensesAccess::invalid('title', (string) trans('expenses.validation.required', ['field' => 'title']));
            }
            $data['title'] = mb_substr($t, 0, 200);
        }
        if (array_key_exists('cost_center_id', $in)) {
            $data['cost_center_id'] = $this->costCenter($in['cost_center_id'], 'cost_center_id');
        }
        if ($data !== []) {
            DB::transaction(function () use ($r, $data): void {
                DB::table('expense_reports')->where('id', $r->id)->update($data + ['updated_at' => now()]);
                $this->audit->record('expense_report.updated', 'expense_report', (string) $r->id, array_intersect_key((array) $r, $data), $data);
            });
        }

        return $this->present($this->find($id), true, $userId);
    }

    /**
     * @param  array<string, mixed>  $in
     * @return array<string, mixed>
     */
    public function addItem(string $userId, string $reportId, array $in): array
    {
        $r = $this->editable($userId, $reportId);
        $row = $this->itemInput($in, null);

        return DB::transaction(function () use ($r, $row, $userId): array {
            $itemId = (string) DB::table('expense_items')->insertGetId(['tenant_id' => TenancyScope::requireTenant(), 'expense_report_id' => $r->id] + $row);
            $this->audit->record('expense_item.created', 'expense_item', $itemId, null, $row);
            $this->recalculate((string) $r->id);

            return $this->present($this->find((string) $r->id), true, $userId);
        });
    }

    /**
     * @param  array<string, mixed>  $in
     * @return array<string, mixed>
     */
    public function updateItem(string $userId, string $reportId, string $itemId, array $in): array
    {
        $r = $this->editable($userId, $reportId);
        $item = $this->item((string) $r->id, $itemId);
        $row = $this->itemInput($in, $item);

        return DB::transaction(function () use ($r, $item, $row, $userId): array {
            DB::table('expense_items')->where('id', $item->id)->update($row + ['updated_at' => now()]);
            $this->audit->record('expense_item.updated', 'expense_item', (string) $item->id, array_intersect_key((array) $item, $row), $row);
            $this->recalculate((string) $r->id);

            return $this->present($this->find((string) $r->id), true, $userId);
        });
    }

    /** @return array<string, mixed> */
    public function deleteItem(string $userId, string $reportId, string $itemId): array
    {
        $r = $this->editable($userId, $reportId);
        $item = $this->item((string) $r->id, $itemId);

        return DB::transaction(function () use ($r, $item, $userId): array {
            // Un gasto de un informe aún no enviado es un borrador del colaborador: se retira del informe.
            DB::table('expense_items')->where('id', $item->id)->delete();
            $this->audit->record('expense_item.removed', 'expense_item', (string) $item->id, (array) $item, null);
            $this->recalculate((string) $r->id);

            return $this->present($this->find((string) $r->id), true, $userId);
        });
    }

    /** @return array<string, mixed> */
    public function attachReceipt(string $userId, string $reportId, string $itemId, string $contents, string $name, string $mime): array
    {
        $r = $this->editable($userId, $reportId);
        $item = $this->item((string) $r->id, $itemId);
        if (! in_array($mime, ['image/jpeg', 'image/png', 'image/webp', 'image/heic', 'application/pdf', 'application/xml', 'text/xml'], true)) {
            throw ExpensesAccess::invalid('file', (string) trans('expenses.reports.receipt_type'));
        }

        return DB::transaction(function () use ($r, $item, $contents, $name, $mime, $userId): array {
            $file = $this->files->upload($contents, $name, $mime, null, $userId, StoredFile::CLASSIFICATION_CONFIDENTIAL);
            DB::table('expense_items')->where('id', $item->id)->update(['receipt_file_id' => $file->id, 'updated_at' => now()]);
            $this->audit->record('expense_item.receipt_attached', 'expense_item', (string) $item->id, ['receipt_file_id' => $item->receipt_file_id], ['receipt_file_id' => $file->id]);
            $this->recalculate((string) $r->id);

            return $this->present($this->find((string) $r->id), true, $userId);
        });
    }

    /** @return array{name: string, mime: string, contents: string} */
    public function receipt(string $userId, string $reportId, string $itemId): array
    {
        $r = $this->visible($userId, $reportId);
        $item = $this->item((string) $r->id, $itemId);
        if ($item->receipt_file_id === null) {
            throw ExpensesAccess::notFound();
        }

        return $this->files->contentsForDownload((string) $item->receipt_file_id, null, $userId);
    }

    // ---------------------------------------------------------------- flujo (GAS-3)

    /** @return array<string, mixed> */
    public function submit(string $userId, string $id): array
    {
        $r = $this->own($userId, $id);
        $next = $this->machine->getNextState((string) $r->status, M::SUBMIT);
        $this->recalculate((string) $r->id);
        $items = DB::table('expense_items')->where('expense_report_id', $r->id)->orderBy('expense_date')->get();
        if ($items->isEmpty()) {
            throw ExpensesAccess::invalid('items', (string) trans('expenses.reports.no_items'));
        }
        $errors = [];
        foreach ($items as $n => $i) {
            $check = $this->checks($r, $i);
            if ($check['receipt_required'] && $i->receipt_file_id === null) {
                $errors[] = ['field' => "items.{$n}.receipt", 'rule' => 'receipt_required', 'message' => (string) trans('expenses.reports.receipt_required')];
            }
            if ($i->policy_violation === 'over_limit' && trim((string) $i->justification) === '') {
                $errors[] = ['field' => "items.{$n}.justification", 'rule' => 'justification_required', 'message' => (string) trans('expenses.reports.justification_required')];
            }
            if ($check['late'] && trim((string) $i->late_exception) === '') {
                $errors[] = ['field' => "items.{$n}.late_exception", 'rule' => 'late_exception_required', 'message' => (string) trans('expenses.reports.late_exception_required')];
            }
        }
        if ($errors !== []) {
            throw new AyniException('validation_failed', 422, (string) trans('expenses.reports.cannot_submit'), $errors);
        }
        $r = $this->find($id);
        $manager = $this->master->managerAt((string) $r->employment_id, LocalDate::string());

        return DB::transaction(function () use ($r, $next, $manager, $userId): array {
            DB::table('expense_reports')->where('id', $r->id)->update(['status' => $next, 'submitted_at' => now(), 'observation' => null, 'updated_at' => now()]);
            $this->audit->record('expense_report.submitted', 'expense_report', (string) $r->id, ['status' => (string) $r->status], ['status' => $next]);
            $this->outbox->record(DomainEventTypes::EXPENSE_SUBMITTED, 'expense_report', (string) $r->id, ['report_id' => (string) $r->id,
                'employment_id' => (string) $r->employment_id, 'total' => ['amount' => (string) $r->total_amount, 'currency' => (string) $r->currency]]);
            if ($manager !== null) {
                $this->notifier->notify('expense.submitted', $this->access->usersOf($manager), ['employee' => $this->employeeName((string) $r->employment_id),
                    'number' => (string) $r->number], 'expense_report', (string) $r->id);
            }

            return $this->present($this->find((string) $r->id), true, $userId);
        });
    }

    /** @return array<string, mixed> */
    public function cancel(string $userId, string $id, ?string $reason): array
    {
        $r = $this->own($userId, $id);
        $next = $this->machine->getNextState((string) $r->status, M::CANCEL);

        return DB::transaction(function () use ($r, $next, $reason, $userId): array {
            DB::table('expense_reports')->where('id', $r->id)->update(['status' => $next, 'decision_reason' => $reason, 'updated_at' => now()]);
            $this->audit->record('expense_report.cancelled', 'expense_report', (string) $r->id, ['status' => (string) $r->status], ['status' => $next], $reason);

            return $this->present($this->find((string) $r->id), true, $userId);
        });
    }

    /**
     * Aprobación del jefe (RN-GAS-07: no el propio informe).
     *
     * @return array<string, mixed>
     */
    public function approve(string $userId, string $id, ?string $comment): array
    {
        $r = $this->decidable($userId, $id, 'expenses.reports.approve');
        $next = $this->machine->getNextState((string) $r->status, M::APPROVE);

        return DB::transaction(function () use ($r, $next, $comment, $userId): array {
            DB::table('expense_reports')->where('id', $r->id)->update(['status' => $next, 'manager_user_id' => $userId, 'manager_decided_at' => now(), 'updated_at' => now()]);
            $this->audit->record('expense_report.manager_approved', 'expense_report', (string) $r->id, ['status' => (string) $r->status], ['status' => $next], $comment);

            return $this->present($this->find((string) $r->id), true, $userId);
        });
    }

    /**
     * Aprobación de finanzas: resuelve los posibles duplicados y elige el canal de pago (RN-GAS-09).
     *
     * @param  array<string, mixed>  $in
     * @return array<string, mixed>
     */
    public function financeApprove(string $userId, string $id, array $in): array
    {
        $r = $this->decidable($userId, $id, 'expenses.reports.review');
        $next = $this->machine->getNextState((string) $r->status, M::FINANCE_APPROVE);
        $channel = $in['payment_channel'] ?? 'treasury';
        if (! in_array($channel, ['treasury', 'payroll'], true)) {
            throw ExpensesAccess::invalid('payment_channel', (string) trans('expenses.reports.channel_invalid'));
        }
        if (($in['confirm_duplicates'] ?? false) !== true && DB::table('expense_items')->where('expense_report_id', $r->id)->where('possible_duplicate', true)->exists()) {
            throw ExpensesAccess::conflict('duplicates_unresolved', (string) trans('expenses.reports.duplicates_unresolved'));
        }

        return DB::transaction(function () use ($r, $next, $channel, $userId, $in): array {
            DB::table('expense_reports')->where('id', $r->id)->update(['status' => $next, 'finance_user_id' => $userId, 'finance_decided_at' => now(),
                'payment_channel' => $channel, 'updated_at' => now()]);
            $comment = is_string($in['comment'] ?? null) ? $in['comment'] : null;
            $this->audit->record('expense_report.finance_approved', 'expense_report', (string) $r->id, ['status' => (string) $r->status],
                ['status' => $next, 'payment_channel' => $channel, 'duplicates_confirmed' => ($in['confirm_duplicates'] ?? false) === true], $comment);
            $amount = ['amount' => (string) $r->reimbursable_amount, 'currency' => (string) $r->currency];
            $this->outbox->record(DomainEventTypes::EXPENSE_APPROVED, 'expense_report', (string) $r->id, ['report_id' => (string) $r->id,
                'employment_id' => (string) $r->employment_id, 'reimbursable' => $amount, 'payment_channel' => $channel]);
            if ($channel === 'payroll') {
                // RN-GAS-09 · Entra como concepto no remunerativo del periodo abierto (lo consume la planilla).
                $this->outbox->record(DomainEventTypes::EXPENSE_APPROVED_FOR_PAYROLL, 'expense_report', (string) $r->id, ['report_id' => (string) $r->id,
                    'employment_id' => (string) $r->employment_id, 'amount' => $amount]);
            }
            $this->settleLinkedAdvance($this->find((string) $r->id));
            $this->notifier->notify('expense.decided', $this->access->usersOf((string) $r->employment_id), ['number' => (string) $r->number,
                'decision' => (string) trans('expenses.reports.decision.approved')], 'expense_report', (string) $r->id);

            return $this->present($this->find((string) $r->id), true, $userId);
        });
    }

    /**
     * Devolución para corrección (jefe o finanzas).
     *
     * @return array<string, mixed>
     */
    public function observe(string $userId, string $id, ?string $reason): array
    {
        $r = $this->decidable($userId, $id, (string) $this->stagePermission($this->visible($userId, $id)));
        $next = $this->machine->getNextState((string) $r->status, M::OBSERVE);
        if ($reason === null) {
            throw ExpensesAccess::invalid('reason', (string) trans('expenses.validation.reason_required'));
        }

        return DB::transaction(function () use ($r, $next, $reason, $userId): array {
            DB::table('expense_reports')->where('id', $r->id)->update(['status' => $next, 'observation' => $reason, 'updated_at' => now()]);
            $this->audit->record('expense_report.observed', 'expense_report', (string) $r->id, ['status' => (string) $r->status], ['status' => $next], $reason);
            $stage = $r->status === 'submitted' ? 'manager' : 'finance';
            $this->outbox->record(DomainEventTypes::EXPENSE_OBSERVED, 'expense_report', (string) $r->id, ['report_id' => (string) $r->id,
                'employment_id' => (string) $r->employment_id, 'stage' => $stage]);
            $this->notifier->notify('expense.decided', $this->access->usersOf((string) $r->employment_id), ['number' => (string) $r->number,
                'decision' => (string) trans('expenses.reports.decision.observed')], 'expense_report', (string) $r->id);

            return $this->present($this->find((string) $r->id), true, $userId);
        });
    }

    /** @return array<string, mixed> */
    public function reject(string $userId, string $id, ?string $reason): array
    {
        $r = $this->decidable($userId, $id, (string) $this->stagePermission($this->visible($userId, $id)));
        $next = $this->machine->getNextState((string) $r->status, M::REJECT);
        if ($reason === null) {
            throw ExpensesAccess::invalid('reason', (string) trans('expenses.validation.reason_required'));
        }

        return DB::transaction(function () use ($r, $next, $reason, $userId): array {
            DB::table('expense_reports')->where('id', $r->id)->update(['status' => $next, 'decision_reason' => $reason, 'updated_at' => now()]
                + ($r->status === 'submitted' ? ['manager_user_id' => $userId, 'manager_decided_at' => now()] : ['finance_user_id' => $userId, 'finance_decided_at' => now()]));
            $this->audit->record('expense_report.rejected', 'expense_report', (string) $r->id, ['status' => (string) $r->status], ['status' => $next], $reason);
            $this->outbox->record(DomainEventTypes::EXPENSE_REJECTED, 'expense_report', (string) $r->id, ['report_id' => (string) $r->id,
                'employment_id' => (string) $r->employment_id, 'reason' => $reason]);
            $this->notifier->notify('expense.decided', $this->access->usersOf((string) $r->employment_id), ['number' => (string) $r->number,
                'decision' => (string) trans('expenses.reports.decision.rejected')], 'expense_report', (string) $r->id);

            return $this->present($this->find((string) $r->id), true, $userId);
        });
    }

    /**
     * Pago registrado fuera de un lote (efectivo o transferencia manual).
     *
     * @return array<string, mixed>
     */
    public function markPaid(string $userId, string $id, string $paidOn, ?string $reference): array
    {
        $r = $this->visible($userId, $id, 'expenses.reports.mark_paid');
        if ($r->payroll_payment_batch_id !== null) {
            throw ExpensesAccess::conflict('in_payment_batch', (string) trans('expenses.payments.in_batch'));
        }
        $this->machine->getNextState((string) $r->status, M::PAY);

        return DB::transaction(function () use ($r, $paidOn, $reference, $userId): array {
            $this->pay($r, $paidOn, $reference);

            return $this->present($this->find((string) $r->id), true, $userId);
        });
    }

    /** Marca pagado el informe (desde el lote confirmado o el registro manual). Dentro de la transacción. */
    public function pay(\stdClass $r, string $paidOn, ?string $reference): void
    {
        $next = $this->machine->getNextState((string) $r->status, M::PAY);
        DB::table('expense_reports')->where('id', $r->id)->update(['status' => $next, 'paid_on' => $paidOn, 'updated_at' => now()]);
        $this->audit->record('expense_report.paid', 'expense_report', (string) $r->id, ['status' => (string) $r->status], ['status' => $next, 'paid_on' => $paidOn, 'reference' => $reference]);
        $this->outbox->record(DomainEventTypes::EXPENSE_PAID, 'expense_report', (string) $r->id, ['report_id' => (string) $r->id,
            'employment_id' => (string) $r->employment_id, 'paid_on' => $paidOn]);
        $this->notifier->notify('expense.decided', $this->access->usersOf((string) $r->employment_id), ['number' => (string) $r->number,
            'decision' => (string) trans('expenses.reports.decision.paid')], 'expense_report', (string) $r->id);
    }

    // ---------------------------------------------------------------- cálculo

    /** Recalcula conversión, tope, exceso, duplicados y totales de todos los gastos del informe. */
    public function recalculate(string $reportId): void
    {
        $r = $this->find($reportId);
        $total = BigDecimal::zero();
        $reimbursable = BigDecimal::zero();
        $policyId = $r->expense_policy_id;
        foreach (DB::table('expense_items')->where('expense_report_id', $reportId)->orderBy('expense_date')->orderBy('created_at')->orderBy('id')->get() as $i) {
            $date = substr((string) $i->expense_date, 0, 10);
            $conv = $this->fx->convert(new Money((string) BigDecimal::of((string) $i->amount)->toScale(2), (string) $i->currency), (string) $r->currency, $date);
            $converted = BigDecimal::of($conv['converted']->amount)->toScale(2, RoundingMode::HALF_UP);
            $pos = $this->policies->positionOf((string) $r->employment_id, $date);
            $policy = $this->policies->applicable($pos['legal_entity_id'] ?? $r->legal_entity_id, $date);
            $policyId = $policy->id ?? $policyId;
            $limit = $policy === null ? null : $this->policies->limitFor($policy, (string) $i->expense_category_id, $pos['job_profile_id'], $pos['job_level_id'], $this->zoneOf($r));
            $limitAmount = null;
            $excess = BigDecimal::zero();
            if ($limit !== null) {
                $limitAmount = BigDecimal::of((string) $limit->limit_amount);
                if ((string) $limit->currency !== (string) $r->currency) {
                    $limitAmount = BigDecimal::of($this->fx->convert(new Money((string) $limitAmount->toScale(2), (string) $limit->currency), (string) $r->currency, $date)['converted']->amount);
                }
                $before = $this->consumedBefore($r, $i, (string) $limit->limit_period, $date);
                $over = $before->plus($converted)->minus($limitAmount);
                $excess = $over->isPositive() ? BigDecimal::min($over, $converted) : BigDecimal::zero();
            }
            $violation = null;
            $pays = $converted;
            if ($excess->isPositive()) {
                if (($policy->excess_handling ?? 'justify') === 'cap') {
                    $violation = 'over_limit_capped';
                    $pays = $converted->minus($excess);
                } else {
                    $violation = 'over_limit';
                }
            }
            $duplicate = $i->merchant_tax_id !== null && $i->receipt_number !== null && DB::table('expense_items as x')
                ->join('expense_reports as rr', 'rr.id', '=', 'x.expense_report_id')->whereNull('rr.deleted_at')->whereNotIn('rr.status', ['cancelled', 'rejected'])
                ->where('x.id', '<>', $i->id)->where('x.merchant_tax_id', $i->merchant_tax_id)->where('x.receipt_number', $i->receipt_number)
                ->where(fn ($w) => $i->receipt_series === null ? $w->whereNull('x.receipt_series') : $w->where('x.receipt_series', $i->receipt_series))->exists();
            DB::table('expense_items')->where('id', $i->id)->update([
                'exchange_rate' => $conv['rate'], 'amount_in_report_currency' => (string) $converted, 'policy_limit' => $limitAmount === null ? null : (string) $limitAmount->toScale(2, RoundingMode::HALF_UP),
                'excess_amount' => $excess->isPositive() ? (string) $excess->toScale(2, RoundingMode::HALF_UP) : null,
                'reimbursable_amount' => (bool) $i->is_reimbursable ? (string) $pays->toScale(2, RoundingMode::HALF_UP) : '0', 'policy_violation' => $violation, 'possible_duplicate' => $duplicate,
            ]);
            $total = $total->plus($converted);
            if ((bool) $i->is_reimbursable) {
                $reimbursable = $reimbursable->plus($pays);
            }
        }
        // GAS-5 · En una rendición, lo ya entregado como anticipo no se vuelve a reembolsar: solo el saldo a favor.
        if ($r->travel_request_id !== null) {
            $adv = DB::table('expense_advances')->where('travel_request_id', $r->travel_request_id)->whereNotIn('status', ['requested', 'approved', 'rejected'])->value('amount');
            if ($adv !== null) {
                $reimbursable = BigDecimal::max(BigDecimal::zero(), $reimbursable->minus(BigDecimal::of((string) $adv)));
            }
        }
        DB::table('expense_reports')->where('id', $reportId)->update(['total_amount' => (string) $total->toScale(2, RoundingMode::HALF_UP),
            'reimbursable_amount' => (string) $reimbursable->toScale(2, RoundingMode::HALF_UP), 'expense_policy_id' => $policyId, 'updated_at' => now()]);
    }

    /**
     * RN-GAS-01 y RN-GAS-04 · ¿Exige comprobante? ¿Está fuera de plazo?
     *
     * @return array{receipt_required: bool, late: bool}
     */
    public function checks(\stdClass $r, \stdClass $i): array
    {
        $cat = DB::table('expense_categories')->where('id', $i->expense_category_id)->first(['requires_receipt']);
        $policy = $r->expense_policy_id === null ? null : DB::table('expense_policies')->where('id', $r->expense_policy_id)->first();
        $required = (bool) ($cat->requires_receipt ?? true);
        if (! $required && $policy?->receipt_required_above !== null && $i->amount_in_report_currency !== null
            && BigDecimal::of((string) $i->amount_in_report_currency)->isGreaterThan(BigDecimal::of((string) $policy->receipt_required_above))) {
            $required = true;
        }
        $late = false;
        if ($policy?->submission_deadline_days !== null) {
            $limit = CarbonImmutable::parse(substr((string) $i->expense_date, 0, 10))->addDays((int) $policy->submission_deadline_days)->toDateString();
            $late = LocalDate::string() > $limit;
        }

        return ['receipt_required' => $required, 'late' => $late];
    }

    // ---------------------------------------------------------------- presentación

    /** @return array<string, mixed> */
    public function present(\stdClass $r, bool $withItems, ?string $userId = null): array
    {
        $cur = (string) $r->currency;
        $money = fn ($v) => $v === null ? null : ['amount' => (string) BigDecimal::of((string) $v)->toScale(2), 'currency' => $cur];
        $items = DB::table('expense_items as i')->join('expense_categories as c', 'c.id', '=', 'i.expense_category_id')->where('i.expense_report_id', $r->id)
            ->orderBy('i.expense_date')->orderBy('i.created_at')->orderBy('i.id')->get(['i.*', 'c.name as category_name', 'c.code as category_code']);
        $alerts = ['over_limit' => 0, 'possible_duplicates' => 0, 'late' => 0, 'missing_receipts' => 0];
        $rows = [];
        foreach ($items as $i) {
            $c = $this->checks($r, $i);
            $alerts['over_limit'] += $i->policy_violation !== null ? 1 : 0;
            $alerts['possible_duplicates'] += (bool) $i->possible_duplicate ? 1 : 0;
            $alerts['late'] += $c['late'] ? 1 : 0;
            $alerts['missing_receipts'] += $c['receipt_required'] && $i->receipt_file_id === null ? 1 : 0;
            if ($withItems) {
                $rows[] = [
                    'id' => (string) $i->id, 'expense_category_id' => (string) $i->expense_category_id, 'category_name' => (string) $i->category_name,
                    'expense_date' => substr((string) $i->expense_date, 0, 10), 'merchant' => $i->merchant, 'merchant_tax_id' => $i->merchant_tax_id,
                    'receipt_kind' => $i->receipt_kind, 'receipt_series' => $i->receipt_series, 'receipt_number' => $i->receipt_number,
                    'amount' => ['amount' => (string) BigDecimal::of((string) $i->amount)->toScale(2), 'currency' => (string) $i->currency],
                    'tax_amount' => $i->tax_amount === null ? null : ['amount' => (string) BigDecimal::of((string) $i->tax_amount)->toScale(2), 'currency' => (string) $i->currency],
                    'exchange_rate' => $i->exchange_rate === null ? null : (string) $i->exchange_rate, 'converted' => $money($i->amount_in_report_currency),
                    'policy_limit' => $money($i->policy_limit), 'excess' => $money($i->excess_amount), 'reimbursable' => $money($i->reimbursable_amount),
                    'is_reimbursable' => (bool) $i->is_reimbursable, 'has_receipt' => $i->receipt_file_id !== null, 'receipt_required' => $c['receipt_required'],
                    'late' => $c['late'], 'late_exception' => $i->late_exception, 'policy_violation' => $i->policy_violation, 'justification' => $i->justification,
                    'possible_duplicate' => (bool) $i->possible_duplicate, 'cost_center_id' => $i->cost_center_id === null ? null : (string) $i->cost_center_id,
                    'description' => $i->description,
                ];
            }
        }
        $advance = $r->travel_request_id === null ? null : DB::table('expense_advances')->where('travel_request_id', $r->travel_request_id)->first(['id', 'amount', 'currency', 'status']);
        $own = $userId !== null && in_array((string) $r->employment_id, $this->access->ownEmployments($userId), true);
        $actions = $this->machine->allowedActions((string) $r->status);
        // Las acciones del colaborador solo sobre lo propio; las de decisión, nunca sobre lo propio (RN-GAS-07).
        $actions = array_values(array_filter($actions, fn (string $a): bool => in_array($a, [M::SUBMIT, M::CANCEL], true) ? $own : ! $own || $a === M::PAY));

        $out = [
            'id' => (string) $r->id, 'number' => (string) $r->number, 'title' => (string) $r->title, 'employment_id' => (string) $r->employment_id,
            'employee_name' => $this->employeeName((string) $r->employment_id), 'status' => (string) $r->status, 'currency' => $cur,
            'total' => $money($r->total_amount), 'reimbursable' => $money($r->reimbursable_amount), 'expense_policy_id' => $r->expense_policy_id === null ? null : (string) $r->expense_policy_id,
            'travel_advance_id' => $advance === null ? null : (string) $advance->id,
            'advance' => $advance === null ? null : ['amount' => (string) BigDecimal::of((string) $advance->amount)->toScale(2), 'currency' => (string) $advance->currency],
            'cost_center_id' => $r->cost_center_id === null ? null : (string) $r->cost_center_id, 'submitted_at' => $r->submitted_at === null ? null : (string) $r->submitted_at,
            'manager_decided_at' => $r->manager_decided_at === null ? null : (string) $r->manager_decided_at,
            'finance_decided_at' => $r->finance_decided_at === null ? null : (string) $r->finance_decided_at,
            'observation' => $r->observation, 'decision_reason' => $r->decision_reason, 'payment_channel' => $r->payment_channel,
            'paid_on' => $r->paid_on === null ? null : substr((string) $r->paid_on, 0, 10), 'payroll_payment_batch_id' => $r->payroll_payment_batch_id === null ? null : (string) $r->payroll_payment_batch_id,
            'journal_entry_id' => $r->journal_entry_id === null ? null : (string) $r->journal_entry_id, 'alerts' => $alerts, 'items_count' => $items->count(),
            'allowed_actions' => array_map(fn (string $a): string => $a === M::PAY ? 'mark-paid' : str_replace('_', '-', $a), $actions),
        ];
        if ($withItems) {
            $out['items'] = array_map(fn (array $i): array => array_filter($i, fn ($v) => $v !== null), $rows);
        }

        return array_filter($out, fn ($v) => $v !== null);
    }

    // ---------------------------------------------------------------- apoyo

    public function find(string $id): \stdClass
    {
        $r = DB::table('expense_reports')->where('id', $id)->whereNull('deleted_at')->first();
        if ($r === null) {
            throw ExpensesAccess::notFound();
        }

        return $r;
    }

    /** Informe dentro del alcance del permiso (o propio). */
    public function visible(string $userId, string $id, string $permission = 'expenses.reports.view'): \stdClass
    {
        $r = $this->find($id);
        if (! $this->access->reaches($userId, $permission, (string) $r->employment_id, $permission === 'expenses.reports.view')
            && ! ($permission === 'expenses.reports.view' && in_array((string) $r->employment_id, $this->access->ownEmployments($userId), true))) {
            throw ExpensesAccess::notFound();
        }

        return $r;
    }

    private function own(string $userId, string $id): \stdClass
    {
        $r = $this->find($id);
        if (! in_array((string) $r->employment_id, $this->access->ownEmployments($userId), true)) {
            throw ExpensesAccess::notFound();
        }

        return $r;
    }

    private function editable(string $userId, string $id): \stdClass
    {
        $r = $this->own($userId, $id);
        if (! in_array($r->status, self::OPEN, true)) {
            // RN-GAS-10 · Enviado o pagado: no se modifica.
            throw new AyniException('invalid_transition', 409, (string) trans('expenses.reports.locked'));
        }

        return $r;
    }

    private function decidable(string $userId, string $id, string $permission): \stdClass
    {
        $r = $this->find($id);
        if (in_array((string) $r->employment_id, $this->access->ownEmployments($userId), true)) {
            // RN-GAS-07 · Quien registró el gasto no lo aprueba: lo decide el siguiente nivel.
            if (! $this->access->has($userId, $permission)) {
                throw ExpensesAccess::notFound();
            }
            throw ExpensesAccess::conflict('self_approval', (string) trans('expenses.reports.self_approval'));
        }
        if (! $this->access->reaches($userId, $permission, (string) $r->employment_id)) {
            throw ExpensesAccess::notFound();
        }

        return $r;
    }

    private function stagePermission(\stdClass $r): string
    {
        return $r->status === 'manager_approved' ? 'expenses.reports.review' : 'expenses.reports.reject';
    }

    private function item(string $reportId, string $itemId): \stdClass
    {
        $i = DB::table('expense_items')->where('id', $itemId)->where('expense_report_id', $reportId)->first();
        if ($i === null) {
            throw ExpensesAccess::notFound();
        }

        return $i;
    }

    /**
     * @param  array<string, mixed>  $in
     * @return array<string, mixed>
     */
    private function itemInput(array $in, ?\stdClass $current): array
    {
        $row = [];
        $isNew = $current === null;
        if ($isNew || array_key_exists('expense_category_id', $in)) {
            $cat = is_string($in['expense_category_id'] ?? null) ? $in['expense_category_id'] : '';
            if ($cat === '' || ! DB::table('expense_categories')->where('id', $cat)->whereNull('deleted_at')->exists()) {
                throw ExpensesAccess::invalid('expense_category_id', (string) trans('expenses.validation.reference', ['field' => 'expense_category_id']));
            }
            $row['expense_category_id'] = $cat;
        }
        if ($isNew || array_key_exists('expense_date', $in)) {
            $d = $in['expense_date'] ?? null;
            if (! is_string($d) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) !== 1 || $d > LocalDate::string()) {
                throw ExpensesAccess::invalid('expense_date', (string) trans('expenses.reports.date_invalid'));
            }
            $row['expense_date'] = $d;
        }
        if ($isNew || array_key_exists('amount', $in)) {
            $m = $in['amount'] ?? null;
            $raw = is_array($m) ? ($m['amount'] ?? null) : null;
            $cur = is_array($m) ? ($m['currency'] ?? null) : null;
            if (! is_scalar($raw) || ! is_numeric((string) $raw) || ! BigDecimal::of((string) $raw)->isPositive() || ! is_string($cur) || preg_match('/^[A-Z]{3}$/', $cur) !== 1) {
                throw ExpensesAccess::invalid('amount', (string) trans('expenses.validation.money'));
            }
            $row['amount'] = (string) BigDecimal::of((string) $raw)->toScale(2, RoundingMode::HALF_UP);
            $row['currency'] = $cur;
        }
        if (array_key_exists('tax_amount', $in)) {
            $m = $in['tax_amount'];
            $raw = is_array($m) ? ($m['amount'] ?? null) : null;
            if ($m !== null && (! is_scalar($raw) || ! is_numeric((string) $raw) || BigDecimal::of((string) $raw)->isNegative())) {
                throw ExpensesAccess::invalid('tax_amount', (string) trans('expenses.validation.money'));
            }
            $row['tax_amount'] = $m === null ? null : (string) BigDecimal::of((string) $raw)->toScale(2, RoundingMode::HALF_UP);
        }
        if (array_key_exists('receipt_kind', $in)) {
            if ($in['receipt_kind'] !== null && ! in_array($in['receipt_kind'], ['invoice', 'receipt', 'ticket', 'affidavit', 'none'], true)) {
                throw ExpensesAccess::invalid('receipt_kind', (string) trans('expenses.reports.receipt_kind_invalid'));
            }
            $row['receipt_kind'] = $in['receipt_kind'];
        }
        foreach (['merchant' => 200, 'merchant_tax_id' => 20, 'receipt_series' => 10, 'receipt_number' => 20, 'description' => 500, 'justification' => 1000, 'late_exception' => 1000] as $f => $max) {
            if (array_key_exists($f, $in)) {
                $v = is_string($in[$f]) ? trim($in[$f]) : '';
                $v = $v === '' ? null : mb_substr($v, 0, $max);
                $row[$f] = in_array($f, ['receipt_series', 'merchant_tax_id', 'receipt_number'], true) && $v !== null ? strtoupper($v) : $v;
            }
        }
        if (array_key_exists('is_reimbursable', $in)) {
            $row['is_reimbursable'] = (bool) $in['is_reimbursable'];
        }
        if (array_key_exists('cost_center_id', $in)) {
            $row['cost_center_id'] = $this->costCenter($in['cost_center_id'], 'cost_center_id');
        }

        return $row;
    }

    private function costCenter(mixed $v, string $field): ?string
    {
        $v = is_string($v) && $v !== '' ? $v : null;
        if ($v !== null && ! DB::table('cost_centers')->where('id', $v)->whereNull('deleted_at')->exists()) {
            throw ExpensesAccess::invalid($field, (string) trans('expenses.validation.reference', ['field' => $field]));
        }

        return $v;
    }

    /** Lo ya consumido del tope en el periodo del tope, antes de este gasto. */
    private function consumedBefore(\stdClass $r, \stdClass $i, string $period, string $date): BigDecimal
    {
        if ($period === 'per_item') {
            return BigDecimal::zero();
        }
        $q = DB::table('expense_items as x')->where('x.expense_category_id', $i->expense_category_id)->where('x.id', '<>', $i->id)
            ->where(fn ($w) => $w->where('x.expense_date', '<', $date)->orWhere(fn ($z) => $z->where('x.expense_date', $date)->where('x.id', '<', $i->id)));
        if ($period === 'per_day') {
            $q->where('x.expense_report_id', $r->id)->where('x.expense_date', $date);
        } elseif ($period === 'per_trip') {
            $q->where('x.expense_report_id', $r->id);
        } else {
            $q->join('expense_reports as rr', 'rr.id', '=', 'x.expense_report_id')->where('rr.employment_id', $r->employment_id)->whereNull('rr.deleted_at')
                ->whereNotIn('rr.status', ['cancelled', 'rejected'])->where('rr.currency', $r->currency)
                ->whereRaw("date_trunc('month', x.expense_date) = date_trunc('month', ?::date)", [$date]);
        }
        $sum = $q->sum(DB::raw('coalesce(x.amount_in_report_currency, 0)'));

        return BigDecimal::of((string) $sum);
    }

    private function zoneOf(\stdClass $r): ?string
    {
        if ($r->travel_request_id === null) {
            return null;
        }
        $z = DB::table('travel_requests')->where('id', $r->travel_request_id)->value('destination_zone');

        return $z === null ? null : (string) $z;
    }

    /** GAS-5 · Al aprobar finanzas la rendición, el anticipo vinculado queda rendido con su saldo. */
    private function settleLinkedAdvance(\stdClass $r): void
    {
        if ($r->travel_request_id === null) {
            return;
        }
        $adv = DB::table('expense_advances')->where('travel_request_id', $r->travel_request_id)->whereIn('status', ['paid', 'pending_settlement', 'overdue'])->first();
        if ($adv !== null) {
            app(TravelAdvances::class)->settleWith($adv, $r);
        }
    }

    private function entityCurrency(?string $entityId): string
    {
        $c = $entityId === null ? null : DB::table('legal_entities')->where('id', $entityId)->value('currency');

        return is_string($c) && $c !== '' ? $c : 'PEN';
    }

    public function employeeName(string $employmentId): string
    {
        $p = DB::table('employments as e')->join('people as p', 'p.id', '=', 'e.person_id')->where('e.id', $employmentId)
            ->first(['p.first_names', 'p.paternal_surname', 'p.maternal_surname']);

        return $p === null ? '' : trim($p->first_names.' '.$p->paternal_surname.' '.($p->maternal_surname ?? ''));
    }
}
