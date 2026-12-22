<?php

namespace App\Modules\Alerts\Application;

use App\Shared\Exceptions\AyniException;
use App\Shared\Labor\MasterData;
use App\Shared\Permissions\DataScope;
use App\Shared\Settings\ParameterResolver;
use App\Shared\Tenancy\TenancyScope;
use App\Shared\Time\LocalDate;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * ALE-4 · Riesgo de rotación explicable. Indicador por colaborador con cinco factores visibles y sus pesos
 * (parámetros alertas.rotacion_peso_*, normalizados para sumar 100):
 *  - tiempo sin aumento (meses desde el último cambio de sueldo frente a alertas.rotacion_meses_sin_aumento);
 *  - posición en banda (cuánto está por debajo del punto medio de su banda; sin banda, no suma);
 *  - ausentismo (días de ausencia de los últimos 90 días frente al promedio de la organización, sin tipos ni
 *    diagnósticos, RN-IAR-07);
 *  - clima del área (eNPS negativo de la última encuesta cerrada de su unidad, solo si superó su umbral de anonimato);
 *  - cambios de jefe en los últimos 12 meses.
 * Reglas: es una estimación revisable que se rotula como tal (RN-ALE-06, RN-IAR-06); no dispara ninguna acción sobre
 * la persona (no emite eventos ni crea tareas); su uso exige una evaluación de impacto aprobada de perfilamiento para
 * esta funcionalidad (409 impact_assessment_required). Cada lectura queda en el registro de accesos.
 */
final class TurnoverRisk
{
    public const FEATURE = 'turnover_risk';

    public const MODEL_VERSION = 'reglas-ponderadas-1';

    private const FACTORS = [
        'months_without_raise' => 'alertas.rotacion_peso_sin_aumento',
        'band_position' => 'alertas.rotacion_peso_banda',
        'absenteeism' => 'alertas.rotacion_peso_ausentismo',
        'area_climate' => 'alertas.rotacion_peso_clima',
        'manager_changes' => 'alertas.rotacion_peso_cambio_jefe',
    ];

    public function __construct(
        private readonly DataScope $scope,
        private readonly ParameterResolver $parameters,
        private readonly MasterData $masterData,
    ) {}

    public function assessmentApproved(): bool
    {
        return DB::table('impact_assessments')->whereNull('deleted_at')->where('status', 'approved')
            ->where('processing_kind', 'ai_profiling')->where('related_feature', self::FEATURE)->exists();
    }

    /**
     * @param  array{org_unit_id?: string|null, employment_id?: string|null, risk_level?: string|null}  $filters
     * @return array{data: list<array<string, mixed>>, meta: array<string, mixed>}
     */
    public function list(string $userId, array $filters): array
    {
        if (! $this->assessmentApproved()) {
            throw new AyniException('impact_assessment_required', 409, (string) trans('alerts.turnover.assessment_required'), [], ['feature' => self::FEATURE]);
        }
        $today = LocalDate::string();
        $q = DB::table('employments as e')->join('people as p', 'p.id', '=', 'e.person_id')
            ->leftJoin('employment_assignments as a', fn ($j) => $j->on('a.employment_id', '=', 'e.id')->whereNull('a.deleted_at')
                ->where('a.valid_from', '<=', $today)->where(fn ($w) => $w->whereNull('a.valid_to')->orWhere('a.valid_to', '>=', $today)))
            ->leftJoin('org_units as u', 'u.id', '=', 'a.org_unit_id')
            ->whereNull('e.deleted_at')->whereIn('e.status', ['active', 'suspended'])
            ->select(['e.id', 'e.person_id', 'e.hire_date', 'a.org_unit_id', 'u.name as org_unit_name',
                DB::raw("trim(p.first_names || ' ' || p.paternal_surname || coalesce(' ' || p.maternal_surname, '')) AS name")]);
        $scope = $this->scope->employmentScope($userId, 'analytics.turnover_risk.view');
        if ($scope !== null) {
            $q->whereRaw("e.id IN ({$scope[0]})", $scope[1]);
        }
        foreach (['org_unit_id' => 'a.org_unit_id', 'employment_id' => 'e.id'] as $k => $col) {
            if (($filters[$k] ?? null) !== null) {
                $q->where($col, $filters[$k]);
            }
        }
        $rows = $q->orderBy('name')->limit(500)->get()->all();
        $weights = $this->weights();
        $context = $this->context($today);
        $out = [];
        $logs = [];
        foreach ($rows as $r) {
            $score = $this->score($r, $weights, $context, $today);
            if (($filters['risk_level'] ?? null) !== null && $score['risk_level'] !== $filters['risk_level']) {
                continue;
            }
            DB::table('attrition_risk_scores')->insertOrIgnore([
                'tenant_id' => TenancyScope::requireTenant(), 'employment_id' => $r->id, 'computed_on' => $today, 'risk_level' => $score['risk_level'],
                'score' => $score['score'], 'factors' => json_encode($score['factors']), 'model_version' => self::MODEL_VERSION, 'explanation' => $score['explanation'],
            ]);
            $out[] = ['employment_id' => (string) $r->id, 'employee_name' => (string) $r->name, 'org_unit_id' => $r->org_unit_id,
                'org_unit_name' => $r->org_unit_name, 'computed_on' => $today, 'model_version' => self::MODEL_VERSION, 'is_estimate' => true] + $score;
            $logs[] = ['tenant_id' => TenancyScope::requireTenant(), 'user_id' => $userId, 'access_kind' => 'api', 'data_category' => 'other',
                'subject_person_id' => $r->person_id, 'entity_type' => 'TurnoverRisk', 'entity_id' => $r->id, 'fields' => '{score,factors}',
                'ip' => request()->ip(), 'occurred_at' => now()->format('Y-m-d H:i:s.uP')];
        }
        if ($logs !== []) {
            DB::table('data_access_logs')->insert($logs);
        }
        usort($out, fn (array $a, array $b): int => [$b['score'], $a['employee_name']] <=> [$a['score'], $b['employee_name']]);

        return ['data' => $out, 'meta' => ['total' => count($out), 'weights' => $weights, 'model_version' => self::MODEL_VERSION, 'is_estimate' => true,
            'notice' => (string) trans('alerts.turnover.notice')]];
    }

    /**
     * @return array<string, float>
     */
    public function weights(): array
    {
        $raw = [];
        foreach (self::FACTORS as $factor => $param) {
            $raw[$factor] = max(0.0, (float) ($this->parameters->value($param) ?? 0));
        }
        $sum = array_sum($raw);

        return array_map(fn (float $w): float => $sum > 0 ? round($w * 100 / $sum, 2) : 0.0, $raw);
    }

    /**
     * Datos comunes a toda la organización (promedio de ausencias, eNPS por unidad).
     *
     * @return array{avg_absence: float, enps: array<string, int>, months_full: int}
     */
    private function context(string $today): array
    {
        $from = Carbon::parse($today)->subDays(90)->toDateString();
        $avg = DB::selectOne("SELECT coalesce(avg(d), 0) AS avg FROM (SELECT e.id, coalesce(sum(coalesce(ar.calendar_days, ar.days, 0)), 0) AS d
              FROM employments e LEFT JOIN absence_requests ar ON ar.employment_id = e.id AND ar.deleted_at IS NULL
               AND ar.status IN ('approved','in_progress','completed','pending_document') AND coalesce(ar.starts_on, ar.starts_at::date) BETWEEN ?::date AND ?::date
             WHERE e.status IN ('active','suspended') AND e.deleted_at IS NULL GROUP BY e.id) t", [$from, $today]);
        // eNPS de la última encuesta cerrada por unidad, solo con respuestas sobre el umbral de anonimato de la encuesta.
        $enps = DB::select("WITH last AS (
                SELECT DISTINCT ON (sr.segment_org_unit_id) s.id AS survey_id, sr.segment_org_unit_id AS unit, s.min_responses_per_segment AS min
                  FROM surveys s JOIN survey_responses sr ON sr.survey_id = s.id
                 WHERE s.closed_at IS NOT NULL AND s.deleted_at IS NULL AND sr.segment_org_unit_id IS NOT NULL
                 ORDER BY sr.segment_org_unit_id, s.closed_at DESC)
            SELECT l.unit, count(*) AS n, l.min,
                   round(100.0 * (count(*) FILTER (WHERE sa.value_numeric >= 9) - count(*) FILTER (WHERE sa.value_numeric <= 6)) / count(*)) AS enps
              FROM last l JOIN survey_responses sr ON sr.survey_id = l.survey_id AND sr.segment_org_unit_id = l.unit
              JOIN survey_answers sa ON sa.survey_response_id = sr.id JOIN survey_questions q ON q.id = sa.survey_question_id AND q.kind = 'enps'
             GROUP BY l.unit, l.min");
        $map = [];
        foreach ($enps as $e) {
            if ((int) $e->n >= max(1, (int) $e->min)) {
                $map[(string) $e->unit] = (int) $e->enps;
            }
        }

        return ['avg_absence' => (float) ($avg->avg ?? 0), 'enps' => $map, 'months_full' => max(1, (int) ($this->parameters->value('alertas.rotacion_meses_sin_aumento') ?? 1))];
    }

    /**
     * @param  array<string, float>  $weights
     * @param  array{avg_absence: float, enps: array<string, int>, months_full: int}  $context
     * @return array{score: float, risk_level: string, factors: list<array<string, mixed>>, explanation: string}
     */
    private function score(\stdClass $r, array $weights, array $context, string $today): array
    {
        $t = Carbon::parse($today);
        // Tiempo sin aumento: desde el último cambio de sueldo (o el ingreso). El sueldo se lee de MasterData (HIS-6).
        $history = array_values(array_filter($this->masterData->salaryHistory((string) $r->id), fn (array $c): bool => $c['valid_from'] <= $today));
        usort($history, fn (array $a, array $b): int => strcmp($b['valid_from'], $a['valid_from']));
        $current = $history[0] ?? null;
        $lastChange = $r->hire_date;
        foreach ($history as $i => $c) {
            $prev = $history[$i + 1] ?? null;
            if ($prev !== null && $c['amount'] !== $prev['amount']) {
                $lastChange = $c['valid_from'];
                break;
            }
        }
        $months = (int) Carbon::parse((string) $lastChange)->diffInMonths($t);
        $values = ['months_without_raise' => min(1.0, $months / $context['months_full'])];
        $details = ['months_without_raise' => ['months' => $months]];
        // Posición en banda: por debajo del punto medio de la banda vigente de su puesto, en su moneda.
        $assignment = $this->masterData->at((string) $r->id, $today);
        $band = $current === null || $assignment === null ? null : DB::table('salary_bands')->whereNull('deleted_at')->where('job_profile_id', $assignment['job_profile_id'])
            ->where('currency', $current['currency'])->where('valid_from', '<=', $today)
            ->where(fn ($w) => $w->whereNull('valid_to')->orWhere('valid_to', '>=', $today))->orderByDesc('valid_from')->first(['min_amount', 'mid_amount']);
        $values['band_position'] = 0.0;
        $details['band_position'] = ['has_band' => $band !== null];
        if ($band !== null && (float) $band->mid_amount > (float) $band->min_amount) {
            $values['band_position'] = max(0.0, min(1.0, ((float) $band->mid_amount - (float) $current['amount']) / ((float) $band->mid_amount - (float) $band->min_amount)));
        }
        // Ausentismo (solo días).
        $days = (float) DB::table('absence_requests')->where('employment_id', $r->id)->whereNull('deleted_at')
            ->whereIn('status', ['approved', 'in_progress', 'completed', 'pending_document'])
            ->whereRaw('coalesce(starts_on, starts_at::date) BETWEEN ?::date AND ?::date', [$t->copy()->subDays(90)->toDateString(), $today])
            ->sum(DB::raw('coalesce(calendar_days, days, 0)'));
        $ref = max(1.0, $context['avg_absence']);
        $values['absenteeism'] = $days / ($days + $ref);
        $details['absenteeism'] = ['days' => $days, 'organization_average' => round($context['avg_absence'], 1)];
        // Clima del área.
        $enps = $r->org_unit_id === null ? null : ($context['enps'][(string) $r->org_unit_id] ?? null);
        $values['area_climate'] = $enps === null || $enps >= 0 ? 0.0 : min(1.0, -$enps / 100);
        $details['area_climate'] = ['enps' => $enps];
        // Cambios de jefe en 12 meses.
        $changes = (int) (DB::selectOne('SELECT count(*) AS n FROM (SELECT manager_employment_id, lag(manager_employment_id) OVER (ORDER BY valid_from) AS prev, valid_from
              FROM employment_assignments WHERE employment_id = ? AND deleted_at IS NULL) t
             WHERE valid_from > ?::date AND prev IS DISTINCT FROM manager_employment_id AND prev IS NOT NULL', [$r->id, $t->copy()->subMonths(12)->toDateString()])->n ?? 0);
        $values['manager_changes'] = $changes / ($changes + 1);
        $details['manager_changes'] = ['changes' => $changes];

        $total = 0.0;
        $factors = [];
        foreach ($weights as $code => $w) {
            $contribution = round($values[$code] * $w / 100, 4);
            $total += $contribution;
            $factors[] = ['code' => $code, 'weight' => $w, 'value' => round($values[$code], 4), 'contribution' => $contribution, 'detail' => $details[$code],
                'label' => (string) trans("alerts.turnover.factors.{$code}")];
        }
        $total = round(min(1.0, $total), 4);
        // Tercios: bajo, medio y alto.
        $level = $total >= 2 / 3 ? 'high' : ($total >= 1 / 3 ? 'medium' : 'low');
        $top = $factors;
        usort($top, fn (array $a, array $b): int => $b['contribution'] <=> $a['contribution']);
        $main = array_values(array_filter(array_slice($top, 0, 2), fn (array $f): bool => $f['contribution'] > 0));
        $explanation = (string) trans('alerts.turnover.explanation', [
            'level' => (string) trans("alerts.turnover.levels.{$level}"), 'score' => (string) round($total * 100),
            'factors' => $main === [] ? (string) trans('alerts.turnover.no_factors') : implode(', ', array_map(fn (array $f): string => $f['label'].' ('.round($f['contribution'] * 100).')', $main)),
        ]);

        return ['score' => $total, 'risk_level' => $level, 'factors' => $factors, 'explanation' => $explanation];
    }
}
