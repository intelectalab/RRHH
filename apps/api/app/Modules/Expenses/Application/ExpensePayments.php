<?php

namespace App\Modules\Expenses\Application;

use App\Shared\Audit\AuditLogger;
use App\Shared\Labor\PaymentAccounts;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\OutboxService;
use App\Shared\Payroll\JournalEntryViews;
use App\Shared\Payroll\PaymentBatches;
use App\Shared\Settings\ParameterResolver;
use App\Shared\Tenancy\TenancyScope;
use App\Shared\Time\LocalDate;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * GAS-6 · Reembolso por el lote de pagos existente (tipo «expense») y asiento contable por centro de costo.
 *
 *  - El lote agrupa los informes aprobados por finanzas con pago por tesorería, por banco de la cuenta de abono vigente y
 *    por moneda; cada colaborador es un abono por la suma de sus informes. El archivo, la descarga y la confirmación son
 *    las del lote de pagos de planilla (mismos formatos bancarios). Al confirmarse el lote, los informes abonados pasan
 *    a pagado (suscriptor de payment_batch.confirmed); los abonos rechazados liberan el informe para otro lote.
 *  - El asiento (fuente «expense») carga el gasto a la cuenta de su categoría por centro de costo y abona la cuenta por
 *    pagar al personal (parámetro gastos.cuenta_por_pagar_personal). Las cuentas que faltan quedan como reglas
 *    pendientes, igual que en la planilla, y se exporta con el mismo mecanismo (/journal-entries/{id}/export).
 */
final class ExpensePayments
{
    public function __construct(
        private readonly ExpenseReports $reports,
        private readonly PaymentAccounts $accounts,
        private readonly PaymentBatches $payments,
        private readonly JournalEntryViews $entries,
        private readonly ParameterResolver $parameters,
        private readonly AuditLogger $audit,
        private readonly OutboxService $outbox,
    ) {}

    /**
     * @param  array<string, mixed>  $in
     * @return array<string, mixed>
     */
    public function createBatches(string $userId, array $in): array
    {
        $entity = is_string($in['legal_entity_id'] ?? null) ? $in['legal_entity_id'] : '';
        if ($entity === '' || ! DB::table('legal_entities')->where('id', $entity)->exists()) {
            throw ExpensesAccess::invalid('legal_entity_id', (string) trans('expenses.validation.reference', ['field' => 'legal_entity_id']));
        }
        $date = $in['payment_date'] ?? LocalDate::string();
        if (! is_string($date) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1) {
            throw ExpensesAccess::invalid('payment_date', (string) trans('expenses.validation.date'));
        }
        $q = DB::table('expense_reports')->whereNull('deleted_at')->where('status', 'finance_approved')->where('payment_channel', 'treasury')
            ->whereNull('payroll_payment_batch_id')->where('legal_entity_id', $entity)->where('reimbursable_amount', '>', 0);
        if (isset($in['report_ids'])) {
            if (! is_array($in['report_ids']) || $in['report_ids'] === []) {
                throw ExpensesAccess::invalid('report_ids', (string) trans('expenses.payments.reports_invalid'));
            }
            $q->whereIn('id', array_values(array_filter($in['report_ids'], 'is_string')));
        }
        $reports = $q->orderBy('employment_id')->get();
        if ($reports->isEmpty()) {
            throw ExpensesAccess::conflict('nothing_to_pay', (string) trans('expenses.payments.nothing_to_pay'));
        }
        $groups = [];
        $unassigned = [];
        foreach ($reports as $r) {
            $account = $this->accounts->accountAt((string) $r->employment_id, $date);
            if ($account === null) {
                $unassigned[] = ['report_id' => (string) $r->id, 'number' => (string) $r->number, 'employment_id' => (string) $r->employment_id,
                    'employee_name' => $this->reports->employeeName((string) $r->employment_id), 'amount' => ['amount' => (string) $r->reimbursable_amount, 'currency' => (string) $r->currency]];

                continue;
            }
            $groups[$account['bank_code'].'|'.$r->currency][(string) $r->employment_id][] = ['report' => $r, 'account_id' => (string) $account['id']];
        }
        ksort($groups);
        $ids = DB::transaction(function () use ($groups, $entity, $date, $userId): array {
            $tenant = TenancyScope::requireTenant();
            $ids = [];
            foreach ($groups as $key => $byEmployment) {
                [$bank, $currency] = explode('|', $key);
                $total = BigDecimal::zero();
                $batchId = (string) DB::table('payroll_payment_batches')->insertGetId(['tenant_id' => $tenant, 'legal_entity_id' => $entity, 'kind' => 'expense',
                    'channel' => 'bank_file', 'bank_code' => $bank, 'status' => 'draft', 'total_amount' => '0', 'currency' => $currency, 'payment_date' => $date,
                    'items_count' => count($byEmployment)]);
                foreach ($byEmployment as $employment => $rows) {
                    $sum = array_reduce($rows, fn (BigDecimal $c, array $x): BigDecimal => $c->plus(BigDecimal::of((string) $x['report']->reimbursable_amount)), BigDecimal::zero());
                    $numbers = implode(' ', array_map(fn (array $x): string => (string) $x['report']->number, $rows));
                    $itemId = (string) DB::table('payroll_payment_items')->insertGetId(['tenant_id' => $tenant, 'payroll_payment_batch_id' => $batchId,
                        'employment_id' => $employment, 'person_bank_account_id' => $rows[0]['account_id'], 'amount' => (string) $sum, 'currency' => $currency,
                        'status' => 'pending', 'reference' => mb_substr($numbers, 0, 200)]);
                    DB::table('expense_reports')->whereIn('id', array_map(fn (array $x): string => (string) $x['report']->id, $rows))
                        ->update(['payroll_payment_batch_id' => $batchId, 'payroll_payment_item_id' => $itemId, 'updated_at' => now()]);
                    $total = $total->plus($sum);
                }
                DB::table('payroll_payment_batches')->where('id', $batchId)->update(['total_amount' => (string) $total]);
                $this->audit->record('expense_payment_batch.created', 'payroll_payment_batch', $batchId, null,
                    ['bank_code' => $bank, 'currency' => $currency, 'items' => count($byEmployment), 'total' => (string) $total, 'requested_by' => $userId]);
                $ids[] = $batchId;
            }

            return $ids;
        });

        return ['batches' => array_map(fn (string $id): array => $this->payments->show($id, true), $ids), 'unassigned' => $unassigned];
    }

    /**
     * Lotes de reembolso (los de tipo «expense»), sin los montos de cada abono en el listado.
     *
     * @param  array<string, string>  $filters
     * @return list<array<string, mixed>>
     */
    public function batches(array $filters): array
    {
        return array_values(DB::table('payroll_payment_batches')->where('kind', 'expense')
            ->when(isset($filters['status']), fn ($q) => $q->where('status', $filters['status']))
            ->when(isset($filters['legal_entity_id']), fn ($q) => $q->where('legal_entity_id', $filters['legal_entity_id']))
            ->orderByDesc('created_at')->limit(200)->pluck('id')->map(fn ($id): array => $this->payments->show((string) $id, true, false))->all());
    }

    /** @return array<string, mixed> */
    public function batch(string $id): array
    {
        $this->expenseBatch($id);

        return $this->payments->show($id, true) + ['reports' => $this->batchReports($id)];
    }

    /** @return array<string, mixed> */
    public function generate(string $id, string $userId, string $format): array
    {
        $this->expenseBatch($id);

        return $this->payments->generate($id, $userId, $format);
    }

    /** @return array{name: string, mime: string, contents: string} */
    public function download(string $id, string $userId): array
    {
        $this->expenseBatch($id);

        return $this->payments->download($id, $userId);
    }

    /**
     * @param  list<array{employment_id: string, reason: string}>  $rejected
     * @return array<string, mixed>
     */
    public function confirm(string $id, string $userId, string $reference, ?string $paymentDate, array $rejected): array
    {
        $this->expenseBatch($id);
        $out = $this->payments->confirm($id, $userId, $reference, $paymentDate, $rejected);
        // El suscriptor de payment_batch.confirmed hace lo mismo; aquí se aplica de inmediato (idempotente).
        $paid = DB::table('payroll_payment_items')->where('payroll_payment_batch_id', $id)->where('status', 'paid')->pluck('id')->map(fn ($v): string => (string) $v)->all();
        $date = (string) ($out['payment_date'] ?? LocalDate::string());
        DB::transaction(fn (): int => $this->onBatchConfirmed($id, array_values($paid), $date));

        return $out + ['reports' => $this->batchReports($id)];
    }

    /**
     * Anular el lote libera sus informes para otro lote.
     *
     * @return array<string, mixed>
     */
    public function cancel(string $id, ?string $reason): array
    {
        $this->expenseBatch($id);

        return DB::transaction(function () use ($id, $reason): array {
            $out = $this->payments->cancel($id, $reason);
            DB::table('expense_reports')->where('payroll_payment_batch_id', $id)->where('status', 'finance_approved')
                ->update(['payroll_payment_batch_id' => null, 'payroll_payment_item_id' => null, 'updated_at' => now()]);

            return $out;
        });
    }

    private function expenseBatch(string $id): void
    {
        if (preg_match('/^[0-9a-f-]{36}$/i', $id) !== 1 || ! DB::table('payroll_payment_batches')->where('id', $id)->where('kind', 'expense')->exists()) {
            throw ExpensesAccess::notFound();
        }
    }

    /** @return list<array<string, mixed>> */
    private function batchReports(string $id): array
    {
        return array_values(DB::table('expense_reports')->where('payroll_payment_batch_id', $id)->orderBy('number')->get()
            ->map(fn (\stdClass $r): array => ['id' => (string) $r->id, 'number' => (string) $r->number, 'status' => (string) $r->status,
                'employment_id' => (string) $r->employment_id, 'reimbursable' => ['amount' => (string) $r->reimbursable_amount, 'currency' => (string) $r->currency]])->all());
    }

    /**
     * Al confirmarse un lote de gastos: abonados → pagado; rechazados → libres para otro lote.
     *
     * @param  list<string>  $paidItemIds
     */
    public function onBatchConfirmed(string $batchId, array $paidItemIds, string $paymentDate): int
    {
        $count = 0;
        foreach (DB::table('expense_reports')->where('payroll_payment_batch_id', $batchId)->whereNull('deleted_at')->get() as $r) {
            if ($r->status !== 'finance_approved') {
                continue;
            }
            if (in_array((string) $r->payroll_payment_item_id, $paidItemIds, true)) {
                $this->reports->pay($r, $paymentDate, $batchId);
                $count++;
            } else {
                DB::table('expense_reports')->where('id', $r->id)->update(['payroll_payment_batch_id' => null, 'payroll_payment_item_id' => null, 'updated_at' => now()]);
                $this->audit->record('expense_report.payment_rejected', 'expense_report', (string) $r->id, ['payroll_payment_batch_id' => $batchId], ['payroll_payment_batch_id' => null]);
            }
        }

        return $count;
    }

    /**
     * Asiento de los informes aprobados del mes por empresa (una sola vez por informe).
     *
     * @param  array<string, mixed>  $in
     * @return array<string, mixed>
     */
    public function createEntry(string $userId, array $in): array
    {
        $entity = is_string($in['legal_entity_id'] ?? null) ? $in['legal_entity_id'] : '';
        if ($entity === '' || ! DB::table('legal_entities')->where('id', $entity)->exists()) {
            throw ExpensesAccess::invalid('legal_entity_id', (string) trans('expenses.validation.reference', ['field' => 'legal_entity_id']));
        }
        $period = $in['period_code'] ?? null;
        if (! is_string($period) || preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $period) !== 1) {
            throw ExpensesAccess::invalid('period_code', (string) trans('expenses.payments.period_invalid'));
        }
        $from = $period.'-01';
        $to = CarbonImmutable::parse($from)->endOfMonth()->toDateString();
        $reports = DB::table('expense_reports')->whereNull('deleted_at')->where('legal_entity_id', $entity)->whereIn('status', ['finance_approved', 'paid'])
            ->whereNull('journal_entry_id')->whereRaw('(finance_decided_at AT TIME ZONE ?)::date BETWEEN ?::date AND ?::date', [LocalDate::timezone(), $from, $to])->orderBy('number')->get();
        if ($reports->isEmpty()) {
            throw ExpensesAccess::conflict('nothing_to_account', (string) trans('expenses.payments.nothing_to_account'));
        }
        $payable = $this->parameters->value('gastos.cuenta_por_pagar_personal', $entity);
        $payable = is_string($payable) && trim($payable) !== '' ? trim($payable) : null;

        return DB::transaction(function () use ($reports, $entity, $period, $to, $payable, $userId): array {
            $tenant = TenancyScope::requireTenant();
            $currencies = $reports->pluck('currency')->unique()->values()->all();
            $currency = (string) ($currencies[0] ?? 'PEN');
            $entryId = (string) DB::table('journal_entries')->insertGetId(['tenant_id' => $tenant, 'legal_entity_id' => $entity, 'source' => 'expense',
                'period_code' => $period, 'entry_date' => $to, 'description' => (string) trans('expenses.payments.entry_description', ['period' => $period]),
                'status' => 'draft', 'currency' => $currency, 'created_by_user_id' => $userId]);
            $lines = [];
            $missing = [];
            foreach ($reports as $r) {
                if ((string) $r->currency !== $currency) {
                    continue;
                }
                $items = DB::table('expense_items as i')->join('expense_categories as c', 'c.id', '=', 'i.expense_category_id')
                    ->leftJoin('accounting_accounts as a', 'a.id', '=', 'c.accounting_account_id')->where('i.expense_report_id', $r->id)->where('i.is_reimbursable', true)
                    ->get(['i.reimbursable_amount', 'i.cost_center_id', 'c.code as category_code', 'c.name as category_name', 'a.code as account_code', 'a.id as account_id']);
                foreach ($items as $i) {
                    $amount = BigDecimal::of((string) ($i->reimbursable_amount ?? '0'));
                    if ($amount->isZero()) {
                        continue;
                    }
                    if ($i->account_code === null || $payable === null) {
                        $code = $i->account_code === null ? (string) $i->category_code : 'gastos.cuenta_por_pagar_personal';
                        $m = $missing[$code] ?? ['concept_code' => $code, 'concept_name' => $i->account_code === null ? (string) $i->category_name : (string) trans('expenses.payments.payable_account'), 'amount' => BigDecimal::zero()];
                        $m['amount'] = $m['amount']->plus($amount);
                        $missing[$code] = $m;

                        continue;
                    }
                    $cc = $i->cost_center_id ?? $r->cost_center_id;
                    foreach ([[(string) $i->account_code, $i->account_id, $amount, BigDecimal::zero(), $cc, (string) $i->category_name], [$payable, null, BigDecimal::zero(), $amount, $cc, (string) trans('expenses.payments.payable_account')]] as [$acc, $accId, $d, $c, $center, $desc]) {
                        $k = $acc.'|'.($center ?? '').'|'.($d->isZero() ? 'C' : 'D');
                        $lines[$k] ??= ['account_code' => $acc, 'account_id' => $accId, 'cost_center_id' => $center, 'debit' => BigDecimal::zero(), 'credit' => BigDecimal::zero(), 'description' => $desc];
                        $lines[$k]['debit'] = $lines[$k]['debit']->plus($d);
                        $lines[$k]['credit'] = $lines[$k]['credit']->plus($c);
                    }
                }
                DB::table('expense_reports')->where('id', $r->id)->update(['journal_entry_id' => $entryId, 'updated_at' => now()]);
            }
            $debit = BigDecimal::zero();
            $credit = BigDecimal::zero();
            foreach ($lines as $l) {
                $accId = $l['account_id'] ?? DB::table('accounting_accounts')->whereNull('deleted_at')->where('code', $l['account_code'])
                    ->where(fn ($w) => $w->whereNull('legal_entity_id')->orWhere('legal_entity_id', $entity))->value('id');
                DB::table('journal_entry_lines')->insert(['tenant_id' => $tenant, 'journal_entry_id' => $entryId, 'account_code' => $l['account_code'],
                    'accounting_account_id' => $accId, 'cost_center_id' => $l['cost_center_id'], 'debit' => (string) $l['debit'], 'credit' => (string) $l['credit'],
                    'currency' => $currency, 'description' => $l['description']]);
                $debit = $debit->plus($l['debit']);
                $credit = $credit->plus($l['credit']);
            }
            $missingOut = array_values(array_map(fn (array $m): array => ['concept_code' => $m['concept_code'], 'concept_name' => $m['concept_name'],
                'amount' => ['amount' => (string) $m['amount']->toScale(2), 'currency' => $currency]], $missing));
            DB::table('journal_entries')->where('id', $entryId)->update(['total_debit' => (string) $debit, 'total_credit' => (string) $credit,
                'balanced' => $debit->isEqualTo($credit), 'missing_rules' => $missingOut === [] ? null : json_encode($missingOut)]);
            $this->audit->record('journal_entry.generated', 'journal_entry', $entryId, null, ['source' => 'expense', 'period_code' => $period,
                'total_debit' => (string) $debit, 'total_credit' => (string) $credit, 'reports' => $reports->count(), 'missing_rules' => array_column($missingOut, 'concept_code')]);
            $this->outbox->record(DomainEventTypes::ACCOUNTING_ENTRY_GENERATED, 'journal_entry', $entryId, ['journal_entry_id' => $entryId, 'source' => 'expense', 'period_code' => $period]);

            return $this->entries->show($entryId);
        });
    }
}
