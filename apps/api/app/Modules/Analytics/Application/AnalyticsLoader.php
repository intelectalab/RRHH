<?php

namespace App\Modules\Analytics\Application;

use App\Shared\Settings\ParameterResolver;
use App\Shared\Tenancy\TenancyScope;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * ANA-1 · Capa analítica. Consolida en tablas de hechos (analytics_headcount_facts, analytics_event_facts) los datos de
 * los módulos con la estructura vigente a cada fecha (RN-ANA-05): la foto de cierre de cada mes y la de hoy, y los
 * hechos con fecha (altas, bajas, promociones, traslados, ausencias, tardanzas, horas extra, costo de planilla,
 * capacitaciones, accidentes y vacantes). Los indicadores se calculan sobre esta capa, nunca sobre las tablas operativas.
 *
 * Las tablas llevan tenant_id y RLS; el alcance del usuario se aplica al consultar (AnalyticsQuery). Cada carga deja su
 * hora y resultado en analytics_load_runs. La carga completa corre de noche (analytics:refresh), a pedido o la primera
 * vez que se consulta; la incremental, con los eventos de la relación laboral (alta, cese, traslado, cambio con fecha
 * pasada o de sueldo).
 */
final class AnalyticsLoader
{
    /** Hechos que nacen de una relación laboral (se recargan en la carga incremental). */
    private const EMPLOYMENT_KINDS = ['hire', 'termination', 'promotion', 'transfer', 'absence_days', 'late_day', 'overtime_hours', 'labor_cost', 'training_completion'];

    public function __construct(private readonly ParameterResolver $parameters) {}

    /**
     * Fechas de las fotos: cierre de cada mes de la historia configurada y hoy.
     *
     * @return array<int, string>
     */
    public function snapshotDates(): array
    {
        $months = $this->parameters->value('analitica.meses_historia');
        $months = max(3, min(120, is_numeric($months) ? (int) $months : 24));
        $today = CarbonImmutable::today();
        $dates = [];
        for ($i = $months; $i >= 1; $i--) {
            $dates[] = $today->startOfMonth()->subMonthsNoOverflow($i)->endOfMonth()->toDateString();
        }
        $dates[] = $today->toDateString();

        return $dates;
    }

    /** Hay al menos una carga correcta: si no, se hace una completa en el momento (primera consulta). */
    public function ensureLoaded(): void
    {
        if (! DB::table('analytics_load_runs')->where('status', 'succeeded')->where('mode', 'full')->exists()) {
            $this->full('on_demand');
        }
    }

    /**
     * Reconstruye toda la capa de la organización activa.
     */
    public function full(string $trigger): string
    {
        return $this->run('full', $trigger, null, function (): int {
            DB::table('analytics_headcount_facts')->delete();
            DB::table('analytics_event_facts')->delete();
            $dates = $this->snapshotDates();

            return $this->insertHeadcount($dates, null) + $this->insertEmploymentEvents(null) + $this->insertOrganizationEvents($dates);
        });
    }

    /**
     * Recarga los hechos de una relación laboral sobre las fotos ya existentes (no crea fotos nuevas: una foto parcial
     * daría una dotación falsa). Sin carga completa previa no hace nada: la primera consulta la hará.
     */
    public function forEmployment(string $employmentId, string $trigger = 'event'): ?string
    {
        if (! DB::table('analytics_load_runs')->where('status', 'succeeded')->where('mode', 'full')->exists()) {
            return null;
        }

        return $this->run('incremental', $trigger, $employmentId, function () use ($employmentId): int {
            $dates = DB::table('analytics_headcount_facts')->distinct()->orderBy('snapshot_date')->pluck('snapshot_date')
                ->map(fn ($d): string => substr((string) $d, 0, 10))->all();
            DB::table('analytics_headcount_facts')->where('employment_id', $employmentId)->delete();
            DB::table('analytics_event_facts')->where('employment_id', $employmentId)->whereIn('kind', self::EMPLOYMENT_KINDS)->delete();

            return ($dates === [] ? 0 : $this->insertHeadcount($dates, $employmentId)) + $this->insertEmploymentEvents($employmentId);
        });
    }

    /**
     * @param  callable(): int  $work
     */
    private function run(string $mode, string $trigger, ?string $employmentId, callable $work): string
    {
        $runId = (string) DB::table('analytics_load_runs')->insertGetId([
            'tenant_id' => TenancyScope::requireTenant(), 'mode' => $mode, 'trigger' => $trigger,
            'employment_id' => $employmentId, 'started_at' => now(), 'status' => 'running',
        ], 'id');

        try {
            $rows = DB::transaction(fn (): int => $work());
            DB::table('analytics_load_runs')->where('id', $runId)->update(['status' => 'succeeded', 'rows_written' => $rows, 'finished_at' => now()]);
        } catch (\Throwable $e) {
            report($e);
            DB::table('analytics_load_runs')->where('id', $runId)->update(['status' => 'failed', 'error' => mb_substr($e->getMessage(), 0, 500), 'finished_at' => now()]);
        }

        return $runId;
    }

    /**
     * Estructura de la relación laboral a la fecha `$date`: la última asignación iniciada hasta esa fecha (sirve también
     * en la fecha de cese, cuando la asignación ya se cerró) y el jefe explícito o el de la posición superior vigente.
     */
    private function structure(string $date): string
    {
        return "LEFT JOIN LATERAL (SELECT a.site_id, a.org_unit_id, a.job_profile_id, COALESCE(a.manager_employment_id, (
              SELECT a2.employment_id FROM positions p JOIN employment_assignments a2 ON a2.position_id = p.reports_to_position_id
               AND a2.deleted_at IS NULL AND a2.valid_from <= {$date} AND (a2.valid_to IS NULL OR a2.valid_to >= {$date})
              WHERE p.id = a.position_id ORDER BY a2.valid_from DESC LIMIT 1)) AS manager_employment_id
            FROM employment_assignments a WHERE a.employment_id = e.id AND a.deleted_at IS NULL AND a.valid_from <= {$date}
            ORDER BY a.valid_from DESC LIMIT 1) s ON true";
    }

    /**
     * @param  array<int, string>  $dates
     */
    private function insertHeadcount(array $dates, ?string $employmentId): int
    {
        $only = $employmentId === null ? '' : 'AND e.id = ?';
        $sql = 'INSERT INTO analytics_headcount_facts (tenant_id, snapshot_date, employment_id, person_id, legal_entity_id, site_id, org_unit_id,
              job_profile_id, manager_employment_id, employment_kind, worker_category, hire_date, sex, birth_year, base_salary, currency)
            SELECT e.tenant_id, d.snap, e.id, e.person_id, e.legal_entity_id, s.site_id, s.org_unit_id, s.job_profile_id, s.manager_employment_id,
              e.kind, e.worker_category, e.hire_date, p.sex, EXTRACT(YEAR FROM p.birth_date)::smallint, c.base_salary, c.currency
            FROM unnest(?::date[]) AS d(snap)
            JOIN employments e ON e.deleted_at IS NULL AND e.status NOT IN (\'pending\', \'cancelled\') AND e.hire_date <= d.snap
              AND (e.termination_date IS NULL OR e.termination_date >= d.snap)
            JOIN people p ON p.id = e.person_id
            '.$this->structure('d.snap').'
            LEFT JOIN LATERAL (SELECT c.base_salary, c.currency FROM employment_compensations c WHERE c.employment_id = e.id AND c.deleted_at IS NULL
              AND c.valid_from <= d.snap AND (c.valid_to IS NULL OR c.valid_to >= d.snap) ORDER BY c.valid_from DESC LIMIT 1) c ON true
            WHERE true '.$only;
        $bindings = ['{'.implode(',', $dates).'}'];
        if ($employmentId !== null) {
            $bindings[] = $employmentId;
        }

        return DB::affectingStatement($sql, $bindings);
    }

    private function insertEmploymentEvents(?string $employmentId): int
    {
        $today = now()->toDateString();
        $only = $employmentId === null ? '' : ' AND e.id = ?';
        $cols = 'INSERT INTO analytics_event_facts (tenant_id, fact_date, kind, employment_id, legal_entity_id, site_id, org_unit_id, job_profile_id,
              manager_employment_id, quantity, currency, source_type, source_id) ';
        $struct = 's.site_id, s.org_unit_id, s.job_profile_id, s.manager_employment_id';
        $queries = [
            // Altas y bajas de trabajadores (los practicantes se reportan aparte, RN-ANA-08).
            "SELECT e.tenant_id, e.hire_date, 'hire', e.id, e.legal_entity_id, {$struct}, 1, NULL, 'employment', e.id
               FROM employments e {$this->structure('e.hire_date')}
              WHERE e.deleted_at IS NULL AND e.kind = 'employee' AND e.status NOT IN ('pending', 'cancelled') AND e.hire_date <= ?::date",
            "SELECT e.tenant_id, e.termination_date, 'termination', e.id, e.legal_entity_id, {$struct}, 1, NULL, 'employment', e.id
               FROM employments e {$this->structure('e.termination_date')}
              WHERE e.deleted_at IS NULL AND e.kind = 'employee' AND e.status IN ('terminated', 'terminating') AND e.termination_date <= ?::date",
            "SELECT e.tenant_id, pa.effective_on, pa.kind, e.id, e.legal_entity_id, {$struct}, 1, NULL, 'personnel_action', pa.id
               FROM personnel_actions pa JOIN employments e ON e.id = pa.employment_id {$this->structure('pa.effective_on')}
              WHERE pa.deleted_at IS NULL AND pa.kind IN ('promotion', 'transfer') AND pa.status = 'applied' AND pa.effective_on <= ?::date",
            "SELECT e.tenant_id, r.starts_at::date, 'absence_days', e.id, e.legal_entity_id, {$struct}, COALESCE(r.days, 0), NULL, 'absence_request', r.id
               FROM absence_requests r JOIN employments e ON e.id = r.employment_id {$this->structure('r.starts_at::date')}
              WHERE r.deleted_at IS NULL AND r.status IN ('approved', 'in_progress', 'completed') AND r.starts_at::date <= ?::date",
            "SELECT e.tenant_id, ad.work_date, 'late_day', e.id, e.legal_entity_id, {$struct}, 1, NULL, 'attendance_day', ad.id
               FROM attendance_days ad JOIN employments e ON e.id = ad.employment_id {$this->structure('ad.work_date')}
              WHERE ad.late_minutes > 0 AND ad.work_date <= ?::date",
            "SELECT e.tenant_id, ad.work_date, 'overtime_hours', e.id, e.legal_entity_id, {$struct}, ad.overtime_minutes / 60.0, NULL, 'attendance_day', ad.id
               FROM attendance_days ad JOIN employments e ON e.id = ad.employment_id {$this->structure('ad.work_date')}
              WHERE ad.overtime_minutes > 0 AND ad.work_date <= ?::date",
            "SELECT e.tenant_id, pp.ends_on, 'labor_cost', e.id, ps.legal_entity_id, {$struct}, COALESCE(ps.gross_amount, 0) + COALESCE(ps.employer_contributions, 0),
                    ps.currency, 'payslip', ps.id
               FROM payslips ps JOIN payroll_periods pp ON pp.id = ps.payroll_period_id JOIN employments e ON e.id = ps.employment_id {$this->structure('pp.ends_on')}
              WHERE ps.status <> 'voided' AND pp.ends_on <= ?::date",
            "SELECT e.tenant_id, en.completed_at::date, 'training_completion', e.id, e.legal_entity_id, {$struct}, 1, NULL, 'enrollment', en.id
               FROM enrollments en JOIN employments e ON e.id = en.employment_id {$this->structure('en.completed_at::date')}
              WHERE en.status = 'completed' AND en.completed_at IS NOT NULL AND en.completed_at::date <= ?::date",
        ];
        $rows = 0;
        foreach ($queries as $q) {
            $bindings = [$today];
            if ($employmentId !== null) {
                $bindings[] = $employmentId;
            }
            $rows += DB::affectingStatement($cols.$q.$only, $bindings);
        }

        return $rows;
    }

    /**
     * Hechos sin relación laboral: accidentes de trabajo y vacantes (abiertas a cada foto y cubiertas).
     *
     * @param  array<int, string>  $dates
     */
    private function insertOrganizationEvents(array $dates): int
    {
        $today = now()->toDateString();
        $cols = 'INSERT INTO analytics_event_facts (tenant_id, fact_date, kind, employment_id, legal_entity_id, site_id, org_unit_id, job_profile_id,
              manager_employment_id, quantity, currency, source_type, source_id) ';
        $rows = DB::affectingStatement($cols."SELECT i.tenant_id, i.occurred_at::date, 'sst_accident', NULL, i.legal_entity_id, i.site_id, NULL, NULL, NULL, 1, NULL, 'sst_incident', i.id
              FROM sst_incidents i WHERE i.deleted_at IS NULL AND i.kind = 'work_accident' AND i.status <> 'dismissed' AND i.occurred_at::date <= ?::date", [$today]);
        $rows += DB::affectingStatement($cols."SELECT jr.tenant_id, d.snap, 'open_requisition', NULL, jr.legal_entity_id, jr.site_id, jr.org_unit_id, jr.job_profile_id, NULL, 1, NULL, 'job_requisition', jr.id
              FROM unnest(?::date[]) AS d(snap) JOIN job_requisitions jr ON jr.deleted_at IS NULL AND jr.opened_at IS NOT NULL
               AND jr.status NOT IN ('draft', 'pending_approval', 'approved') AND jr.opened_at::date <= d.snap
               AND (jr.closed_at IS NULL OR jr.closed_at::date > d.snap)", ['{'.implode(',', $dates).'}']);
        $rows += DB::affectingStatement($cols."SELECT jr.tenant_id, jr.closed_at::date, 'requisition_filled', NULL, jr.legal_entity_id, jr.site_id, jr.org_unit_id, jr.job_profile_id, NULL,
                   jr.closed_at::date - jr.opened_at::date, NULL, 'job_requisition', jr.id
              FROM job_requisitions jr WHERE jr.deleted_at IS NULL AND jr.status = 'filled' AND jr.opened_at IS NOT NULL AND jr.closed_at IS NOT NULL
               AND jr.closed_at::date <= ?::date", [$today]);

        return $rows;
    }
}
