<?php

namespace App\Modules\Alerts\Application;

use App\Shared\Settings\ParameterResolver;
use App\Shared\Time\VacationBalances;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * ALE-2 · IAR-7 · Evaluadores del catálogo. Cada uno devuelve los casos que hoy cumplen la condición, con lo que la
 * explicación necesita (parámetros), los registros afectados (con su relación laboral, para filtrar por alcance) y la
 * «causa»: un valor estable que solo cambia si cambia el motivo de la alerta (RN-ALE-05: misma causa, misma alerta).
 * Solo leen datos; nunca cambian nada fuera de la propia alerta (RN-ALE-08).
 *
 * @phpstan-type Candidate array{subject_type: string, subject_id: string, legal_entity_id: string|null, org_unit_id: string|null,
 *     params: array<string, string|int>, records: list<array{type: string, id: string, label: string, employment_id: string|null}>,
 *     factors: list<array<string, mixed>>, cause: string}
 */
final class AlertEvaluators
{
    private const NAME = "trim(p.first_names || ' ' || p.paternal_surname || coalesce(' ' || p.maternal_surname, ''))";

    public function __construct(
        private readonly VacationBalances $vacations,
        private readonly ParameterResolver $parameters,
    ) {}

    /**
     * @return list<Candidate>
     */
    public function run(string $evaluator, mixed $threshold, string $today): array
    {
        return match ($evaluator) {
            'contracts_expiring' => $this->contractsExpiring($threshold, $today),
            'vacation_accumulated' => $this->vacationAccumulated($threshold, $today),
            'mandatory_courses_overdue' => $this->coursesOverdue($today),
            'documents_pending_signature' => $this->pendingSignatures($threshold, $today),
            'reviews_overdue' => $this->reviewsOverdue($today),
            'turnover_increase' => $this->turnoverIncrease($threshold, $today),
            'payroll_net_variation' => $this->payrollNetVariation($threshold),
            'absence_spike' => $this->absenceSpike($threshold, $today),
            'expense_spike' => $this->expenseSpike($threshold, $today),
            default => [],
        };
    }

    /**
     * Contratos vigentes que vencen dentro de la mayor anticipación configurada y no tienen renovación.
     *
     * @return list<Candidate>
     */
    private function contractsExpiring(mixed $threshold, string $today): array
    {
        $days = $this->maxDays($threshold);
        if ($days <= 0) {
            return [];
        }
        $rows = DB::select('SELECT c.id, c.employment_id, c.valid_to, e.legal_entity_id, '.self::NAME.' AS name
              FROM contracts c JOIN employments e ON e.id = c.employment_id JOIN people p ON p.id = e.person_id
             WHERE c.deleted_at IS NULL AND c.status IN (\'active\', \'signed\') AND c.valid_to IS NOT NULL
               AND c.valid_to BETWEEN ?::date AND ?::date
               AND NOT EXISTS (SELECT 1 FROM contracts r WHERE r.renewal_of_contract_id = c.id AND r.deleted_at IS NULL AND r.status NOT IN (\'cancelled\'))
             ORDER BY c.valid_to', [$today, Carbon::parse($today)->addDays($days)->toDateString()]);

        return array_values(array_map(fn (\stdClass $r): array => [
            'subject_type' => 'employment', 'subject_id' => (string) $r->employment_id, 'legal_entity_id' => $this->nullableId($r->legal_entity_id), 'org_unit_id' => null,
            'params' => ['name' => (string) $r->name, 'date' => (string) $r->valid_to, 'days' => (int) Carbon::parse($today)->diffInDays(Carbon::parse((string) $r->valid_to)), 'threshold' => $days],
            'records' => [['type' => 'contract', 'id' => (string) $r->id, 'label' => (string) $r->name, 'employment_id' => (string) $r->employment_id]],
            'factors' => [], 'cause' => 'contract:'.$r->id.':'.$r->valid_to,
        ], $rows));
    }

    /**
     * Relaciones activas con saldo disponible de vacaciones igual o mayor al umbral (vacaciones.alerta_acumulacion_dias).
     *
     * @return list<Candidate>
     */
    private function vacationAccumulated(mixed $threshold, string $today): array
    {
        $limit = is_numeric($threshold) ? (float) $threshold : 0.0;
        if ($limit <= 0) {
            return [];
        }
        $rows = DB::select('SELECT e.id, e.legal_entity_id, '.self::NAME.' AS name FROM employments e JOIN people p ON p.id = e.person_id
             WHERE e.deleted_at IS NULL AND e.status IN (\'active\', \'suspended\') AND EXISTS (SELECT 1 FROM vacation_ledger_entries v WHERE v.employment_id = e.id)
             ORDER BY e.id');
        $out = [];
        foreach ($rows as $r) {
            $available = $this->vacations->balance((string) $r->id, $today)['totals']['available'];
            if ((float) $available < $limit) {
                continue;
            }
            $out[] = [
                'subject_type' => 'employment', 'subject_id' => (string) $r->id, 'legal_entity_id' => $this->nullableId($r->legal_entity_id), 'org_unit_id' => null,
                'params' => ['name' => (string) $r->name, 'days' => $this->trim((string) $available), 'threshold' => $this->trim((string) $threshold)],
                'records' => [['type' => 'vacation_balance', 'id' => (string) $r->id, 'label' => (string) $r->name, 'employment_id' => (string) $r->id]],
                // La causa cambia por tramos de días completos: no se reabre por cada fracción devengada.
                'factors' => [], 'cause' => 'vacation:'.$r->id.':'.(int) floor((float) $available),
            ];
        }

        return $out;
    }

    /**
     * Cursos obligatorios vencidos sin completar, agrupados por persona.
     *
     * @return list<Candidate>
     */
    private function coursesOverdue(string $today): array
    {
        $rows = DB::select('SELECT en.id, en.employment_id, c.title, en.due_on, e.legal_entity_id, '.self::NAME.' AS name
              FROM enrollments en JOIN courses c ON c.id = en.course_id JOIN employments e ON e.id = en.employment_id JOIN people p ON p.id = e.person_id
             WHERE (en.is_mandatory OR c.is_mandatory) AND en.status IN (\'not_started\', \'in_progress\', \'overdue\') AND en.due_on < ?::date
               AND e.status IN (\'active\', \'suspended\', \'terminating\')
             ORDER BY en.employment_id, en.due_on, en.id', [$today]);

        return $this->groupByEmployment($rows, 'enrollment', fn (array $items, \stdClass $first): array => [
            'name' => (string) $first->name, 'count' => count($items),
            'courses' => implode(', ', array_map(fn (\stdClass $i): string => (string) $i->title, $items)),
            'since' => (string) $items[0]->due_on,
        ], fn (\stdClass $i): string => (string) $i->title);
    }

    /**
     * Firmas pendientes de una persona por más días que el parámetro, desde el envío.
     *
     * @return list<Candidate>
     */
    private function pendingSignatures(mixed $threshold, string $today): array
    {
        $days = is_numeric($threshold) ? (int) $threshold : 0;
        if ($days <= 0) {
            return [];
        }
        $rows = DB::select('SELECT DISTINCT ON (sr.id, e.id) sr.id, sr.title, sr.sent_at, e.id AS employment_id, e.legal_entity_id, '.self::NAME.' AS name
              FROM signature_request_signers s JOIN signature_requests sr ON sr.id = s.signature_request_id
              JOIN employments e ON e.person_id = s.person_id AND e.status IN (\'active\', \'suspended\', \'terminating\')
              JOIN people p ON p.id = e.person_id
             WHERE s.status IN (\'pending\', \'sent\', \'viewed\') AND sr.status IN (\'sent\', \'viewed\', \'in_progress\')
               AND sr.sent_at IS NOT NULL AND sr.sent_at <= ?::timestamptz
             ORDER BY e.id, sr.id', [Carbon::parse($today)->endOfDay()->subDays($days)->toIso8601String()]);
        usort($rows, fn (\stdClass $a, \stdClass $b): int => [(string) $a->employment_id, (string) $a->sent_at] <=> [(string) $b->employment_id, (string) $b->sent_at]);

        return $this->groupByEmployment($rows, 'signature_request', fn (array $items, \stdClass $first): array => [
            'name' => (string) $first->name, 'count' => count($items), 'threshold' => $days,
            'documents' => implode(', ', array_map(fn (\stdClass $i): string => (string) $i->title, $items)),
        ], fn (\stdClass $i): string => (string) $i->title);
    }

    /**
     * Evaluaciones pendientes cuyo ciclo ya pasó su fecha límite, agrupadas por evaluador.
     *
     * @return list<Candidate>
     */
    private function reviewsOverdue(string $today): array
    {
        $rows = DB::select('SELECT r.id, r.reviewer_employment_id AS employment_id, pc.name AS cycle, pc.evaluation_due_on, e.legal_entity_id, '.self::NAME.' AS name
              FROM reviews r JOIN performance_cycle_participants pp ON pp.id = r.performance_cycle_participant_id
              JOIN performance_cycles pc ON pc.id = pp.performance_cycle_id
              JOIN employments e ON e.id = r.reviewer_employment_id JOIN people p ON p.id = e.person_id
             WHERE r.status IN (\'pending\', \'in_progress\') AND pc.status = \'in_progress\' AND pc.deleted_at IS NULL
               AND pc.evaluation_due_on IS NOT NULL AND pc.evaluation_due_on < ?::date
             ORDER BY r.reviewer_employment_id, pc.evaluation_due_on, r.id', [$today]);

        return $this->groupByEmployment($rows, 'review', fn (array $items, \stdClass $first): array => [
            'name' => (string) $first->name, 'count' => count($items), 'cycle' => (string) $first->cycle, 'date' => (string) $first->evaluation_due_on,
        ], fn (\stdClass $i): string => (string) $i->cycle);
    }

    /**
     * Unidades cuyas salidas de los últimos 90 días superan en el porcentaje del parámetro a las de los 90 anteriores.
     * Sin salidas en el periodo anterior, exige al menos el tamaño mínimo de segmento (analitica.tamano_minimo_segmento).
     *
     * @return list<Candidate>
     */
    private function turnoverIncrease(mixed $threshold, string $today): array
    {
        $pct = is_numeric($threshold) ? (float) $threshold : 0.0;
        if ($pct <= 0) {
            return [];
        }
        $t = Carbon::parse($today);
        $rows = DB::select('SELECT e.id, e.termination_date, a.org_unit_id, u.name AS unit, u.legal_entity_id, '.self::NAME.' AS name
              FROM employments e JOIN people p ON p.id = e.person_id
              JOIN employment_assignments a ON a.employment_id = e.id AND a.deleted_at IS NULL AND a.valid_from <= e.termination_date AND (a.valid_to IS NULL OR a.valid_to >= e.termination_date)
              JOIN org_units u ON u.id = a.org_unit_id
             WHERE e.termination_date > ?::date AND e.termination_date <= ?::date AND e.deleted_at IS NULL
             ORDER BY a.org_unit_id, e.termination_date, e.id', [$t->copy()->subDays(180)->toDateString(), $today]);
        $min = (int) ($this->parameters->value('analitica.tamano_minimo_segmento', null, $today) ?? 0);
        $split = $t->copy()->subDays(90)->toDateString();
        $units = [];
        foreach ($rows as $r) {
            $units[(string) $r->org_unit_id][] = $r;
        }
        $out = [];
        foreach ($units as $unitId => $items) {
            $recent = array_values(array_filter($items, fn (\stdClass $r): bool => (string) $r->termination_date > $split));
            $previous = count($items) - count($recent);
            if ($recent === []) {
                continue;
            }
            $increase = $previous === 0 ? null : (count($recent) - $previous) * 100 / $previous;
            if (($previous === 0 && count($recent) < max(1, $min)) || ($increase !== null && $increase < $pct)) {
                continue;
            }
            $out[] = [
                'subject_type' => 'org_unit', 'subject_id' => $unitId, 'legal_entity_id' => $this->nullableId($items[0]->legal_entity_id), 'org_unit_id' => $unitId,
                'params' => ['unit' => (string) $items[0]->unit, 'recent' => count($recent), 'previous' => $previous,
                    'increase' => $increase === null ? '—' : $this->trim(number_format($increase, 1, '.', '')), 'threshold' => $this->trim((string) $threshold)],
                'records' => array_map(fn (\stdClass $r): array => ['type' => 'employment', 'id' => (string) $r->id, 'label' => (string) $r->name, 'employment_id' => (string) $r->id], $recent),
                'factors' => [
                    ['code' => 'exits_last_90_days', 'value' => count($recent)],
                    ['code' => 'exits_previous_90_days', 'value' => $previous],
                ],
                'cause' => 'turnover:'.$unitId.':'.implode(',', array_map(fn (\stdClass $r): string => (string) $r->id, $recent)),
            ];
        }

        return $out;
    }

    /**
     * IAR-7 · Variación del neto entre las dos últimas boletas emitidas de la persona igual o mayor al parámetro.
     * La explicación solo lleva el porcentaje; los montos no salen de la planilla.
     *
     * @return list<Candidate>
     */
    private function payrollNetVariation(mixed $threshold): array
    {
        $pct = is_numeric($threshold) ? (float) $threshold : 0.0;
        if ($pct <= 0) {
            return [];
        }
        $rows = DB::select('WITH ranked AS (
                SELECT ps.id, ps.employment_id, ps.number, ps.net_amount, ps.legal_entity_id, (pp.period_year || \'-\' || lpad(pp.period_number::text, 2, \'0\')) AS period,
                       row_number() OVER (PARTITION BY ps.employment_id ORDER BY pp.starts_on DESC, ps.created_at DESC) AS rn
                  FROM payslips ps JOIN payroll_periods pp ON pp.id = ps.payroll_period_id
                 WHERE ps.status IN (\'generated\', \'published\', \'viewed\', \'acknowledged\') AND ps.rectifies_payslip_id IS NULL)
            SELECT cur.id, cur.employment_id, cur.number, cur.period, prev.period AS previous_period, cur.legal_entity_id, prev.id AS previous_id,
                   round((cur.net_amount - prev.net_amount) * 100 / NULLIF(prev.net_amount, 0), 1) AS variation, '.self::NAME.' AS name
              FROM ranked cur JOIN ranked prev ON prev.employment_id = cur.employment_id AND prev.rn = 2
              JOIN employments e ON e.id = cur.employment_id JOIN people p ON p.id = e.person_id
             WHERE cur.rn = 1 AND prev.net_amount > 0 AND abs(cur.net_amount - prev.net_amount) * 100 / prev.net_amount >= ?
             ORDER BY cur.employment_id', [$pct]);

        return array_values(array_map(fn (\stdClass $r): array => [
            'subject_type' => 'employment', 'subject_id' => (string) $r->employment_id, 'legal_entity_id' => $this->nullableId($r->legal_entity_id), 'org_unit_id' => null,
            'params' => ['name' => (string) $r->name, 'variation' => $this->trim((string) $r->variation), 'period' => (string) $r->period,
                'previous_period' => (string) $r->previous_period, 'threshold' => $this->trim((string) $threshold)],
            'records' => [
                ['type' => 'payslip', 'id' => (string) $r->id, 'label' => (string) $r->name.' · '.$r->period, 'employment_id' => (string) $r->employment_id],
                ['type' => 'payslip', 'id' => (string) $r->previous_id, 'label' => (string) $r->name.' · '.$r->previous_period, 'employment_id' => (string) $r->employment_id],
            ],
            'factors' => [['code' => 'net_variation_pct', 'value' => (float) $r->variation], ['code' => 'threshold_pct', 'value' => $pct]],
            'cause' => 'payslip:'.$r->id,
        ], $rows));
    }

    /**
     * IAR-7 · Días de ausencia aprobados de una unidad en los últimos 30 días frente al promedio mensual de los 90 previos.
     * No usa el tipo de ausencia ni diagnósticos (RN-IAR-07): solo días.
     *
     * @return list<Candidate>
     */
    private function absenceSpike(mixed $threshold, string $today): array
    {
        $t = Carbon::parse($today);

        return $this->unitSpike('absence', $threshold, DB::select('SELECT a.org_unit_id, u.name AS unit, u.legal_entity_id, ar.employment_id, ar.id,
                   coalesce(ar.calendar_days, ar.days, 0)::numeric AS amount, coalesce(ar.starts_on, ar.starts_at::date) AS on_date
              FROM absence_requests ar
              JOIN employment_assignments a ON a.employment_id = ar.employment_id AND a.deleted_at IS NULL AND a.valid_from <= ?::date AND (a.valid_to IS NULL OR a.valid_to >= ?::date)
              JOIN org_units u ON u.id = a.org_unit_id
             WHERE ar.deleted_at IS NULL AND ar.status IN (\'approved\', \'in_progress\', \'completed\', \'pending_document\')
               AND coalesce(ar.starts_on, ar.starts_at::date) > ?::date AND coalesce(ar.starts_on, ar.starts_at::date) <= ?::date
             ORDER BY a.org_unit_id, ar.id', [$today, $today, $t->copy()->subDays(120)->toDateString(), $today]), $today);
    }

    /**
     * IAR-7 · Gasto aprobado de una unidad en los últimos 30 días frente al promedio mensual de los 90 previos (por moneda).
     *
     * @return list<Candidate>
     */
    private function expenseSpike(mixed $threshold, string $today): array
    {
        $t = Carbon::parse($today);

        return $this->unitSpike('expense', $threshold, DB::select('SELECT a.org_unit_id || \':\' || r.currency AS org_unit_id, a.org_unit_id AS real_unit, u.name AS unit, u.legal_entity_id,
                   r.employment_id, r.id, r.total_amount::numeric AS amount, r.submitted_at::date AS on_date, r.currency
              FROM expense_reports r
              JOIN employment_assignments a ON a.employment_id = r.employment_id AND a.deleted_at IS NULL AND a.valid_from <= ?::date AND (a.valid_to IS NULL OR a.valid_to >= ?::date)
              JOIN org_units u ON u.id = a.org_unit_id
             WHERE r.deleted_at IS NULL AND r.status IN (\'manager_approved\', \'finance_approved\', \'paid\') AND r.submitted_at IS NOT NULL
               AND r.submitted_at::date > ?::date AND r.submitted_at::date <= ?::date
             ORDER BY a.org_unit_id, r.id', [$today, $today, $t->copy()->subDays(120)->toDateString(), $today]), $today);
    }

    /**
     * @param  array<int, \stdClass>  $rows
     * @return list<Candidate>
     */
    private function unitSpike(string $kind, mixed $threshold, array $rows, string $today): array
    {
        $pct = is_numeric($threshold) ? (float) $threshold : 0.0;
        if ($pct <= 0) {
            return [];
        }
        $split = Carbon::parse($today)->subDays(30)->toDateString();
        $units = [];
        foreach ($rows as $r) {
            $units[(string) $r->org_unit_id][] = $r;
        }
        $out = [];
        foreach ($units as $key => $items) {
            $recent = array_values(array_filter($items, fn (\stdClass $r): bool => (string) $r->on_date > $split));
            $current = array_sum(array_map(fn (\stdClass $r): float => (float) $r->amount, $recent));
            $baseline = (array_sum(array_map(fn (\stdClass $r): float => (float) $r->amount, $items)) - $current) / 3;
            if ($recent === [] || $baseline <= 0) {
                continue;
            }
            $increase = ($current - $baseline) * 100 / $baseline;
            if ($increase < $pct) {
                continue;
            }
            $unitId = (string) ($items[0]->real_unit ?? $items[0]->org_unit_id);
            $out[] = [
                'subject_type' => 'org_unit', 'subject_id' => $unitId, 'legal_entity_id' => $this->nullableId($items[0]->legal_entity_id), 'org_unit_id' => $unitId,
                'params' => ['unit' => (string) $items[0]->unit, 'current' => $this->trim(number_format($current, 2, '.', '')),
                    'baseline' => $this->trim(number_format($baseline, 2, '.', '')), 'increase' => $this->trim(number_format($increase, 1, '.', '')),
                    'threshold' => $this->trim((string) $threshold), 'currency' => (string) ($items[0]->currency ?? '')],
                'records' => array_map(fn (\stdClass $r): array => ['type' => $kind === 'absence' ? 'absence' : 'expense_report', 'id' => (string) $r->id,
                    'label' => (string) $r->on_date, 'employment_id' => (string) $r->employment_id], $recent),
                'factors' => [
                    ['code' => 'last_30_days', 'value' => round($current, 2)],
                    ['code' => 'monthly_average_previous_90_days', 'value' => round($baseline, 2)],
                    ['code' => 'increase_pct', 'value' => round($increase, 1)],
                ],
                'cause' => $kind.':'.$key.':'.implode(',', array_map(fn (\stdClass $r): string => (string) $r->id, $recent)),
            ];
        }

        return $out;
    }

    /**
     * @param  array<int, \stdClass>  $rows  ordenadas por employment_id
     * @param  callable(list<\stdClass>, \stdClass): array<string, string|int>  $params
     * @param  callable(\stdClass): string  $label
     * @return list<Candidate>
     */
    private function groupByEmployment(array $rows, string $type, callable $params, callable $label): array
    {
        $groups = [];
        foreach ($rows as $r) {
            $groups[(string) $r->employment_id][] = $r;
        }
        $out = [];
        foreach ($groups as $employmentId => $items) {
            $first = $items[0];
            $ids = array_map(fn (\stdClass $i): string => (string) $i->id, $items);
            sort($ids);
            $out[] = [
                'subject_type' => 'employment', 'subject_id' => (string) $employmentId, 'legal_entity_id' => $this->nullableId($first->legal_entity_id), 'org_unit_id' => null,
                'params' => $params($items, $first),
                'records' => array_map(fn (\stdClass $i): array => ['type' => $type, 'id' => (string) $i->id, 'label' => $label($i), 'employment_id' => (string) $employmentId], $items),
                'factors' => [], 'cause' => $type.':'.implode(',', $ids),
            ];
        }

        return $out;
    }

    private function nullableId(mixed $value): ?string
    {
        return $value === null || $value === '' ? null : (string) $value;
    }

    private function maxDays(mixed $threshold): int
    {
        if (is_array($threshold)) {
            $nums = array_filter($threshold, 'is_numeric');

            return $nums === [] ? 0 : (int) max($nums);
        }

        return is_numeric($threshold) ? (int) $threshold : 0;
    }

    private function trim(string $number): string
    {
        return str_contains($number, '.') ? rtrim(rtrim($number, '0'), '.') : $number;
    }
}
