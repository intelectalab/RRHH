<?php

namespace App\Modules\Payroll\Application\Accounting;

use App\Shared\Vigencia\EffectiveDated;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Facades\DB;

/**
 * RN-PRV-05 · Reparto del costo de una relación entre centros de costo con los porcentajes vigentes a la fecha
 * (employment_cost_distributions). Sin reparto vigente, todo va sin centro de costo.
 */
final class CostAllocation
{
    /** @var array<string, list<array{cost_center_id: string|null, percentage: string}>> */
    private array $cache = [];

    /**
     * @return list<array{cost_center_id: string|null, percentage: string}>
     */
    public function for(string $employmentId, string $date): array
    {
        $key = $employmentId.'|'.$date;
        if (isset($this->cache[$key])) {
            return $this->cache[$key];
        }
        $q = DB::table('employment_cost_distributions')->where('employment_id', $employmentId);
        EffectiveDated::applyAsOf($q, $date, 'valid_from', 'valid_to');
        $dist = $q->orderByDesc('valid_from')->value('id');
        $out = [];
        if ($dist !== null) {
            foreach (DB::table('employment_cost_distribution_lines')->where('employment_cost_distribution_id', $dist)->orderByDesc('percentage')->orderBy('cost_center_id')->get(['cost_center_id', 'percentage']) as $l) {
                $out[] = ['cost_center_id' => (string) $l->cost_center_id, 'percentage' => (string) $l->percentage];
            }
        }

        if ($out === []) {
            // Sin reparto: el centro de costo de la asignación vigente (o ninguno).
            $a = DB::table('employment_assignments')->where('employment_id', $employmentId)->whereNull('deleted_at');
            EffectiveDated::applyAsOf($a, $date, 'valid_from', 'valid_to');
            $cc = $a->orderByDesc('valid_from')->value('cost_center_id');
            $out = [['cost_center_id' => $cc === null ? null : (string) $cc, 'percentage' => '100']];
        }

        return $this->cache[$key] = $out;
    }

    /** Centro de costo principal (el de mayor porcentaje). */
    public function main(string $employmentId, string $date): ?string
    {
        return $this->for($employmentId, $date)[0]['cost_center_id'];
    }

    /**
     * Reparte un monto por los porcentajes; el redondeo se ajusta en la última parte para que la suma sea exacta.
     *
     * @return list<array{cost_center_id: string|null, amount: BigDecimal}>
     */
    public function split(string $employmentId, string $date, BigDecimal $amount): array
    {
        $parts = $this->for($employmentId, $date);
        $out = [];
        $rest = $amount;
        foreach ($parts as $i => $p) {
            $share = $i === count($parts) - 1 ? $rest
                : $amount->multipliedBy(BigDecimal::of($p['percentage']))->dividedBy(100, 2, RoundingMode::HALF_UP);
            $rest = $rest->minus($share);
            $out[] = ['cost_center_id' => $p['cost_center_id'], 'amount' => $share];
        }

        return $out;
    }
}
