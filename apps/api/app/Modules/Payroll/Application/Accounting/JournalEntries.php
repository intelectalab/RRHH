<?php

namespace App\Modules\Payroll\Application\Accounting;

use App\Modules\Payroll\Application\ConceptAccounting;
use App\Modules\Payroll\Domain\JournalEntryStateMachine;
use App\Shared\Audit\AuditLogger;
use App\Shared\Exceptions\AyniException;
use App\Shared\Exceptions\InvalidTransitionException;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\OutboxService;
use App\Shared\Payroll\JournalEntryViews;
use App\Shared\Tenancy\TenancyScope;
use App\Shared\Time\LocalDate;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * PRV-2 · Asiento contable de planilla y de provisiones.
 *
 * Cada línea de resultado con importe se contabiliza con la regla de su concepto (CPT-4: cuenta de debe y de
 * haber por empresa, centro de costo y categoría, la más específica) y se reparte por los centros de costo
 * vigentes de la relación (RN-PRV-05). Por eso cada regla genera un par debe/haber del mismo monto y el asiento
 * cuadra; un concepto con importe y sin regla deja el asiento incompleto y lo señala (RN-PRV-01, RN-PRV-02).
 * Las líneas se guardan con concepto y relación para abrir cada cuenta hasta su origen, y se presentan
 * agrupadas por cuenta y centro de costo.
 */
final class JournalEntries implements JournalEntryViews
{
    /** Conceptos que no se contabilizan. */
    private const NO_ACCOUNTING = ['informative'];

    public function __construct(
        private readonly ConceptAccounting $accounting,
        private readonly CostAllocation $costs,
        private readonly JournalEntryStateMachine $machine,
        private readonly AuditLogger $audit,
        private readonly OutboxService $outbox,
    ) {}

    /**
     * Asiento del periodo cerrado (idempotente: si ya hay uno vigente lo devuelve; el borrador se regenera).
     *
     * @return array<string, mixed>
     */
    public function fromPayrollPeriod(string $periodId, ?string $userId, bool $regenerate = false): array
    {
        $p = DB::table('payroll_periods AS p')->join('payroll_groups AS g', 'g.id', '=', 'p.payroll_group_id')->where('p.id', $periodId)
            ->first(['p.id', 'p.status', 'p.ends_on', 'p.period_year', 'p.period_number', 'p.kind', 'g.legal_entity_id', 'g.currency']);
        if ($p === null) {
            throw new AyniException('not_found', 404, (string) trans('errors.not_found'));
        }
        $run = DB::table('payroll_runs')->where('payroll_period_id', $periodId)->where('status', 'closed')->orderByDesc('run_number')->value('id');
        if ($run === null || ! in_array((string) $p->status, ['closed', 'paid', 'accounted'], true)) {
            throw new AyniException('period_not_closed', 409, (string) trans('payroll.accounting.period_not_closed'));
        }
        $current = $this->current('payroll_period_id', $periodId);
        if ($current !== null && ! ($regenerate && $current->status === 'draft')) {
            return $this->show((string) $current->id);
        }
        $date = substr((string) $p->ends_on, 0, 10);
        $rows = DB::table('payroll_run_lines AS l')->join('payroll_run_employments AS re', 're.id', '=', 'l.payroll_run_employment_id')
            ->join('payroll_concepts AS c', 'c.id', '=', 'l.payroll_concept_id')->where('l.payroll_run_id', $run)
            ->whereNotIn('c.kind', self::NO_ACCOUNTING)->orderBy('re.employment_id')->orderBy('c.code')
            ->get(['re.employment_id', 'c.id AS concept_id', 'c.code', 'c.name', 'l.amount', 'l.currency']);
        $items = [];
        foreach ($rows as $r) {
            $items[] = ['employment_id' => (string) $r->employment_id, 'concept_id' => (string) $r->concept_id, 'code' => (string) $r->code,
                'name' => (string) $r->name, 'amount' => BigDecimal::of((string) $r->amount), 'currency' => (string) $r->currency];
        }
        $period = sprintf('%04d-%02d', (int) $p->period_year, (int) $p->period_number);
        $description = (string) trans('payroll.accounting.payroll_entry', ['period' => $period, 'kind' => (string) $p->kind]);

        return DB::transaction(function () use ($current, $p, $periodId, $period, $date, $items, $description, $userId): array {
            if ($current !== null) {
                $this->voidEntry((string) $current->id, (string) trans('payroll.accounting.regenerated'));
            }

            return $this->create((string) $p->legal_entity_id, 'payroll', $period, $date, $description, (string) $p->currency, $items,
                ['payroll_period_id' => $periodId], $userId);
        });
    }

    /**
     * Asiento de la provisión mensual (gasto contra pasivo, con el concepto «provision» de cada beneficio).
     *
     * @return array<string, mixed>|null
     */
    public function fromProvisionRun(string $runId, ?string $userId): ?array
    {
        $run = DB::table('provision_runs')->where('id', $runId)->first();
        if ($run === null) {
            return null;
        }
        $current = $this->current('provision_run_id', $runId);
        if ($current !== null && $current->status !== 'draft') {
            return $this->show((string) $current->id);
        }
        $concepts = DB::table('payroll_concepts')->whereNull('deleted_at')->whereIn('code', array_values(ProvisionRuns::ACCOUNTING_CONCEPT))->pluck('id', 'code');
        $names = DB::table('payroll_concepts')->whereNull('deleted_at')->whereIn('code', array_values(ProvisionRuns::ACCOUNTING_CONCEPT))->pluck('name', 'code');
        $items = [];
        foreach (DB::table('provision_lines')->where('provision_run_id', $runId)->orderBy('employment_id')->orderBy('kind')->get() as $l) {
            $code = ProvisionRuns::ACCOUNTING_CONCEPT[(string) $l->kind] ?? null;
            if ($code === null) {
                continue;
            }
            $items[] = ['employment_id' => (string) $l->employment_id, 'concept_id' => isset($concepts[$code]) ? (string) $concepts[$code] : null,
                'code' => $code, 'name' => (string) ($names[$code] ?? $code), 'amount' => BigDecimal::of((string) $l->amount), 'currency' => (string) $l->currency];
        }
        $date = CarbonImmutable::parse($run->period_code.'-01')->endOfMonth()->toDateString();
        $currency = (string) ($run->currency ?? 'PEN');
        if ($current !== null) {
            $this->voidEntry((string) $current->id, (string) trans('payroll.accounting.regenerated'));
        }

        return $this->create((string) $run->legal_entity_id, 'provision', (string) $run->period_code, $date,
            (string) trans('payroll.accounting.provision_entry', ['period' => (string) $run->period_code]), $currency, $items,
            ['provision_run_id' => $runId, 'payroll_period_id' => $run->payroll_period_id], $userId);
    }

    /**
     * @param  list<array{employment_id: string, concept_id: string|null, code: string, name: string, amount: BigDecimal, currency: string}>  $items
     * @param  array<string, mixed>  $links
     * @return array<string, mixed>
     */
    private function create(string $entity, string $source, string $period, string $date, string $description, string $currency, array $items, array $links, ?string $userId): array
    {
        $tenant = TenancyScope::requireTenant();
        $entryId = (string) DB::table('journal_entries')->insertGetId(['tenant_id' => $tenant, 'legal_entity_id' => $entity, 'source' => $source,
            'period_code' => $period, 'entry_date' => $date, 'description' => $description, 'status' => 'draft', 'currency' => $currency,
            'created_by_user_id' => $userId] + $links);
        $missing = [];
        $debit = BigDecimal::zero();
        $credit = BigDecimal::zero();
        $rules = [];
        foreach ($items as $it) {
            if ($it['amount']->isZero()) {
                continue;
            }
            foreach ($this->costs->split($it['employment_id'], $date, $it['amount']) as $part) {
                $key = ($it['concept_id'] ?? $it['code']).'|'.($part['cost_center_id'] ?? '');
                $rule = $rules[$key] ??= ($it['concept_id'] === null ? null : $this->accounting->resolve($it['concept_id'], $entity, $part['cost_center_id'], null, $date));
                if ($rule === null) {
                    $m = $missing[$it['code']] ?? ['concept_code' => $it['code'], 'concept_name' => $it['name'], 'amount' => BigDecimal::zero()];
                    $m['amount'] = $m['amount']->plus($part['amount']);
                    $missing[$it['code']] = $m;

                    continue;
                }
                // Un importe negativo (crédito, reversa) invierte las cuentas.
                $value = $part['amount']->abs();
                [$dr, $cr] = $part['amount']->isNegative() ? [$rule['credit_account_code'], $rule['debit_account_code']] : [$rule['debit_account_code'], $rule['credit_account_code']];
                foreach ([[$dr, $value, BigDecimal::zero()], [$cr, BigDecimal::zero(), $value]] as [$account, $d, $c]) {
                    DB::table('journal_entry_lines')->insert(['tenant_id' => $tenant, 'journal_entry_id' => $entryId, 'account_code' => $account,
                        'accounting_account_id' => $this->accountId($entity, $account), 'cost_center_id' => $part['cost_center_id'],
                        'debit' => (string) $d, 'credit' => (string) $c, 'currency' => $it['currency'], 'description' => $it['name'],
                        'payroll_concept_id' => $it['concept_id'], 'employment_id' => $it['employment_id']]);
                }
                $debit = $debit->plus($value);
                $credit = $credit->plus($value);
            }
        }
        $missingOut = array_values(array_map(fn ($m) => ['concept_code' => $m['concept_code'], 'concept_name' => $m['concept_name'],
            'amount' => ['amount' => (string) $m['amount']->toScale(2), 'currency' => $currency]], $missing));
        DB::table('journal_entries')->where('id', $entryId)->update(['total_debit' => (string) $debit, 'total_credit' => (string) $credit,
            'balanced' => $debit->isEqualTo($credit), 'missing_rules' => $missingOut === [] ? null : json_encode($missingOut)]);
        $this->audit->record('journal_entry.generated', 'journal_entry', $entryId, null, ['source' => $source, 'period_code' => $period,
            'total_debit' => (string) $debit, 'total_credit' => (string) $credit, 'missing_rules' => array_column($missingOut, 'concept_code')]);
        $this->outbox->record(DomainEventTypes::ACCOUNTING_ENTRY_GENERATED, 'journal_entry', $entryId, ['journal_entry_id' => $entryId, 'source' => $source, 'period_code' => $period]);

        return $this->show($entryId);
    }

    private function accountId(string $entity, string $code): ?string
    {
        $id = DB::table('accounting_accounts')->whereNull('deleted_at')->where('code', $code)
            ->where(fn ($w) => $w->whereNull('legal_entity_id')->orWhere('legal_entity_id', $entity))->orderByRaw('legal_entity_id IS NULL')->value('id');

        return $id === null ? null : (string) $id;
    }

    /** Asiento vigente de un origen: el más reciente no anulado que no fue revertido. */
    private function current(string $column, string $id): ?\stdClass
    {
        $reversed = DB::table('journal_entries')->whereNotNull('reverses_entry_id')->pluck('reverses_entry_id')->map(fn ($v) => (string) $v)->all();

        return DB::table('journal_entries')->where($column, $id)->whereNull('reverses_entry_id')->where('status', '<>', 'voided')
            ->when($reversed !== [], fn ($q) => $q->whereNotIn('id', $reversed))->orderByDesc('created_at')->first();
    }

    private function voidEntry(string $id, string $reason): void
    {
        DB::table('journal_entries')->where('id', $id)->update(['status' => 'voided', 'void_reason' => $reason]);
        $this->audit->record('journal_entry.voided', 'journal_entry', $id, ['status' => 'draft'], ['status' => 'voided'], $reason);
    }

    /**
     * RN-PRV-07 · Periodo reabierto: el asiento no exportado se anula; el exportado queda marcado para reenvío
     * y exige reversa.
     */
    public function onPeriodReopened(string $periodId): void
    {
        DB::transaction(function () use ($periodId): void {
            foreach (DB::table('journal_entries')->where('payroll_period_id', $periodId)->where('source', 'payroll')->whereNull('reverses_entry_id')->where('status', '<>', 'voided')->get(['id', 'status']) as $e) {
                if (in_array((string) $e->status, ['draft', 'approved'], true)) {
                    $this->voidEntry((string) $e->id, (string) trans('payroll.accounting.reopened'));
                } elseif (! DB::table('journal_entries')->where('reverses_entry_id', $e->id)->exists()) {
                    DB::table('journal_entries')->where('id', $e->id)->update(['resend_required' => true]);
                    $this->audit->record('journal_entry.resend_required', 'journal_entry', (string) $e->id, ['resend_required' => false], ['resend_required' => true]);
                }
            }
        });
    }

    /**
     * RN-PRV-06 · Reversa de un asiento exportado o contabilizado: otro asiento con debe y haber invertidos.
     *
     * @return array<string, mixed>
     */
    public function reverse(string $id, ?string $userId, ?string $reason): array
    {
        return DB::transaction(function () use ($id, $userId, $reason): array {
            $e = DB::table('journal_entries')->where('id', $id)->lockForUpdate()->first();
            if ($e === null) {
                throw new AyniException('not_found', 404, (string) trans('errors.not_found'));
            }
            if (! $this->machine->can((string) $e->status, 'reverse') || $e->reverses_entry_id !== null || DB::table('journal_entries')->where('reverses_entry_id', $id)->exists()) {
                throw new InvalidTransitionException((string) $e->status, $this->allowed($e));
            }
            $tenant = TenancyScope::requireTenant();
            $newId = (string) DB::table('journal_entries')->insertGetId(['tenant_id' => $tenant, 'legal_entity_id' => $e->legal_entity_id, 'source' => $e->source,
                'payroll_period_id' => $e->payroll_period_id, 'provision_run_id' => $e->provision_run_id, 'period_code' => $e->period_code,
                'entry_date' => LocalDate::string(), 'description' => (string) trans('payroll.accounting.reversal', ['description' => (string) $e->description]),
                'status' => 'draft', 'total_debit' => $e->total_credit, 'total_credit' => $e->total_debit, 'currency' => $e->currency,
                'balanced' => $e->balanced, 'reverses_entry_id' => $id, 'created_by_user_id' => $userId]);
            foreach (DB::table('journal_entry_lines')->where('journal_entry_id', $id)->get() as $l) {
                DB::table('journal_entry_lines')->insert(['tenant_id' => $tenant, 'journal_entry_id' => $newId, 'account_code' => $l->account_code,
                    'accounting_account_id' => $l->accounting_account_id, 'cost_center_id' => $l->cost_center_id, 'debit' => $l->credit, 'credit' => $l->debit,
                    'currency' => $l->currency, 'description' => $l->description, 'payroll_concept_id' => $l->payroll_concept_id, 'employment_id' => $l->employment_id]);
            }
            DB::table('journal_entries')->where('id', $id)->update(['resend_required' => false]);
            $this->audit->record('journal_entry.reversed', 'journal_entry', $id, ['status' => (string) $e->status], ['reversal_entry_id' => $newId], $reason);
            $this->outbox->record(DomainEventTypes::ACCOUNTING_ENTRY_GENERATED, 'journal_entry', $newId, ['journal_entry_id' => $newId, 'source' => (string) $e->source, 'period_code' => (string) $e->period_code]);

            return $this->show($newId);
        });
    }

    /**
     * Contabilizado con la referencia del ERP (paso 5 del flujo).
     *
     * @return array<string, mixed>
     */
    public function post(string $id, ?string $reference): array
    {
        return DB::transaction(function () use ($id, $reference): array {
            $e = $this->lockExportable($id, 'post');
            DB::table('journal_entries')->where('id', $id)->update(['status' => 'posted', 'posted_at' => now(), 'external_reference' => $reference ?? $e->external_reference]);
            $this->audit->record('journal_entry.posted', 'journal_entry', $id, ['status' => (string) $e->status], ['status' => 'posted', 'external_reference' => $reference]);

            return $this->show($id);
        });
    }

    /** RN-PRV-01 · Solo se exporta o contabiliza un asiento que cuadra y no tiene conceptos sin regla. */
    public function lockExportable(string $id, string $action): \stdClass
    {
        $e = DB::table('journal_entries')->where('id', $id)->lockForUpdate()->first();
        if ($e === null) {
            throw new AyniException('not_found', 404, (string) trans('errors.not_found'));
        }
        if (! $this->machine->can((string) $e->status, $action)) {
            throw new InvalidTransitionException((string) $e->status, $this->allowed($e));
        }
        if (! (bool) $e->balanced || $e->missing_rules !== null) {
            throw new AyniException('entry_incomplete', 409, (string) trans('payroll.accounting.incomplete'), [], [
                'missing_rules' => json_decode((string) ($e->missing_rules ?? '[]'), true)]);
        }

        return $e;
    }

    /**
     * @return list<string>
     */
    public function allowed(\stdClass $e): array
    {
        $out = [];
        $reversed = $e->reverses_entry_id !== null || DB::table('journal_entries')->where('reverses_entry_id', $e->id)->exists();
        foreach ($this->machine->allowedActions((string) $e->status) as $a) {
            if ($a === 'void' || ($a === 'reverse' && $reversed) || (in_array($a, ['export', 'post'], true) && (! (bool) $e->balanced || $e->missing_rules !== null))) {
                continue;
            }
            $out[] = $a;
        }

        return $out;
    }

    /**
     * @return array<string, mixed>
     */
    public function show(string $id): array
    {
        $e = DB::table('journal_entries')->where('id', $id)->first();
        if ($e === null) {
            throw new AyniException('not_found', 404, (string) trans('errors.not_found'));
        }

        return $this->present($e, true);
    }

    /**
     * @return array<string, mixed>
     */
    public function present(\stdClass $e, bool $withLines): array
    {
        $cur = (string) $e->currency;
        $out = [
            'id' => (string) $e->id, 'legal_entity_id' => (string) $e->legal_entity_id, 'source' => (string) $e->source, 'period' => (string) $e->period_code,
            'entry_date' => substr((string) $e->entry_date, 0, 10), 'description' => $e->description,
            'payroll_period_id' => $e->payroll_period_id === null ? null : (string) $e->payroll_period_id,
            'provision_run_id' => $e->provision_run_id === null ? null : (string) $e->provision_run_id,
            'status' => (string) $e->status, 'balanced' => (bool) $e->balanced, 'complete' => $e->missing_rules === null,
            'missing_rules' => json_decode((string) ($e->missing_rules ?? '[]'), true),
            'total_debit' => ['amount' => (string) BigDecimal::of((string) ($e->total_debit ?? '0'))->toScale(2), 'currency' => $cur],
            'total_credit' => ['amount' => (string) BigDecimal::of((string) ($e->total_credit ?? '0'))->toScale(2), 'currency' => $cur],
            'currency' => $cur, 'external_reference' => $e->external_reference, 'resend_required' => (bool) $e->resend_required,
            'exported_at' => $e->exported_at === null ? null : CarbonImmutable::parse((string) $e->exported_at)->toIso8601String(),
            'posted_at' => $e->posted_at === null ? null : CarbonImmutable::parse((string) $e->posted_at)->toIso8601String(),
            'reverses_entry_id' => $e->reverses_entry_id === null ? null : (string) $e->reverses_entry_id,
            'void_reason' => $e->void_reason, 'allowed_actions' => $this->allowed($e),
        ];
        if ($withLines) {
            $out['lines'] = $this->grouped((string) $e->id, $cur);
        }

        return $out;
    }

    /**
     * Líneas agrupadas por cuenta y centro de costo (lo que ve el contador).
     *
     * @return list<array<string, mixed>>
     */
    public function grouped(string $id, string $currency): array
    {
        $rows = DB::table('journal_entry_lines AS l')->leftJoin('cost_centers AS cc', 'cc.id', '=', 'l.cost_center_id')
            ->leftJoin('accounting_accounts AS a', 'a.id', '=', 'l.accounting_account_id')->where('l.journal_entry_id', $id)
            ->groupBy('l.account_code', 'l.cost_center_id', 'cc.code', 'a.name')
            ->orderBy('l.account_code')->orderBy('cc.code')
            ->selectRaw('l.account_code, a.name AS account_name, l.cost_center_id, cc.code AS cost_center_code, SUM(l.debit) AS debit, SUM(l.credit) AS credit, COUNT(DISTINCT l.payroll_concept_id) AS concepts')
            ->get();

        return array_values($rows->map(fn ($r) => ['account_code' => (string) $r->account_code, 'account_name' => $r->account_name,
            'cost_center_id' => $r->cost_center_id === null ? null : (string) $r->cost_center_id, 'cost_center_code' => $r->cost_center_code,
            'debit' => ['amount' => (string) BigDecimal::of((string) $r->debit)->toScale(2), 'currency' => $currency],
            'credit' => ['amount' => (string) BigDecimal::of((string) $r->credit)->toScale(2), 'currency' => $currency],
            'concepts' => (int) $r->concepts])->all());
    }

    /**
     * Detalle de una línea agrupada hasta los conceptos y, con permiso de sueldos, los trabajadores.
     *
     * @param  list<string>|null  $employmentIds  null = sin detalle por trabajador
     * @return array<string, mixed>
     */
    public function drilldown(string $id, ?string $accountCode, ?string $costCenterId, ?array $employmentIds): array
    {
        $entry = $this->show($id);
        $cur = (string) $entry['currency'];
        $base = DB::table('journal_entry_lines AS l')->where('l.journal_entry_id', $id)
            ->when($accountCode !== null, fn ($q) => $q->where('l.account_code', $accountCode))
            ->when($costCenterId !== null, fn ($q) => $q->where('l.cost_center_id', $costCenterId));
        $concepts = (clone $base)->leftJoin('payroll_concepts AS c', 'c.id', '=', 'l.payroll_concept_id')
            ->groupBy('l.account_code', 'l.payroll_concept_id', 'c.code', 'c.name')->orderBy('l.account_code')->orderBy('c.code')
            ->selectRaw('l.account_code, l.payroll_concept_id, c.code, c.name, SUM(l.debit) AS debit, SUM(l.credit) AS credit, COUNT(DISTINCT l.employment_id) AS employments')
            ->get()->map(fn ($r) => ['account_code' => (string) $r->account_code, 'concept_id' => $r->payroll_concept_id === null ? null : (string) $r->payroll_concept_id,
                'concept_code' => $r->code, 'concept_name' => $r->name,
                'debit' => ['amount' => (string) BigDecimal::of((string) $r->debit)->toScale(2), 'currency' => $cur],
                'credit' => ['amount' => (string) BigDecimal::of((string) $r->credit)->toScale(2), 'currency' => $cur],
                'employments' => (int) $r->employments])->values()->all();
        $workers = null;
        if ($employmentIds !== null) {
            $workers = (clone $base)->join('employments AS e', 'e.id', '=', 'l.employment_id')->join('people AS p', 'p.id', '=', 'e.person_id')
                ->leftJoin('payroll_concepts AS c', 'c.id', '=', 'l.payroll_concept_id')->whereIn('l.employment_id', $employmentIds)
                ->groupBy('l.account_code', 'l.employment_id', 'e.employee_code', 'p.first_names', 'p.paternal_surname', 'c.code')
                ->orderBy('l.account_code')->orderBy('e.employee_code')->orderBy('c.code')
                ->selectRaw("l.account_code, l.employment_id, e.employee_code, CONCAT_WS(' ', p.first_names, p.paternal_surname) AS name, c.code, SUM(l.debit) AS debit, SUM(l.credit) AS credit")
                ->get()->map(fn ($r) => ['account_code' => (string) $r->account_code, 'employment_id' => (string) $r->employment_id,
                    'employee_code' => $r->employee_code, 'employee_name' => (string) $r->name, 'concept_code' => $r->code,
                    'debit' => ['amount' => (string) BigDecimal::of((string) $r->debit)->toScale(2), 'currency' => $cur],
                    'credit' => ['amount' => (string) BigDecimal::of((string) $r->credit)->toScale(2), 'currency' => $cur]])->values()->all();
        }

        return ['journal_entry_id' => $id, 'account_code' => $accountCode, 'cost_center_id' => $costCenterId, 'concepts' => $concepts, 'employments' => $workers];
    }
}
