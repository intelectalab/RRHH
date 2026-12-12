<?php

namespace App\Modules\Unions\Application;

use App\Modules\Unions\Application\UnionAccess as Access;
use App\Shared\LegalParameters\LegalParameters;
use App\Shared\Notifications\Notifier;
use App\Shared\Setup\CountryPackData;
use App\Shared\Tenancy\TenancyScope;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;

/**
 * SIN-3 · Licencias sindicales (RN-SIN-05). Cada dirigente (afiliación marcada como representante) tiene un cupo por
 * sindicato y año: el del parámetro legal sindical_licencia_dias_anio (por validar: sin valor confirmado no hay cupo
 * legal) mejorado por la cláusula de licencia del convenio vigente (se toma el mayor). La licencia es una ausencia de
 * categoría «union» (justificada); lo usado se recalcula desde las ausencias aprobadas del año, así que aprobar o
 * cancelar dos veces no descuenta dos veces. Si lo usado supera el cupo, se avisa a RR.HH.: requiere autorización.
 */
final class UnionLeaves
{
    public function __construct(private readonly Access $access, private readonly LegalParameters $legal, private readonly Notifier $notifier) {}

    /**
     * Crea o ajusta el saldo del año de cada representación vigente de la relación.
     */
    public function ensure(string $employmentId, int $year): void
    {
        $from = sprintf('%04d-01-01', $year);
        $to = sprintf('%04d-12-31', $year);
        $reps = DB::table('union_memberships')->where('employment_id', $employmentId)->where('is_representative', true)->whereNull('deleted_at')
            ->where('valid_from', '<=', $to)->where(fn ($q) => $q->whereNull('valid_to')->orWhere('valid_to', '>=', $from))->distinct()->pluck('union_id');
        foreach ($reps as $unionId) {
            $granted = $this->granted((string) $unionId, $to);
            $row = DB::table('union_leave_balances')->where('union_id', $unionId)->where('employment_id', $employmentId)->where('fiscal_year', $year)->first(['id', 'granted_days']);
            if ($row === null) {
                DB::table('union_leave_balances')->insert(['tenant_id' => TenancyScope::requireTenant(), 'union_id' => $unionId, 'employment_id' => $employmentId,
                    'fiscal_year' => $year, 'granted_days' => $granted, 'used_days' => $this->used($employmentId, $year)]);
            } elseif ((string) BigDecimal::of((string) $row->granted_days) !== (string) BigDecimal::of($granted)) {
                DB::table('union_leave_balances')->where('id', $row->id)->update(['granted_days' => $granted]);
            }
        }
    }

    /**
     * Recalcula lo usado del año tras aprobar o cancelar una licencia sindical; avisa si se excede el cupo.
     */
    public function recompute(string $employmentId, int $year): void
    {
        $this->ensure($employmentId, $year);
        $used = $this->used($employmentId, $year);
        foreach (DB::table('union_leave_balances as b')->join('unions as u', 'u.id', '=', 'b.union_id')->where('b.employment_id', $employmentId)->where('b.fiscal_year', $year)
            ->get(['b.id', 'b.granted_days', 'b.used_days', 'u.name', 'u.legal_entity_id']) as $b) {
            if ((string) BigDecimal::of((string) $b->used_days) === $used) {
                continue;
            }
            DB::table('union_leave_balances')->where('id', $b->id)->update(['used_days' => $used]);
            if (BigDecimal::of($used)->isGreaterThan((string) $b->granted_days) && ! BigDecimal::of((string) $b->used_days)->isGreaterThan((string) $b->granted_days)) {
                $name = DB::table('employments as e')->join('people as p', 'p.id', '=', 'e.person_id')->where('e.id', $employmentId)->selectRaw("trim(p.first_names || ' ' || p.paternal_surname) as n")->value('n');
                $this->notifier->notify('unions.leave_exceeded', $this->access->usersWith('unions.unions.manage_leaves'),
                    ['employee' => (string) $name, 'used' => $used, 'granted' => (string) $b->granted_days, 'year' => (string) $year], 'union_leave_balance', (string) $b->id);
            }
        }
    }

    /**
     * Saldos de un sindicato y año (solo con el permiso de licencias; revela a los dirigentes).
     *
     * @return list<array<string, mixed>>
     */
    public function balances(string $userId, string $unionId, int $year): array
    {
        $entity = DB::table('unions')->where('id', $unionId)->whereNull('deleted_at')->value('legal_entity_id');
        if ($entity === null || ! $this->access->reachesEntity($userId, 'unions.unions.manage_leaves', (string) $entity)) {
            throw Access::notFound();
        }

        return array_values(DB::table('union_leave_balances as b')->join('employments as e', 'e.id', '=', 'b.employment_id')->join('people as p', 'p.id', '=', 'e.person_id')
            ->where('b.union_id', $unionId)->where('b.fiscal_year', $year)->orderBy('p.paternal_surname')
            ->get(['b.id', 'b.employment_id', 'e.employee_code', 'p.first_names', 'p.paternal_surname', 'b.fiscal_year', 'b.granted_days', 'b.used_days'])
            ->map(fn (\stdClass $b): array => ['id' => (string) $b->id, 'employment_id' => (string) $b->employment_id, 'employee_code' => $b->employee_code,
                'employee_name' => trim(((string) $b->first_names).' '.((string) $b->paternal_surname)), 'fiscal_year' => (int) $b->fiscal_year,
                'granted_days' => (string) BigDecimal::of((string) $b->granted_days), 'used_days' => (string) BigDecimal::of((string) $b->used_days),
                'remaining_days' => (string) BigDecimal::of((string) $b->granted_days)->minus((string) $b->used_days),
                'exceeded' => BigDecimal::of((string) $b->used_days)->isGreaterThan((string) $b->granted_days)])->all());
    }

    private function granted(string $unionId, string $asOf): string
    {
        $legal = $this->legal->at(CountryPackData::tenantCountry(), 'sindical_licencia_dias_anio', $asOf);
        $base = is_array($legal) && is_numeric($legal['value']) ? BigDecimal::of((string) $legal['value']) : BigDecimal::zero();
        $clause = DB::table('collective_agreement_clauses as c')->join('collective_agreements as a', 'a.id', '=', 'c.collective_agreement_id')
            ->where('a.union_id', $unionId)->where('a.status', 'active')->whereNull('a.deleted_at')->where('c.kind', 'leave')->whereNotNull('c.leave_days_per_year')
            ->where('a.valid_from', '<=', $asOf)->max('c.leave_days_per_year');
        if ($clause !== null && BigDecimal::of((string) $clause)->isGreaterThan($base)) {
            $base = BigDecimal::of((string) $clause);
        }

        return (string) $base->toScale(2);
    }

    private function used(string $employmentId, int $year): string
    {
        $v = DB::table('absence_requests as r')->join('absence_types as t', 't.id', '=', 'r.absence_type_id')->where('r.employment_id', $employmentId)
            ->where('t.category', 'union')->where('r.status', 'approved')->whereRaw('extract(year from COALESCE(r.starts_on, r.starts_at::date)) = ?', [$year])
            ->selectRaw('COALESCE(sum(COALESCE(r.days, r.calendar_days, (COALESCE(r.ends_on, r.ends_at::date) - COALESCE(r.starts_on, r.starts_at::date) + 1))), 0) as d')->value('d');

        return (string) BigDecimal::of((string) $v)->toScale(2);
    }
}
