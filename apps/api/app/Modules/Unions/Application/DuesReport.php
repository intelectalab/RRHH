<?php

namespace App\Modules\Unions\Application;

use App\Modules\Compliance\Application\ComplianceAccess as Access;
use App\Shared\Tenancy\TenancyScope;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;

/**
 * SIN-2 · Relación de aportes al sindicato de un periodo (AAAA-MM): la cuota efectivamente descontada en planilla
 * (incidencias de origen sindical aplicadas o aprobadas de los periodos regulares del mes) por trabajador afiliado.
 * Revela la afiliación: exige unions.memberships.view y deja fila en el registro de accesos (categoría union).
 */
final class DuesReport
{
    public function __construct(private readonly Access $access) {}

    /** @return array{union_id: string, union_name: string, period: string, items: list<array<string, mixed>>, total: array{amount: string, currency: string}|null} */
    public function build(string $userId, string $unionId, string $period, ?string $ip): array
    {
        if (preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $period) !== 1) {
            throw Access::invalid('period', (string) trans('unions.errors.period'));
        }
        $union = DB::table('unions')->where('id', $unionId)->whereNull('deleted_at')->first(['id', 'name', 'legal_entity_id']);
        if ($union === null || ! $this->access->reachesEntity($userId, 'unions.memberships.view', (string) $union->legal_entity_id)) {
            throw Access::notFound();
        }
        $rows = DB::table('payroll_incidents as i')->join('payroll_periods as pp', 'pp.id', '=', 'i.payroll_period_id')
            ->join('union_memberships as m', 'm.id', '=', 'i.source_id')->join('employments as e', 'e.id', '=', 'i.employment_id')->join('people as p', 'p.id', '=', 'e.person_id')
            ->where('i.source', 'union')->where('i.source_type', 'union_membership')->whereIn('i.status', ['approved', 'applied'])->whereNull('i.deleted_at')
            ->where('m.union_id', $unionId)->where('pp.kind', 'regular')->whereRaw("to_char(pp.starts_on, 'YYYY-MM') = ?", [$period])
            ->orderBy('p.paternal_surname')->get(['i.employment_id', 'e.person_id', 'e.employee_code', 'p.first_names', 'p.paternal_surname', 'i.amount', 'i.currency', 'i.status']);
        $items = [];
        $total = BigDecimal::zero();
        $currency = null;
        foreach ($rows as $r) {
            $items[] = ['employment_id' => (string) $r->employment_id, 'employee_code' => $r->employee_code, 'employee_name' => trim(((string) $r->first_names).' '.((string) $r->paternal_surname)),
                'amount' => ['amount' => (string) BigDecimal::of((string) $r->amount)->toScale(2), 'currency' => (string) $r->currency], 'applied' => (string) $r->status === 'applied'];
            $total = $total->plus((string) $r->amount);
            $currency ??= (string) $r->currency;
        }
        if ($items !== []) {
            $now = now()->format('Y-m-d H:i:s.uP');
            DB::table('data_access_logs')->insert(array_map(fn (\stdClass $r): array => ['tenant_id' => TenancyScope::requireTenant(), 'user_id' => $userId,
                'access_kind' => 'export', 'data_category' => 'union', 'subject_person_id' => (string) $r->person_id, 'entity_type' => 'UnionDuesReport',
                'entity_id' => $unionId, 'fields' => '{union_id,employment_id,amount}', 'ip' => $ip, 'occurred_at' => $now], $rows->all()));
        }

        return ['union_id' => (string) $union->id, 'union_name' => (string) $union->name, 'period' => $period, 'items' => $items,
            'total' => $currency === null ? null : ['amount' => (string) $total->toScale(2), 'currency' => $currency]];
    }
}
