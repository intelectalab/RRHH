<?php

namespace App\Modules\Payroll\Application;

use App\Modules\Payroll\Infrastructure\Models\PayrollPeriod;
use App\Shared\Payroll\PeriodFindings;
use App\Shared\Permissions\DataScope;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** PER-7 · Hallazgos abiertos del cálculo para otros módulos, con el mismo alcance que la pantalla de revisión. */
final class ServicePeriodFindings implements PeriodFindings
{
    private const PERMISSION = 'payroll.periods.view';

    public function __construct(private readonly PayrollReview $review, private readonly DataScope $scope) {}

    public function open(Request $request, string $periodId): ?array
    {
        $query = PayrollPeriod::query()->select('payroll_periods.*')->join('payroll_groups', 'payroll_groups.id', '=', 'payroll_periods.payroll_group_id')
            ->where('payroll_periods.id', $periodId);
        $this->scope->applyLegalEntity($query, $request, self::PERMISSION, 'payroll_groups.legal_entity_id');
        $period = $query->first();
        if (! $period instanceof PayrollPeriod) {
            return null;
        }
        $employments = DB::table('employments')->whereNull('employments.deleted_at');
        $this->scope->applyEmployment($employments, $request, self::PERMISSION, 'employments.id');
        $visible = array_values($employments->pluck('employments.id')->map(fn (mixed $v): string => (string) $v)->all());
        $runId = $this->review->currentRun((string) $period->id);
        $rows = $runId === null ? [] : $this->review->anomalies($runId, $visible);
        $names = DB::table('payroll_concepts')->whereIn('id', array_filter(array_column($rows, 'payroll_concept_id')))->pluck('name', 'id');
        $findings = [];
        foreach ($rows as $r) {
            if ($r['status'] !== 'open') {
                continue;
            }
            $concepts = array_column((array) ($r['causes'] ?? []), 'concept_name');
            if (isset($r['payroll_concept_id'], $names[$r['payroll_concept_id']])) {
                array_unshift($concepts, (string) $names[$r['payroll_concept_id']]);
            }
            $findings[] = [
                'id' => $r['id'], 'rule' => $r['rule_code'], 'severity' => $r['severity'], 'person' => $r['employee_name'] ?? null,
                'variation_pct' => $r['variation_pct'] ?? null, 'concepts' => array_values(array_unique(array_filter($concepts, 'is_string'))),
            ];
        }

        return ['period' => sprintf('%04d-%02d', $period->period_year, $period->period_number), 'status' => (string) $period->status, 'findings' => $findings];
    }
}
