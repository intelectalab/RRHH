<?php

namespace App\Modules\Payroll\Application\Accounting;

use App\Shared\Vigencia\EffectiveDated;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * PRV-4 · Reporte de costo laboral del mes por empresa, unidad y centro de costo.
 *
 * Se lee de las líneas de los asientos vigentes del mes (planilla y provisión), del lado del debe de los
 * conceptos de costo (ingresos, aportes del empleador, beneficios y provisiones): así coincide con el asiento por
 * construcción. Sin permiso de sueldos solo viajan los totales por unidad (la consulta no trae el detalle por
 * persona ni por centro de costo).
 */
final class LaborCostReport
{
    private const COST_KINDS = ['earning', 'employer_contribution', 'benefit', 'provision'];

    /**
     * @param  list<string>|null  $employmentIds  relaciones visibles con permiso de sueldos (null = solo totales por unidad)
     * @return array<string, mixed>
     */
    public function report(string $legalEntityId, string $period, ?array $employmentIds): array
    {
        if (preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $period) !== 1) {
            throw ValidationException::withMessages(['period' => [(string) trans('payroll.provisions.invalid_period')]]);
        }
        $date = CarbonImmutable::parse($period.'-01')->endOfMonth()->toDateString();
        $reversed = DB::table('journal_entries')->whereNotNull('reverses_entry_id')->pluck('reverses_entry_id')->all();
        $entries = DB::table('journal_entries')->where('legal_entity_id', $legalEntityId)->where('period_code', $period)
            ->whereIn('source', ['payroll', 'provision'])->whereNull('reverses_entry_id')->where('status', '<>', 'voided')
            ->when($reversed !== [], fn ($q) => $q->whereNotIn('id', $reversed))->orderBy('source')->get(['id', 'source', 'status', 'currency', 'total_debit', 'balanced', 'missing_rules']);
        $currency = (string) ($entries->first()->currency ?? DB::table('legal_entities')->where('id', $legalEntityId)->value('currency') ?? 'PEN');
        $ids = $entries->pluck('id')->all();
        $lines = $ids === [] ? collect() : DB::table('journal_entry_lines AS l')->join('payroll_concepts AS c', 'c.id', '=', 'l.payroll_concept_id')
            ->join('journal_entries AS j', 'j.id', '=', 'l.journal_entry_id')
            ->whereIn('l.journal_entry_id', $ids)->whereIn('c.kind', self::COST_KINDS)->where('l.debit', '<>', 0)
            ->get(['l.employment_id', 'l.cost_center_id', 'l.debit', 'c.kind', 'j.source']);
        $units = $this->units(array_values(array_unique(array_map('strval', $lines->pluck('employment_id')->filter()->all()))), $date);
        $byUnit = [];
        $byCc = [];
        $byEmp = [];
        $total = BigDecimal::zero();
        foreach ($lines as $l) {
            $amount = BigDecimal::of((string) $l->debit);
            $bucket = $l->source === 'provision' ? 'provisions' : ($l->kind === 'employer_contribution' ? 'employer_contributions' : 'remuneration');
            $unit = $units[(string) $l->employment_id] ?? null;
            $uKey = $unit['id'] ?? '';
            $byUnit[$uKey] ??= ['org_unit_id' => $unit['id'] ?? null, 'org_unit_name' => $unit['name'] ?? null, 'remuneration' => BigDecimal::zero(),
                'employer_contributions' => BigDecimal::zero(), 'provisions' => BigDecimal::zero(), 'total' => BigDecimal::zero(), 'employments' => []];
            $byUnit[$uKey][$bucket] = $byUnit[$uKey][$bucket]->plus($amount);
            $byUnit[$uKey]['total'] = $byUnit[$uKey]['total']->plus($amount);
            $byUnit[$uKey]['employments'][(string) $l->employment_id] = true;
            $total = $total->plus($amount);
            if ($employmentIds !== null) {
                $cKey = (string) ($l->cost_center_id ?? '');
                $byCc[$cKey] = ($byCc[$cKey] ?? BigDecimal::zero())->plus($amount);
                if (in_array((string) $l->employment_id, $employmentIds, true)) {
                    $eKey = (string) $l->employment_id;
                    $byEmp[$eKey] ??= ['remuneration' => BigDecimal::zero(), 'employer_contributions' => BigDecimal::zero(), 'provisions' => BigDecimal::zero(), 'total' => BigDecimal::zero()];
                    $byEmp[$eKey][$bucket] = $byEmp[$eKey][$bucket]->plus($amount);
                    $byEmp[$eKey]['total'] = $byEmp[$eKey]['total']->plus($amount);
                }
            }
        }
        $m = fn (BigDecimal $v) => ['amount' => (string) $v->toScale(2), 'currency' => $currency];
        ksort($byUnit);
        $out = [
            'legal_entity_id' => $legalEntityId, 'period' => $period, 'currency' => $currency, 'total' => $m($total),
            'entries' => $entries->map(fn ($e) => ['id' => (string) $e->id, 'source' => (string) $e->source, 'status' => (string) $e->status,
                'complete' => $e->missing_rules === null, 'balanced' => (bool) $e->balanced])->values()->all(),
            'by_unit' => array_values(array_map(fn ($u) => ['org_unit_id' => $u['org_unit_id'], 'org_unit_name' => $u['org_unit_name'],
                'headcount' => count($u['employments']), 'remuneration' => $m($u['remuneration']), 'employer_contributions' => $m($u['employer_contributions']),
                'provisions' => $m($u['provisions']), 'total' => $m($u['total'])], $byUnit)),
            'detail_visible' => $employmentIds !== null,
        ];
        if ($employmentIds !== null) {
            $ccNames = DB::table('cost_centers')->whereIn('id', array_filter(array_keys($byCc)))->pluck('code', 'id');
            ksort($byCc);
            $out['by_cost_center'] = array_map(fn ($k, $v) => ['cost_center_id' => $k === '' ? null : (string) $k,
                'cost_center_code' => $k === '' ? null : ($ccNames[$k] ?? null), 'total' => $m($v)], array_keys($byCc), $byCc);
            $people = DB::table('employments AS e')->join('people AS p', 'p.id', '=', 'e.person_id')->whereIn('e.id', array_keys($byEmp))
                ->get(['e.id', 'e.employee_code', 'p.first_names', 'p.paternal_surname'])->keyBy('id');
            ksort($byEmp);
            $out['by_employment'] = array_map(fn ($k, $v) => ['employment_id' => (string) $k, 'employee_code' => $people[$k]->employee_code ?? null,
                'employee_name' => trim(($people[$k]->first_names ?? '').' '.($people[$k]->paternal_surname ?? '')),
                'org_unit_id' => $units[$k]['id'] ?? null, 'remuneration' => $m($v['remuneration']), 'employer_contributions' => $m($v['employer_contributions']),
                'provisions' => $m($v['provisions']), 'total' => $m($v['total'])], array_keys($byEmp), $byEmp);
        }

        return $out;
    }

    /**
     * @param  list<string>  $employmentIds
     * @return array<string, array{id: string, name: string}>
     */
    private function units(array $employmentIds, string $date): array
    {
        if ($employmentIds === []) {
            return [];
        }
        $q = DB::table('employment_assignments AS a')->join('org_units AS u', 'u.id', '=', 'a.org_unit_id')->whereIn('a.employment_id', $employmentIds)->whereNull('a.deleted_at');
        EffectiveDated::applyAsOf($q, $date, 'a.valid_from', 'a.valid_to');
        $out = [];
        foreach ($q->orderBy('a.valid_from')->get(['a.employment_id', 'u.id', 'u.name']) as $r) {
            $out[(string) $r->employment_id] = ['id' => (string) $r->id, 'name' => (string) $r->name];
        }

        return $out;
    }
}
