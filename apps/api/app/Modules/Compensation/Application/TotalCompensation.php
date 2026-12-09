<?php

namespace App\Modules\Compensation\Application;

use App\Shared\Vigencia\EffectiveDated;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * COM-1 · Compensación total de una relación laboral, leída de la fuente única (C-11): no guarda otra copia.
 *
 * - Fijo mensual: sueldo base vigente (employment_compensations) más los conceptos fijos recurrentes vigentes
 *   (employment_compensation_items), a la fecha.
 * - Anual: lo efectivamente calculado en planilla en los 12 meses anteriores a la fecha, por tipo de concepto
 *   (ingresos remunerativos y no remunerativos, beneficios), sumando las líneas de las corridas aprobadas o cerradas.
 *   Así el total anual sale de los conceptos de planilla y no de una fórmula propia (criterio de COM-1).
 * - Historia: cada registro de compensación con su vigencia, motivo y variación frente al anterior.
 */
final class TotalCompensation
{
    public function __construct(private readonly BandResolver $bands) {}

    /**
     * @return array<string, mixed>
     */
    public function of(string $employmentId, string $asOf): array
    {
        $comp = $this->bands->compensationAt($employmentId, $asOf);
        $items = DB::table('employment_compensation_items as i')->join('payroll_concepts as c', 'c.id', '=', 'i.payroll_concept_id')
            ->where('i.employment_id', $employmentId);
        EffectiveDated::applyAsOf($items, $asOf, 'i.valid_from', 'i.valid_to');
        $items = $items->orderBy('c.name')->get(['c.code', 'c.name', 'c.kind', 'c.is_remunerative', 'i.amount', 'i.currency', 'i.percentage']);

        $monthly = [];
        $components = [];
        if ($comp !== null) {
            $monthly[(string) $comp->currency] = BigDecimal::of((string) $comp->base_salary);
        }
        foreach ($items as $i) {
            $components[] = [
                'concept_code' => (string) $i->code,
                'concept_name' => (string) $i->name,
                'kind' => (string) $i->kind,
                'is_remunerative' => (bool) $i->is_remunerative,
                'amount' => $i->amount === null ? null : self::money((string) $i->amount, (string) ($i->currency ?? ($comp === null ? 'PEN' : $comp->currency))),
                'percentage' => $i->percentage === null ? null : (string) $i->percentage,
            ];
            if ($i->amount !== null) {
                $cur = (string) ($i->currency ?? ($comp === null ? 'PEN' : $comp->currency));
                $monthly[$cur] = ($monthly[$cur] ?? BigDecimal::zero())->plus((string) $i->amount);
            }
        }

        $to = CarbonImmutable::parse($asOf);
        $from = $to->subYear()->addDay();
        $paid = DB::table('payroll_run_lines as l')
            ->join('payroll_run_employments as re', 're.id', '=', 'l.payroll_run_employment_id')
            ->join('payroll_runs as r', 'r.id', '=', 'l.payroll_run_id')
            ->join('payroll_periods as p', 'p.id', '=', 'r.payroll_period_id')
            ->join('payroll_concepts as c', 'c.id', '=', 'l.payroll_concept_id')
            ->where('re.employment_id', $employmentId)
            ->whereIn('r.status', ['approved', 'closed'])
            ->whereIn('c.kind', ['earning', 'benefit'])
            ->whereBetween('p.ends_on', [$from->toDateString(), $to->toDateString()])
            ->groupBy('c.kind', 'c.is_remunerative', 'l.currency')
            ->get([DB::raw('c.kind'), DB::raw('c.is_remunerative'), DB::raw('l.currency'), DB::raw('sum(l.amount)::text as total')]);
        $annual = [];
        foreach ($paid as $row) {
            $group = $row->kind === 'benefit' ? 'benefits' : ((bool) $row->is_remunerative ? 'remunerative' : 'non_remunerative');
            $annual[] = ['group' => $group, 'amount' => self::money((string) $row->total, (string) $row->currency)];
        }

        return [
            'employment_id' => $employmentId,
            'as_of' => $asOf,
            'base_salary' => $comp === null ? null : self::money((string) $comp->base_salary, (string) $comp->currency),
            'salary_basis' => $comp?->salary_basis,
            'components' => $components,
            'monthly_fixed_total' => array_map(fn (string $cur): array => self::money((string) $monthly[$cur], $cur), array_keys($monthly)),
            'annual_paid' => [
                'from' => $from->toDateString(),
                'to' => $to->toDateString(),
                'by_group' => $annual,
                'totals' => $this->totals($annual),
            ],
            'history' => $this->history($employmentId),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function history(string $employmentId): array
    {
        $rows = DB::table('employment_compensations')->where('employment_id', $employmentId)->whereNull('deleted_at')
            ->orderBy('valid_from')->get(['id', 'base_salary', 'currency', 'pay_frequency', 'salary_basis', 'change_reason', 'valid_from', 'valid_to', 'compensation_review_proposal_id']);
        $out = [];
        $prev = null;
        foreach ($rows as $r) {
            $change = null;
            if ($prev !== null && $prev->currency === $r->currency && BigDecimal::of((string) $prev->base_salary)->isPositive()) {
                $change = (string) BigDecimal::of((string) $r->base_salary)->minus((string) $prev->base_salary)->multipliedBy(100)
                    ->dividedBy((string) $prev->base_salary, 2, RoundingMode::HALF_UP);
            }
            $out[] = [
                'id' => $r->id,
                'base_salary' => self::money((string) $r->base_salary, (string) $r->currency),
                'pay_frequency' => $r->pay_frequency,
                'salary_basis' => $r->salary_basis,
                'change_reason' => $r->change_reason,
                'change_pct' => $change,
                'compensation_review_proposal_id' => $r->compensation_review_proposal_id,
                'valid_from' => substr((string) $r->valid_from, 0, 10),
                'valid_to' => $r->valid_to === null ? null : substr((string) $r->valid_to, 0, 10),
            ];
            $prev = $r;
        }

        return array_reverse($out);
    }

    /**
     * @param  list<array{group: string, amount: array{amount: string, currency: string}}>  $groups
     * @return list<array{amount: string, currency: string}>
     */
    private function totals(array $groups): array
    {
        $sum = [];
        foreach ($groups as $g) {
            $c = $g['amount']['currency'];
            $sum[$c] = ($sum[$c] ?? BigDecimal::zero())->plus($g['amount']['amount']);
        }

        return array_map(fn (string $c): array => self::money((string) $sum[$c], $c), array_keys($sum));
    }

    /**
     * @return array{amount: string, currency: string}
     */
    private static function money(string $amount, string $currency): array
    {
        return ['amount' => (string) BigDecimal::of($amount)->toScale(2, RoundingMode::HALF_UP), 'currency' => $currency];
    }
}
