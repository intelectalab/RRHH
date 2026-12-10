<?php

namespace App\Modules\Benefits\Application;

use App\Shared\Payroll\BenefitPayrollCharges;
use App\Shared\Permissions\ModuleGate;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * BNF-5 · Beneficios con efecto en planilla y costo de beneficios.
 *
 *  - Cada inscripción activa en el rango aporta su copago (concepto de descuento del beneficio) y, si la empresa lo
 *    paga como ingreso, su aporte (concepto de ingreso con sus afectaciones · RN-BNF-05). El monto es el mensual del
 *    plan o del beneficio, proporcional a los días de vigencia de la inscripción dentro del rango (días calendario).
 *  - Una inscripción terminada deja de generar cargos desde el día siguiente a su fin (RN-BNF-04).
 *  - Sin el módulo de beneficios contratado no hay cargos.
 *  - El costo de beneficios se reporta por unidad (asignación vigente a la fecha) con el permiso de costo.
 */
final class BenefitCharges implements BenefitPayrollCharges
{
    public function __construct(private readonly ModuleGate $modules, private readonly BenefitCatalog $catalog) {}

    public function charges(string $employmentId, string $from, string $to): array
    {
        if ($this->modules->accessTo('benefits') === ModuleGate::NONE) {
            return [];
        }
        $start = CarbonImmutable::parse($from);
        $end = CarbonImmutable::parse($to);
        $days = (int) $start->diffInDays($end) + 1;
        $rows = DB::table('benefit_enrollments as e')->join('benefits as b', 'b.id', '=', 'e.benefit_id')
            ->leftJoin('benefit_plans as p', 'p.id', '=', 'e.benefit_plan_id')
            ->where('e.employment_id', $employmentId)->whereIn('e.status', ['active', 'ended'])
            ->where('e.starts_on', '<=', $to)->where(fn ($w) => $w->whereNull('e.ends_on')->orWhere('e.ends_on', '>=', $from))
            ->orderBy('e.starts_on')
            ->get(['e.id', 'e.starts_on', 'e.ends_on', 'b.id as benefit_id', 'b.name', 'b.currency', 'b.cost_employee', 'b.cost_employer', 'b.payroll_concept_id',
                'b.employer_payroll_concept_id', 'e.benefit_plan_id', 'p.cost_employee as plan_employee', 'p.cost_employer as plan_employer', 'p.currency as plan_currency']);
        $out = [];
        foreach ($rows as $r) {
            $a = max($start, CarbonImmutable::parse((string) $r->starts_on));
            $b = $r->ends_on === null ? $end : min($end, CarbonImmutable::parse((string) $r->ends_on));
            $active = (int) $a->diffInDays($b, false) + 1;
            if ($active <= 0) {
                continue;
            }
            $currency = $this->catalog->currency($r->benefit_plan_id !== null ? ($r->plan_currency ?? $r->currency) : $r->currency);
            foreach ([['employee', $r->benefit_plan_id !== null ? $r->plan_employee : $r->cost_employee, $r->payroll_concept_id],
                ['employer', $r->benefit_plan_id !== null ? $r->plan_employer : $r->cost_employer, $r->employer_payroll_concept_id]] as [$kind, $monthly, $concept]) {
                if ($monthly === null || $concept === null || ! BigDecimal::of((string) $monthly)->isPositive()) {
                    continue;
                }
                $amount = BigDecimal::of((string) $monthly)->multipliedBy($active)->dividedBy($days, 2, RoundingMode::HALF_UP);
                if ($amount->isPositive()) {
                    $out[] = ['enrollment_id' => (string) $r->id, 'benefit_id' => (string) $r->benefit_id, 'benefit_name' => (string) $r->name, 'kind' => $kind,
                        'concept_id' => (string) $concept, 'amount' => (string) $amount, 'currency' => $currency];
                }
            }
        }

        return $out;
    }

    /**
     * BNF-5 · Costo mensual de beneficios por unidad (empresa y trabajador), a una fecha, de las inscripciones activas.
     *
     * @return array{as_of: string, units: list<array<string, mixed>>, totals: array<string, mixed>}
     */
    public function costByUnit(string $asOf, ?string $legalEntityId): array
    {
        $rows = DB::table('benefit_enrollments as e')->join('benefits as b', 'b.id', '=', 'e.benefit_id')
            ->leftJoin('benefit_plans as p', 'p.id', '=', 'e.benefit_plan_id')
            ->join('employments as em', 'em.id', '=', 'e.employment_id')
            ->join('employment_assignments as a', function ($j) use ($asOf): void {
                $j->on('a.employment_id', '=', 'e.employment_id')->where('a.valid_from', '<=', $asOf)
                    ->where(fn ($w) => $w->whereNull('a.valid_to')->orWhere('a.valid_to', '>=', $asOf))->whereNull('a.deleted_at');
            })
            ->join('org_units as u', 'u.id', '=', 'a.org_unit_id')
            ->where('e.status', 'active')->where('e.starts_on', '<=', $asOf)->where(fn ($w) => $w->whereNull('e.ends_on')->orWhere('e.ends_on', '>=', $asOf))
            ->when($legalEntityId !== null, fn ($q) => $q->where('em.legal_entity_id', $legalEntityId))
            ->get(['u.id as unit_id', 'u.name as unit_name', 'b.currency', 'e.benefit_plan_id', 'b.cost_employer', 'b.cost_employee',
                'p.cost_employer as plan_employer', 'p.cost_employee as plan_employee', 'p.currency as plan_currency', 'e.employment_id']);
        $units = [];
        $totals = [];
        foreach ($rows as $r) {
            $currency = $this->catalog->currency($r->benefit_plan_id !== null ? ($r->plan_currency ?? $r->currency) : $r->currency);
            $key = $r->unit_id.'|'.$currency;
            $units[$key] ??= ['org_unit_id' => (string) $r->unit_id, 'org_unit_name' => (string) $r->unit_name, 'currency' => $currency,
                'employer' => BigDecimal::zero(), 'employee' => BigDecimal::zero(), 'enrollments' => 0, 'people' => []];
            $er = BigDecimal::of((string) (($r->benefit_plan_id !== null ? $r->plan_employer : $r->cost_employer) ?? '0'));
            $ee = BigDecimal::of((string) (($r->benefit_plan_id !== null ? $r->plan_employee : $r->cost_employee) ?? '0'));
            $units[$key]['employer'] = $units[$key]['employer']->plus($er);
            $units[$key]['employee'] = $units[$key]['employee']->plus($ee);
            $units[$key]['enrollments']++;
            $units[$key]['people'][(string) $r->employment_id] = true;
            $totals[$currency] = ($totals[$currency] ?? BigDecimal::zero())->plus($er);
        }
        $list = array_values(array_map(fn (array $u): array => [
            'org_unit_id' => $u['org_unit_id'], 'org_unit_name' => $u['org_unit_name'], 'enrollments' => $u['enrollments'], 'people' => count($u['people']),
            'employer_cost' => ['amount' => (string) $u['employer']->toScale(2), 'currency' => $u['currency']],
            'employee_cost' => ['amount' => (string) $u['employee']->toScale(2), 'currency' => $u['currency']],
        ], $units));
        usort($list, fn (array $a, array $b): int => strcmp($a['org_unit_name'], $b['org_unit_name']));

        return ['as_of' => $asOf, 'units' => $list, 'totals' => ['employer_cost' => array_map(fn (string $c, BigDecimal $v): array => ['amount' => (string) $v->toScale(2), 'currency' => $c], array_keys($totals), $totals)]];
    }
}
