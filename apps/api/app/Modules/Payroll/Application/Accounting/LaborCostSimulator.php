<?php

namespace App\Modules\Payroll\Application\Accounting;

use App\Modules\Payroll\Application\PayrollEngine;
use App\Modules\Payroll\Infrastructure\Setup\PayrollConceptsPackComponent;
use App\Shared\Tenancy\TenancyScope;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * PRV-5 · Simulador público de costo laboral del sitio comercial.
 *
 * El cálculo no tiene fórmula propia (regla 11: nada se calcula en el navegador, y tampoco aquí aparte del
 * motor): arma un caso de prueba en la organización fija de simulación (sembrada por migración, suspendida y sin
 * usuarios) dentro de una transacción que siempre se revierte —empresa, relación con el sueldo indicado y conceptos
 * del paquete de país— y corre el mismo motor de
 * planilla para el mes, la gratificación y la CTS. Así el resultado coincide con el que daría la planilla para el
 * mismo caso y no queda ningún dato guardado (ni personal: el simulador no pide nombre ni documento). Cada monto
 * lleva los parámetros legales con su valor, vigencia y norma.
 */
final class LaborCostSimulator
{
    public const PENSION = ['onp', 'afp'];

    /** Organización de sistema del simulador (migración 2026_12_06_400001); solo se escribe en ella dentro de la transacción revertida. */
    public const SIMULATION_TENANT = '019a0000-0000-7000-8000-00000000c0a7';

    public function __construct(
        private readonly PayrollEngine $engine,
        private readonly PayrollConceptsPackComponent $concepts,
    ) {}

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function simulate(array $input): array
    {
        $salary = $input['monthly_salary'] ?? null;
        $errors = [];
        if (! is_numeric($salary) || BigDecimal::of((string) $salary)->isLessThanOrEqualTo(0) || BigDecimal::of((string) $salary)->getScale() > 2
            || BigDecimal::of((string) $salary)->isGreaterThan(BigDecimal::of('9999999'))) {
            $errors['monthly_salary'] = [(string) trans('payroll.simulator.invalid_salary')];
        }
        // Regímenes del paquete de país (catálogo labor_regimes), no una lista en el código.
        $regime = $input['labor_regime'] ?? null;
        if (! is_string($regime) || ! DB::table('labor_regimes')->where('country_code', 'PE')->where('code', $regime)->exists()) {
            $errors['labor_regime'] = [(string) trans('validation.in', ['attribute' => 'labor_regime'])];
        }
        $pension = $input['pension_system'] ?? 'onp';
        if (! in_array($pension, self::PENSION, true)) {
            $errors['pension_system'] = [(string) trans('validation.in', ['attribute' => 'pension_system'])];
        }
        $family = $input['family_allowance'] ?? false;
        if (! is_bool($family)) {
            $errors['family_allowance'] = [(string) trans('validation.boolean', ['attribute' => 'family_allowance'])];
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
        $salary = (string) BigDecimal::of((string) $salary)->toScale(2);
        $today = CarbonImmutable::now('America/Lima');
        $month = $today->startOfMonth();
        $overrides = ['sistema_pension' => (string) $pension, 'afp_comision_tipo' => $pension === 'afp' ? 'flow' : '', 'sistema_salud' => 'essalud',
            'tiene_asignacion_familiar' => $family, 'hijos_asignacion_familiar' => $family ? '1' : '0'];

        DB::beginTransaction();
        try {
            $tenant = self::SIMULATION_TENANT;
            if (! TenancyScope::runAs($tenant, fn (): bool => DB::table('current_tenant')->exists())) {
                throw new \RuntimeException('labor_cost_simulation_tenant_missing');
            }

            return TenancyScope::runAs($tenant, function () use ($tenant, $regime, $salary, $month, $overrides, $pension, $family): array {
                $this->concepts->apply('PE', null);
                $entity = (string) Str::uuid();
                DB::table('legal_entities')->insert(['id' => $entity, 'tenant_id' => $tenant, 'legal_name' => 'Simulación', 'country_code' => 'PE',
                    'tax_id' => '20'.str_pad((string) random_int(0, 999999999), 9, '0', STR_PAD_LEFT), 'currency' => 'PEN', 'timezone' => 'America/Lima', 'status' => 'active']);
                // Hace dos años: un semestre completo para la gratificación y la CTS.
                $hire = $month->subYears(2)->toDateString();
                DB::table('legal_entity_regimes')->insert(['tenant_id' => $tenant, 'legal_entity_id' => $entity, 'labor_regime_code' => $regime,
                    'accreditation_status' => 'not_required', 'valid_from' => $hire]);
                $person = (string) DB::table('people')->insertGetId(['tenant_id' => $tenant, 'first_names' => 'Simulación', 'paternal_surname' => 'Simulación']);
                $emp = (string) DB::table('employments')->insertGetId(['tenant_id' => $tenant, 'person_id' => $person, 'legal_entity_id' => $entity,
                    'employee_code' => 'SIM-'.Str::lower(Str::random(10)), 'hire_date' => $hire, 'status' => 'active']);
                DB::table('employment_compensations')->insert(['tenant_id' => $tenant, 'employment_id' => $emp, 'base_salary' => $salary, 'currency' => 'PEN', 'valid_from' => $hire]);
                DB::table('employment_pension_affiliations')->insert(['tenant_id' => $tenant, 'employment_id' => $emp, 'pension_system' => $pension,
                    'commission_scheme' => $pension === 'afp' ? 'flow' : null, 'valid_from' => $hire]);

                $regular = $this->engine->calculate($emp, $month->toDateString(), $month->endOfMonth()->toDateString(), 'regular', null, $overrides);
                // Gratificación y CTS del último semestre cerrado (julio / diciembre y mayo / noviembre).
                $gm = self::lastOf($month, [7, 12]);
                $cm = self::lastOf($month, [5, 11]);
                $g = $this->engine->calculate($emp, $gm->toDateString(), $gm->endOfMonth()->toDateString(), 'gratification', null, $overrides);
                $c = $this->engine->calculate($emp, $cm->toDateString(), $cm->endOfMonth()->toDateString(), 'cts', null, $overrides);

                return $this->present($salary, (string) $regime, (string) $pension, (bool) $family, $month->format('Y-m'), $regular['result'], $g['result'], $c['result']);
            });
        } catch (Throwable $e) {
            DB::rollBack();

            throw $e;
        } finally {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
        }
    }

    /**
     * Último mes de pago (o depósito) del beneficio a la fecha: julio o diciembre; mayo o noviembre.
     *
     * @param  list<int>  $months
     */
    private static function lastOf(CarbonImmutable $month, array $months): CarbonImmutable
    {
        $d = $month;
        while (! in_array((int) $d->month, $months, true)) {
            $d = $d->subMonth();
        }

        return $d->startOfMonth();
    }

    /**
     * Costo de un proceso de beneficio: ingresos, beneficios y aportes del empleador de sus líneas.
     *
     * @param  array<string, mixed>  $r
     */
    private static function cost(array $r): BigDecimal
    {
        $sum = BigDecimal::zero();
        if (($r['status'] ?? '') !== 'calculated') {
            return $sum;
        }
        foreach ($r['lines'] as $l) {
            if (in_array($l['kind'], ['earning', 'benefit', 'employer_contribution'], true)) {
                $sum = $sum->plus(BigDecimal::of((string) $l['amount']['amount']));
            }
        }

        return $sum;
    }

    /**
     * @param  array<string, mixed>  $regular
     * @param  array<string, mixed>  $grat
     * @param  array<string, mixed>  $cts
     * @return array<string, mixed>
     */
    private function present(string $salary, string $regime, string $pension, bool $family, string $month, array $regular, array $grat, array $cts): array
    {
        $line = fn (array $l, string $process) => [
            'process' => $process, 'concept_code' => (string) $l['concept_code'], 'concept_name' => (string) $l['concept_name'], 'kind' => (string) $l['kind'],
            'amount' => $l['amount'],
            'parameters' => array_values(array_map(fn (array $p) => ['code' => (string) ($p['code'] ?? ''), 'value' => $p['value'] ?? null,
                'unit' => $p['unit'] ?? null, 'valid_from' => $p['valid_from'] ?? null, 'legal_source' => $p['legal_source'] ?? null,
                'pending_validation' => (bool) ($p['pending_validation'] ?? false)], (array) ($l['trace']['parameters'] ?? []))),
        ];
        $lines = [];
        foreach ([['regular', $regular], ['gratification', $grat], ['cts', $cts]] as [$process, $r]) {
            if (($r['status'] ?? '') !== 'calculated') {
                continue;
            }
            foreach ($r['lines'] as $l) {
                if (BigDecimal::of((string) $l['amount']['amount'])->isZero()) {
                    continue;
                }
                $lines[] = $line($l, $process);
            }
        }
        $t = fn (array $r, string $k) => BigDecimal::of((string) ($r['totals'][$k] ?? '0'));
        $monthlyEmployer = $t($regular, 'employer_cost');
        // Gratificaciones: dos al año; CTS: dos depósitos semestrales al año.
        $gratYear = self::cost($grat)->multipliedBy(2);
        $ctsYear = self::cost($cts)->multipliedBy(2);
        $annual = $monthlyEmployer->multipliedBy(12)->plus($gratYear)->plus($ctsYear);
        $m = fn (BigDecimal $v) => ['amount' => (string) $v->toScale(2, RoundingMode::HALF_UP), 'currency' => 'PEN'];
        $warnings = [];
        foreach ([$regular, $grat, $cts] as $r) {
            foreach ((array) ($r['warnings'] ?? []) as $w) {
                $warnings[($w['code'] ?? '').'|'.($w['parameter'] ?? '')] = ['code' => (string) ($w['code'] ?? ''), 'parameter' => $w['parameter'] ?? null, 'message' => (string) ($w['message'] ?? '')];
            }
        }

        return [
            'input' => ['monthly_salary' => ['amount' => $salary, 'currency' => 'PEN'], 'labor_regime' => $regime, 'pension_system' => $pension, 'family_allowance' => $family],
            'as_of' => $month,
            'monthly' => ['gross' => $m($t($regular, 'earnings')), 'employee_deductions' => $m($t($regular, 'deductions')), 'net' => $m($t($regular, 'net')),
                'employer_contributions' => $m($t($regular, 'employer_contributions')), 'employer_cost' => $m($monthlyEmployer)],
            'annual' => ['remuneration_and_contributions' => $m($monthlyEmployer->multipliedBy(12)), 'gratifications' => $m($gratYear), 'cts' => $m($ctsYear), 'total' => $m($annual)],
            'average_monthly_cost' => $m($annual->dividedBy(12, 2, RoundingMode::HALF_UP)),
            'lines' => $lines, 'warnings' => array_values($warnings),
            'engine_version' => (string) ($regular['engine_version'] ?? ''), 'pack_version' => $regular['pack_version'] ?? null,
        ];
    }
}
