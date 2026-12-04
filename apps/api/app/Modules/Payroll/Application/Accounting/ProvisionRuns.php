<?php

namespace App\Modules\Payroll\Application\Accounting;

use App\Modules\Payroll\Application\PayrollEngine;
use App\Shared\Audit\AuditLogger;
use App\Shared\Exceptions\AyniException;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\OutboxService;
use App\Shared\Tenancy\TenancyScope;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * PRV-1 · Provisión mensual de gratificación (con su bonificación extraordinaria), CTS y vacaciones por relación.
 *
 * RN-PRV-03 · No hay fórmula propia: el acumulado al cierre del mes es lo que daría la liquidación a esa fecha
 * (conceptos truncos del paquete de país, mismos parámetros con vigencia y régimen), sin indemnización ni
 * remuneración del mes. El gasto del mes es acumulado − acumulado del mes anterior + lo pagado en el mes.
 * RN-PRV-04 · Cuando el beneficio se paga en el mes, la provisión acumulada se aplica contra el pago y la
 * diferencia queda como ajuste (conciliación provisión frente a pago).
 */
final class ProvisionRuns
{
    /** Concepto trunco del paquete → tipo de provisión. */
    public const TRUNCATED = [
        'gratificacion_trunca' => 'gratification', 'bonif_extraordinaria_trunca' => 'extraordinary_bonus',
        'cts_trunca' => 'cts', 'vacaciones_truncas' => 'vacation', 'vacaciones_no_gozadas' => 'vacation',
    ];

    /** Concepto con que se paga el beneficio → tipo de provisión que cancela. */
    public const PAID = ['gratificacion' => 'gratification', 'bonif_extraordinaria' => 'extraordinary_bonus', 'cts' => 'cts'];

    /** Concepto de tipo «provision» del paquete con que se contabiliza cada tipo. */
    public const ACCOUNTING_CONCEPT = [
        'gratification' => 'prov_gratificacion', 'extraordinary_bonus' => 'prov_gratificacion', 'cts' => 'prov_cts', 'vacation' => 'prov_vacaciones',
    ];

    public const KINDS = ['gratification', 'extraordinary_bonus', 'cts', 'vacation'];

    public function __construct(
        private readonly PayrollEngine $engine,
        private readonly CostAllocation $costs,
        private readonly JournalEntries $entries,
        private readonly AuditLogger $audit,
        private readonly OutboxService $outbox,
    ) {}

    /**
     * Calcula (o recalcula mientras no esté contabilizada) la provisión de una empresa para un mes AAAA-MM.
     *
     * @return array<string, mixed>
     */
    public function calculate(string $legalEntityId, string $periodCode, ?string $payrollPeriodId, ?string $userId): array
    {
        if (preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $periodCode) !== 1) {
            throw ValidationException::withMessages(['period_code' => [(string) trans('payroll.provisions.invalid_period')]]);
        }
        $entity = DB::table('legal_entities')->where('id', $legalEntityId)->whereNull('deleted_at')->first(['id', 'currency']);
        if ($entity === null) {
            throw ValidationException::withMessages(['legal_entity_id' => [(string) trans('validation.exists', ['attribute' => 'legal_entity_id'])]]);
        }
        $start = CarbonImmutable::parse($periodCode.'-01');
        $end = $start->endOfMonth()->toDateString();
        $existing = DB::table('provision_runs')->where('legal_entity_id', $legalEntityId)->where('period_code', $periodCode)->first();
        if ($existing !== null && in_array((string) $existing->status, ['approved', 'posted'], true)) {
            throw new AyniException('provision_posted', 409, (string) trans('payroll.provisions.posted'));
        }
        if ($existing !== null && DB::table('journal_entries')->where('provision_run_id', $existing->id)->whereIn('status', ['exported', 'posted'])->exists()) {
            throw new AyniException('provision_posted', 409, (string) trans('payroll.provisions.posted'));
        }

        // Cálculo fuera de la transacción: el motor solo lee.
        $employments = DB::table('employments')->where('legal_entity_id', $legalEntityId)->whereNull('deleted_at')
            ->where('hire_date', '<=', $end)->where(fn ($w) => $w->whereNull('termination_date')->orWhere('termination_date', '>', $end))
            ->whereNotIn('status', ['pending', 'cancelled'])->orderBy('id')->pluck('id')->map(fn ($v) => (string) $v)->all();
        $computed = [];
        $warnings = [];
        foreach ($employments as $emp) {
            try {
                $calc = $this->engine->calculate($emp, $start->toDateString(), $end, 'settlement', null, ['liq_indemnizacion' => false, 'remuneracion_del_mes' => false]);
            } catch (Throwable $e) {
                report($e);
                $warnings[] = ['code' => 'employment_failed', 'employment_id' => $emp, 'message' => (string) trans('payroll.provisions.employment_failed')];

                continue;
            }
            $r = $calc['result'];
            if (($r['status'] ?? '') !== 'calculated') {
                $warnings[] = ['code' => 'employment_failed', 'employment_id' => $emp, 'message' => (string) trans('payroll.provisions.employment_failed')];

                continue;
            }
            $byKind = [];
            foreach ($r['lines'] as $line) {
                $kind = self::TRUNCATED[$line['concept_code']] ?? null;
                if ($kind === null) {
                    continue;
                }
                $prev = $byKind[$kind] ?? ['amount' => BigDecimal::zero(), 'trace' => []];
                $byKind[$kind] = ['amount' => $prev['amount']->plus(BigDecimal::of((string) $line['amount']['amount'])),
                    'trace' => array_merge($prev['trace'], [['concept' => $line['concept_code'], 'amount' => $line['amount']['amount'],
                        'formula' => $line['trace']['formula'] ?? null, 'parameters' => $line['trace']['parameters'] ?? []]])];
            }
            $computed[$emp] = ['lines' => $byKind, 'currency' => (string) ($calc['context']['currency'] ?? $entity->currency),
                'base' => isset($calc['context']['variables']['sueldo']) ? (string) $calc['context']['variables']['sueldo'] : null,
                'engine_version' => $r['engine_version'] ?? null, 'pack_version' => $r['pack_version'] ?? null];
        }
        $paid = $this->paidInMonth($legalEntityId, $start->toDateString(), $end);
        $previousRun = DB::table('provision_runs')->where('legal_entity_id', $legalEntityId)->where('period_code', $start->subMonth()->format('Y-m'))->value('id');
        $previous = [];
        if ($previousRun !== null) {
            foreach (DB::table('provision_lines')->where('provision_run_id', $previousRun)->get(['employment_id', 'kind', 'accumulated_amount']) as $l) {
                $previous[$l->employment_id.'|'.$l->kind] = BigDecimal::of((string) ($l->accumulated_amount ?? '0'));
            }
        }

        return DB::transaction(function () use ($existing, $legalEntityId, $periodCode, $payrollPeriodId, $userId, $entity, $computed, $paid, $previous, $warnings, $end): array {
            $tenant = TenancyScope::requireTenant();
            if ($existing === null) {
                $runId = (string) DB::table('provision_runs')->insertGetId(['tenant_id' => $tenant, 'legal_entity_id' => $legalEntityId,
                    'payroll_period_id' => $payrollPeriodId, 'period_code' => $periodCode, 'status' => 'draft', 'currency' => $entity->currency, 'created_by_user_id' => $userId]);
                $before = null;
            } else {
                $runId = (string) $existing->id;
                $before = ['status' => (string) $existing->status, 'totals' => json_decode((string) ($existing->totals ?? 'null'), true)];
                // Las líneas son el resultado derivado de un cálculo no contabilizado: se reemplazan al recalcular
                // (igual que las líneas de una corrida de planilla); la provisión contabilizada nunca se recalcula.
                DB::table('provision_lines')->where('provision_run_id', $runId)->delete();
            }
            $totals = [];
            foreach (self::KINDS as $k) {
                $totals[$k] = ['amount' => BigDecimal::zero(), 'accumulated' => BigDecimal::zero(), 'previous' => BigDecimal::zero(), 'paid' => BigDecimal::zero(), 'adjustment' => BigDecimal::zero()];
            }
            $currency = (string) $entity->currency;
            $keys = array_unique(array_merge(array_keys($computed), array_map(fn ($k) => explode('|', $k)[0], array_keys($previous)), array_map(fn ($k) => explode('|', $k)[0], array_keys($paid))));
            sort($keys);
            foreach ($keys as $emp) {
                $c = $computed[$emp] ?? ['lines' => [], 'currency' => $currency, 'base' => null, 'engine_version' => null, 'pack_version' => null];
                foreach (self::KINDS as $kind) {
                    $acc = isset($c['lines'][$kind]) ? $c['lines'][$kind]['amount'] : BigDecimal::zero();
                    $prev = $previous[$emp.'|'.$kind] ?? BigDecimal::zero();
                    $pay = $paid[$emp.'|'.$kind] ?? BigDecimal::zero();
                    if ($acc->isZero() && $prev->isZero() && $pay->isZero()) {
                        continue;
                    }
                    $amount = $acc->minus($prev)->plus($pay);
                    $adjust = $pay->isZero() ? null : $pay->minus($prev);
                    DB::table('provision_lines')->insert([
                        'tenant_id' => $tenant, 'provision_run_id' => $runId, 'employment_id' => $emp, 'kind' => $kind,
                        'base_amount' => $c['base'], 'amount' => (string) $amount, 'accumulated_amount' => (string) $acc,
                        'previous_accumulated' => (string) $prev, 'paid_amount' => $pay->isZero() ? null : (string) $pay,
                        'adjustment_amount' => $adjust === null ? null : (string) $adjust, 'currency' => $c['currency'],
                        'cost_center_id' => $this->costs->main($emp, $end),
                        'trace' => json_encode(['as_of' => $end, 'method' => 'truncated_settlement_concepts', 'engine_version' => $c['engine_version'],
                            'pack_version' => $c['pack_version'], 'lines' => $c['lines'][$kind]['trace'] ?? []]),
                    ]);
                    $t = &$totals[$kind];
                    $t['amount'] = $t['amount']->plus($amount);
                    $t['accumulated'] = $t['accumulated']->plus($acc);
                    $t['previous'] = $t['previous']->plus($prev);
                    $t['paid'] = $t['paid']->plus($pay);
                    $t['adjustment'] = $t['adjustment']->plus($adjust ?? BigDecimal::zero());
                    unset($t);
                }
            }
            $out = [];
            foreach ($totals as $k => $t) {
                $out[$k] = array_map(fn (BigDecimal $v) => ['amount' => (string) $v->toScale(2), 'currency' => $currency], $t);
            }
            DB::table('provision_runs')->where('id', $runId)->update(['status' => 'calculated', 'calculated_at' => now(), 'currency' => $currency,
                'payroll_period_id' => $payrollPeriodId ?? ($existing->payroll_period_id ?? null),
                'totals' => json_encode(['by_kind' => $out, 'employments' => count($computed), 'warnings' => $warnings])]);
            $this->audit->record('provision_run.calculated', 'provision_run', $runId, $before, ['status' => 'calculated', 'period_code' => $periodCode]);
            $this->outbox->record(DomainEventTypes::ACCOUNTING_PROVISION_POSTED, 'provision_run', $runId,
                ['provision_run_id' => $runId, 'legal_entity_id' => $legalEntityId, 'period_code' => $periodCode]);
            $this->entries->fromProvisionRun($runId, $userId);

            return $this->show($runId);
        });
    }

    /**
     * Pagos del beneficio en el mes (corridas cerradas de gratificación o CTS con pago o fin en el mes).
     *
     * @return array<string, BigDecimal> employment|kind => monto
     */
    private function paidInMonth(string $legalEntityId, string $from, string $to): array
    {
        $rows = DB::table('payroll_run_lines AS l')->join('payroll_run_employments AS re', 're.id', '=', 'l.payroll_run_employment_id')
            ->join('payroll_runs AS r', 'r.id', '=', 'l.payroll_run_id')->join('payroll_periods AS p', 'p.id', '=', 'r.payroll_period_id')
            ->join('payroll_groups AS g', 'g.id', '=', 'p.payroll_group_id')->join('payroll_concepts AS c', 'c.id', '=', 'l.payroll_concept_id')
            ->where('g.legal_entity_id', $legalEntityId)->where('r.status', 'closed')->whereIn('p.kind', ['gratification', 'cts'])
            ->whereRaw('COALESCE(p.payment_date, p.ends_on) BETWEEN ? AND ?', [$from, $to])->whereIn('c.code', array_keys(self::PAID))
            ->get(['re.employment_id', 'c.code', 'l.amount']);
        $out = [];
        foreach ($rows as $r) {
            $key = $r->employment_id.'|'.self::PAID[(string) $r->code];
            $out[$key] = ($out[$key] ?? BigDecimal::zero())->plus(BigDecimal::of((string) $r->amount));
        }

        return $out;
    }

    /**
     * @return array<string, mixed>
     */
    public function show(string $id): array
    {
        $r = DB::table('provision_runs')->where('id', $id)->first();
        if ($r === null) {
            throw new AyniException('not_found', 404, (string) trans('errors.not_found'));
        }

        return $this->present($r);
    }

    /**
     * @return array<string, mixed>
     */
    public function present(\stdClass $r): array
    {
        $totals = json_decode((string) ($r->totals ?? 'null'), true);

        return [
            'id' => (string) $r->id, 'legal_entity_id' => (string) $r->legal_entity_id, 'period_code' => (string) $r->period_code,
            'payroll_period_id' => $r->payroll_period_id === null ? null : (string) $r->payroll_period_id,
            'status' => (string) $r->status, 'currency' => $r->currency === null ? null : (string) $r->currency,
            'totals' => $totals['by_kind'] ?? [], 'employments' => (int) ($totals['employments'] ?? 0), 'warnings' => $totals['warnings'] ?? [],
            'calculated_at' => $r->calculated_at === null ? null : CarbonImmutable::parse((string) $r->calculated_at)->toIso8601String(),
            'journal_entry_id' => ($e = DB::table('journal_entries')->where('provision_run_id', $r->id)->where('status', '<>', 'voided')->whereNull('reverses_entry_id')->orderByDesc('created_at')->value('id')) === null ? null : (string) $e,
        ];
    }

    /**
     * Conciliación provisión frente a pago por tipo (y por relación cuando se puede ver el sueldo).
     *
     * @param  list<string>|null  $employmentIds  null = sin detalle por persona
     * @return array<string, mixed>
     */
    public function reconciliation(string $id, ?array $employmentIds): array
    {
        $run = $this->show($id);
        $byKind = [];
        foreach ($run['totals'] as $kind => $t) {
            $byKind[] = ['kind' => $kind, 'previous_accumulated' => $t['previous'], 'paid' => $t['paid'], 'adjustment' => $t['adjustment'],
                'accumulated' => $t['accumulated'], 'month_amount' => $t['amount'], 'reconciled' => BigDecimal::of($t['paid']['amount'])->isZero() || BigDecimal::of($t['adjustment']['amount'])->isZero()];
        }
        $detail = null;
        if ($employmentIds !== null) {
            $detail = [];
            $rows = DB::table('provision_lines')->where('provision_run_id', $id)->whereNotNull('paid_amount')->whereIn('employment_id', $employmentIds)
                ->orderBy('employment_id')->orderBy('kind')->get();
            foreach ($rows as $l) {
                $detail[] = ['employment_id' => (string) $l->employment_id, 'kind' => (string) $l->kind,
                    'previous_accumulated' => ['amount' => (string) $l->previous_accumulated, 'currency' => (string) $l->currency],
                    'paid' => ['amount' => (string) $l->paid_amount, 'currency' => (string) $l->currency],
                    'adjustment' => ['amount' => (string) $l->adjustment_amount, 'currency' => (string) $l->currency]];
            }
        }

        return ['provision_run_id' => $id, 'period_code' => $run['period_code'], 'by_kind' => $byKind, 'by_employment' => $detail];
    }
}
