<?php

namespace App\Modules\Benefits\Application;

use App\Shared\Labor\MasterData;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * BNF-2 · Reglas de elegibilidad, evaluadas con los datos vigentes de la ficha (C-11, MasterData) a una fecha:
 *  - Un beneficio sin reglas es para todos los de su empresa (o de toda la organización si no tiene empresa).
 *  - Cada regla junta condiciones que deben cumplirse todas (empresa, sede, unidad con o sin sus subunidades, puesto,
 *    nivel, categoría, antigüedad mínima en meses, tipo de relación y categoría de trabajador); basta una regla.
 *  - RN-BNF-01 · Quien no cumple no ve el beneficio como disponible; un cambio de puesto o traslado se reevalúa con
 *    los datos del día del cambio (RN-BNF-04).
 */
final class Eligibility
{
    public function __construct(private readonly MasterData $master) {}

    /**
     * Datos de la relación laboral que usan las reglas, a una fecha; null si no tiene asignación vigente.
     *
     * @return array{employment_id: string, legal_entity_id: string, site_id: string, org_unit_id: string, units: list<string>, job_profile_id: string, job_level_id: ?string, job_category_id: ?string, kind: string, worker_category: string, tenure_months: int, status: string}|null
     */
    public function facts(string $employmentId, string $asOf): ?array
    {
        $e = DB::table('employments')->where('id', $employmentId)->whereNull('deleted_at')->first(['id', 'kind', 'worker_category', 'hire_date', 'seniority_date', 'status', 'legal_entity_id']);
        $a = $this->master->at($employmentId, $asOf);
        if ($e === null || $a === null) {
            return null;
        }
        $profile = DB::table('job_profiles')->where('id', $a['job_profile_id'])->first(['job_level_id', 'job_category_id']);
        $since = CarbonImmutable::parse((string) ($e->seniority_date ?? $e->hire_date));

        return [
            'employment_id' => $employmentId, 'legal_entity_id' => (string) $e->legal_entity_id, 'site_id' => $a['site_id'], 'org_unit_id' => $a['org_unit_id'],
            'units' => $this->ancestors($a['org_unit_id']), 'job_profile_id' => $a['job_profile_id'],
            'job_level_id' => $profile?->job_level_id === null ? null : (string) $profile->job_level_id,
            'job_category_id' => $profile?->job_category_id === null ? null : (string) $profile->job_category_id,
            'kind' => (string) $e->kind, 'worker_category' => (string) $e->worker_category,
            'tenure_months' => max(0, (int) $since->diffInMonths(CarbonImmutable::parse($asOf))), 'status' => (string) $e->status,
        ];
    }

    /**
     * ¿La relación es elegible para el beneficio a la fecha? (con el motivo cuando no lo es).
     *
     * @param  array<string, mixed>|null  $facts
     * @return array{eligible: bool, reason: ?string}
     */
    public function evaluate(\stdClass $benefit, ?array $facts, string $asOf): array
    {
        if ($facts === null || in_array($facts['status'], ['terminated', 'cancelled', 'pending'], true)) {
            return ['eligible' => false, 'reason' => 'no_active_assignment'];
        }
        if ((string) $benefit->status !== 'active' || ($benefit->starts_on !== null && substr((string) $benefit->starts_on, 0, 10) > $asOf)
            || ($benefit->ends_on !== null && substr((string) $benefit->ends_on, 0, 10) < $asOf)) {
            return ['eligible' => false, 'reason' => 'benefit_not_available'];
        }
        if ($benefit->legal_entity_id !== null && (string) $benefit->legal_entity_id !== $facts['legal_entity_id']) {
            return ['eligible' => false, 'reason' => 'other_legal_entity'];
        }
        $rules = DB::table('benefit_eligibility_rules')->where('benefit_id', $benefit->id)->get();
        if ($rules->isEmpty()) {
            return ['eligible' => true, 'reason' => null];
        }
        foreach ($rules as $r) {
            if ($this->matches($r, $facts)) {
                return ['eligible' => true, 'reason' => null];
            }
        }

        return ['eligible' => false, 'reason' => 'rules_not_met'];
    }

    /**
     * Beneficios activos para los que la relación es elegible a la fecha.
     *
     * @return list<\stdClass>
     */
    public function eligibleBenefits(string $employmentId, string $asOf): array
    {
        $facts = $this->facts($employmentId, $asOf);
        $out = [];
        foreach (DB::table('benefits')->whereNull('deleted_at')->where('status', 'active')->orderBy('name')->get() as $b) {
            if ($this->evaluate($b, $facts, $asOf)['eligible']) {
                $out[] = $b;
            }
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $f
     */
    private function matches(\stdClass $r, array $f): bool
    {
        $eq = fn (?string $want, ?string $have): bool => $want === null || $want === $have;
        if (! $eq($r->legal_entity_id, $f['legal_entity_id']) || ! $eq($r->site_id, $f['site_id']) || ! $eq($r->job_profile_id, $f['job_profile_id'])
            || ! $eq($r->job_level_id, $f['job_level_id']) || ! $eq($r->job_category_id, $f['job_category_id'])) {
            return false;
        }
        if ($r->org_unit_id !== null) {
            $ok = (bool) $r->include_subunits ? in_array((string) $r->org_unit_id, $f['units'], true) : (string) $r->org_unit_id === $f['org_unit_id'];
            if (! $ok) {
                return false;
            }
        }
        if ($r->min_tenure_months !== null && $f['tenure_months'] < (int) $r->min_tenure_months) {
            return false;
        }
        if ($r->employment_kind !== null && $r->employment_kind !== '' && (string) $r->employment_kind !== $f['kind']) {
            return false;
        }

        return $r->worker_category === null || $r->worker_category === '' || (string) $r->worker_category === $f['worker_category'];
    }

    /**
     * Unidad y sus ancestros (para reglas «con sus subunidades»).
     *
     * @return list<string>
     */
    private function ancestors(string $unitId): array
    {
        $rows = DB::select('WITH RECURSIVE t AS (SELECT id, parent_id FROM org_units WHERE id = ? UNION SELECT o.id, o.parent_id FROM org_units o JOIN t ON o.id = t.parent_id) SELECT id FROM t', [$unitId]);

        return array_values(array_map(fn ($r): string => (string) $r->id, $rows));
    }
}
