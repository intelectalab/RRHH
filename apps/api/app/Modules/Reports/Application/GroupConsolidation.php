<?php

namespace App\Modules\Reports\Application;

use App\Shared\Exceptions\AyniException;
use App\Shared\Money\CurrencyConverter;
use App\Shared\Money\Money;
use App\Shared\Setup\CountryPackManifest;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * PAI-4 · Consolidado de un grupo con empresas en varios países: por empresa, su país, el paquete con el que calcula
 * (RN-PAI-02), su dotación y el costo laboral de su última planilla cerrada convertido a la moneda de reporte con el
 * tipo de cambio de la fecha (CFG-7). El consolidado dice la moneda y cada tipo de cambio usado. El valor original
 * nunca se altera; sin permiso de planilla, el costo no viaja (regla 6).
 */
final class GroupConsolidation
{
    public function __construct(private readonly CurrencyConverter $converter) {}

    /**
     * @return array<string, mixed>
     */
    public function build(string $currency, string $asOf, bool $withCost): array
    {
        if (! DB::table('currencies')->where('code', $currency)->exists()) {
            throw new AyniException('validation_failed', 422, (string) trans('reports.group.unknown_currency'),
                [['field' => 'currency', 'rule' => 'exists', 'message' => (string) trans('reports.group.unknown_currency')]]);
        }
        $entities = [];
        $rates = [];
        $headcount = 0;
        $cost = BigDecimal::zero();
        $missing = false;
        foreach (DB::table('legal_entities')->whereNull('deleted_at')->orderBy('legal_name')->get(['id', 'legal_name', 'country_code', 'currency']) as $e) {
            $country = strtoupper((string) $e->country_code);
            $pack = DB::table('tenant_country_packs')->where('status', 'active')
                ->where(fn ($q) => $q->where('legal_entity_id', $e->id)->orWhereNull('legal_entity_id'))
                ->whereIn('country_pack_code', [(string) (CountryPackManifest::forCountry($country)['code'] ?? '')])
                ->orderByRaw('legal_entity_id IS NULL')->first(['country_pack_code', 'installed_version']);
            $people = DB::table('employments')->where('legal_entity_id', $e->id)->whereNull('deleted_at')->where('status', 'active')->count();
            $headcount += $people;
            $row = [
                'legal_entity_id' => (string) $e->id, 'legal_name' => (string) $e->legal_name, 'country_code' => $country,
                'country_pack' => $pack?->country_pack_code, 'country_pack_version' => $pack?->installed_version,
                'payroll_available' => CountryPackManifest::payrollAvailable($country), 'headcount' => $people,
            ];
            if ($withCost) {
                $row += $this->cost((string) $e->id, $currency, $asOf, $rates, $missing, $cost);
            }
            $entities[] = $row;
        }

        return [
            'reporting_currency' => $currency, 'as_of' => $asOf, 'headcount' => $headcount, 'entities' => $entities,
            'total_cost' => $withCost ? ['amount' => (string) $cost->toScale(2, RoundingMode::HALF_UP), 'currency' => $currency] : null,
            'cost_incomplete' => $withCost && $missing, 'exchange_rates' => array_values($rates),
        ];
    }

    /**
     * Costo laboral de la última planilla cerrada de la empresa, en su moneda y en la de reporte.
     *
     * @param  array<string, array<string, mixed>>  $rates
     * @return array<string, mixed>
     */
    private function cost(string $entityId, string $currency, string $asOf, array &$rates, bool &$missing, BigDecimal &$total): array
    {
        $run = DB::table('payroll_runs as r')->join('payroll_periods as p', 'p.id', '=', 'r.payroll_period_id')
            ->join('payroll_groups as g', 'g.id', '=', 'p.payroll_group_id')
            ->where('g.legal_entity_id', $entityId)->whereIn('p.status', ['closed', 'paid', 'accounted'])->where('p.kind', 'regular')
            ->whereIn('r.kind', ['calculation', 'recalculation'])->whereNotIn('r.status', ['discarded', 'failed'])
            ->orderByDesc('p.period_year')->orderByDesc('p.period_number')->orderByDesc('r.run_number')
            ->first(['r.totals', 'p.period_year', 'p.period_number']);
        $totals = $run === null ? null : json_decode((string) $run->totals, true);
        if (! is_array($totals) || ! isset($totals['employer_cost'], $totals['currency'])) {
            return ['cost_period' => null, 'cost' => null, 'cost_converted' => null];
        }
        $original = new Money((string) $totals['employer_cost'], (string) $totals['currency']);
        $period = sprintf('%04d-%02d', $run->period_year, $run->period_number);
        try {
            $c = $this->converter->convert($original, $currency, $asOf);
        } catch (Throwable) {
            $missing = true;

            return ['cost_period' => $period, 'cost' => ['amount' => $original->amount, 'currency' => $original->currency], 'cost_converted' => null];
        }
        $total = $total->plus($c['converted']->amount);
        if ($original->currency !== $currency) {
            $rates[$original->currency.'>'.$currency] = ['from' => $original->currency, 'to' => $currency, 'rate' => $c['rate'],
                'rate_date' => $c['rate_date'], 'referential' => $c['referential']];
        }

        return ['cost_period' => $period, 'cost' => ['amount' => $original->amount, 'currency' => $original->currency],
            'cost_converted' => ['amount' => $c['converted']->amount, 'currency' => $currency]];
    }
}
