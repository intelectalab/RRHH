<?php

namespace App\Modules\Ai\Application\Tools;

use App\Shared\Exceptions\AyniException;
use App\Shared\Labor\MasterData;
use App\Shared\Permissions\DataScope;
use App\Shared\Permissions\EffectivePermissions;
use App\Shared\Tenancy\TenancyScope;
use App\Shared\Time\LocalDate;
use App\Shared\Time\VacationBalances;
use App\Shared\Workflow\ApprovalRequests;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * IAR-3 · Ejecución de las herramientas de la IA con los permisos del usuario que pregunta, usando los mismos servicios
 * que la API (DataScope para el alcance, permisos por campo y registro de accesos a datos sensibles). La IA no tiene
 * acceso directo a la base: solo recibe el resultado tipado de estas herramientas.
 *  - Sin el permiso del recurso o del campo, la herramienta no corre y devuelve allowed = false con el permiso que
 *    falta; nunca la cifra (IAR-6: «lo indica sin revelar datos»).
 *  - Las herramientas personales (IAR-12) solo leen relaciones de la propia persona del usuario.
 */
final class AiDataTools
{
    public function __construct(
        private readonly AiToolRegistry $registry,
        private readonly DataScope $scope,
        private readonly VacationBalances $vacations,
        private readonly MasterData $masterData,
        private readonly ApprovalRequests $approvals,
    ) {}

    /**
     * @param  array<string, string>  $arguments
     * @return array{allowed: bool, tool: string, missing_permission: string|null, indicator: string, definition: string, value: string|null, unit: string,
     *     filters: array<string, mixed>, detail_path: string|null, sensitive: bool}
     */
    public function run(string $tool, array $arguments, string $userId, EffectivePermissions $permissions, string $locale): array
    {
        $def = $this->registry->get($tool);
        if ($def === null) {
            throw new AyniException('not_found', 404, (string) trans('errors.not_found'));
        }
        $base = ['tool' => $tool, 'indicator' => (string) trans("ai.tools.{$tool}.name", [], $locale), 'definition' => (string) trans("ai.tools.{$tool}.definition", [], $locale),
            'unit' => (string) trans("ai.tools.{$tool}.unit", [], $locale), 'sensitive' => $def['field_permission'] !== null];
        foreach (array_filter([$def['permission'], $def['field_permission']]) as $perm) {
            if (! $permissions->has($perm)) {
                return $base + ['allowed' => false, 'missing_permission' => $perm, 'value' => null, 'filters' => [], 'detail_path' => null];
            }
        }
        [$from, $to] = $this->period($arguments['period'] ?? 'quarter');
        // IAR-7 · Periodo explícito (el anterior, para explicar la variación).
        $isDate = fn (mixed $d): bool => is_string($d) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) === 1;
        if ($isDate($arguments['from'] ?? null) && $isDate($arguments['to'] ?? null) && $arguments['from'] <= $arguments['to']) {
            [$from, $to] = [$arguments['from'], $arguments['to']];
        }

        return $base + ['allowed' => true, 'missing_permission' => null] + match ($tool) {
            'headcount' => $this->headcount($userId, $def['permission'], $to),
            'joiners' => $this->movements('hire_date', $userId, $def['permission'], $from, $to),
            'leavers' => $this->movements('termination_date', $userId, $def['permission'], $from, $to),
            'turnover_rate' => $this->turnover($userId, $def['permission'], $from, $to),
            'average_salary' => $this->averageSalary($userId, $def['permission'], $to),
            'expiring_contracts' => $this->expiringContracts($userId, $def['permission'], $arguments['period'] ?? 'quarter'),
            'my_pending_approvals' => ['value' => (string) $this->approvals->pendingCountFor($userId), 'filters' => ['as_of' => LocalDate::string(), 'scope' => 'own'], 'detail_path' => '/aprobaciones'],
            'my_vacation_balance' => $this->myVacation($this->own($userId, $arguments), $to),
            'my_last_payslip' => $this->myPayslip($this->own($userId, $arguments)),
            default => throw new AyniException('not_found', 404, (string) trans('errors.not_found')),
        };
    }

    /**
     * @return array{0: string, 1: string}
     */
    public function period(string $period, int $back = 0): array
    {
        $now = LocalDate::today();
        [$start, $end] = match ($period) {
            'month' => [$now->copy()->startOfMonth()->subMonthsNoOverflow($back), null],
            'year' => [$now->copy()->startOfYear()->subYears($back), null],
            default => [$now->copy()->startOfQuarter()->subMonthsNoOverflow(3 * $back), null],
        };
        $end = $back === 0 ? $now->copy() : match ($period) {
            'month' => $start->copy()->endOfMonth(),
            'year' => $start->copy()->endOfYear(),
            default => $start->copy()->addMonthsNoOverflow(2)->endOfMonth(),
        };

        return [$start->toDateString(), $end->toDateString()];
    }

    /**
     * @return array{value: string, filters: array<string, mixed>, detail_path: string}
     */
    private function headcount(string $userId, string $perm, string $asOf): array
    {
        $q = DB::table('employments as e')->whereNull('e.deleted_at')->where('e.hire_date', '<=', $asOf)
            ->where(fn ($w) => $w->whereNull('e.termination_date')->orWhere('e.termination_date', '>=', $asOf))
            ->whereIn('e.status', ['active', 'suspended', 'terminating', 'terminated']);
        $restricted = $this->applyScope($q, $userId, $perm);

        return ['value' => (string) $q->count(), 'filters' => ['as_of' => $asOf, 'scope' => $restricted ? 'restricted' : 'organization'], 'detail_path' => '/personas/colaboradores'];
    }

    /**
     * @return array{value: string, filters: array<string, mixed>, detail_path: string}
     */
    private function movements(string $column, string $userId, string $perm, string $from, string $to): array
    {
        $q = DB::table('employments as e')->whereNull('e.deleted_at')->whereBetween("e.{$column}", [$from, $to]);
        $restricted = $this->applyScope($q, $userId, $perm);

        return ['value' => (string) $q->count(), 'filters' => ['from' => $from, 'to' => $to, 'scope' => $restricted ? 'restricted' : 'organization'], 'detail_path' => '/personas/colaboradores'];
    }

    /**
     * @return array{value: string, filters: array<string, mixed>, detail_path: string}
     */
    private function turnover(string $userId, string $perm, string $from, string $to): array
    {
        $movements = $this->movements('termination_date', $userId, $perm, $from, $to);
        $exits = (int) $movements['value'];
        $avg = ((int) $this->headcount($userId, $perm, $from)['value'] + (int) $this->headcount($userId, $perm, $to)['value']) / 2;

        return ['value' => $avg > 0 ? number_format($exits * 100 / $avg, 1, '.', '') : '0.0', 'filters' => ['from' => $from, 'to' => $to, 'exits' => $exits,
            'average_headcount' => $avg, 'scope' => $movements['filters']['scope']], 'detail_path' => '/personas/colaboradores'];
    }

    /**
     * Sueldo base promedio vigente por moneda (campo sensible: exige people.employments.salary.view y queda en el
     * registro de accesos con canal «ai»).
     *
     * @return array{value: string, filters: array<string, mixed>, detail_path: string}
     */
    private function averageSalary(string $userId, string $perm, string $asOf): array
    {
        // HIS-6 · El sueldo vigente se pide a MasterData, persona por persona de su alcance.
        $q = DB::table('employments as e')->whereNull('e.deleted_at')->whereIn('e.status', ['active', 'suspended', 'terminating']);
        $restricted = $this->applyScope($q, $userId, $perm);
        $totals = [];
        foreach ($q->orderBy('e.id')->pluck('e.id') as $id) {
            $salary = $this->masterData->salaryAt((string) $id, $asOf);
            if ($salary === null || ! is_numeric($salary['amount'])) {
                continue;
            }
            $totals[$salary['currency']] ??= ['sum' => '0', 'n' => 0];
            $totals[$salary['currency']]['sum'] = bcadd($totals[$salary['currency']]['sum'], $salary['amount'], 2);
            $totals[$salary['currency']]['n']++;
        }
        ksort($totals);
        DB::table('data_access_logs')->insert([
            'tenant_id' => TenancyScope::requireTenant(), 'user_id' => $userId, 'access_kind' => 'ai', 'data_category' => 'salary',
            'subject_person_id' => null, 'entity_type' => 'AiTool.average_salary', 'entity_id' => null, 'fields' => '{base_salary}',
            'ip' => request()->ip(), 'occurred_at' => now()->format('Y-m-d H:i:s.uP'),
        ]);
        $value = implode(' · ', array_map(fn (string $cur, array $t): string => $cur.' '.bcdiv($t['sum'], (string) $t['n'], 2), array_keys($totals), $totals));

        return ['value' => $value === '' ? '—' : $value, 'filters' => ['as_of' => $asOf, 'scope' => $restricted ? 'restricted' : 'organization',
            'people' => array_sum(array_column($totals, 'n'))], 'detail_path' => '/compensacion/bandas'];
    }

    /**
     * @return array{value: string, filters: array<string, mixed>, detail_path: string}
     */
    private function myVacation(?string $employment, string $asOf): array
    {
        if ($employment === null) {
            return ['value' => '—', 'filters' => ['own' => true], 'detail_path' => '/tiempo/vacaciones'];
        }
        $b = $this->vacations->balance($employment, $asOf);

        return ['value' => $b['totals']['available'], 'filters' => ['own' => true, 'as_of' => $asOf, 'employment_id' => $employment], 'detail_path' => '/tiempo/vacaciones'];
    }

    /**
     * Última boleta publicada de la propia persona (las generadas sin publicar no las ve el colaborador).
     *
     * @return array{value: string, filters: array<string, mixed>, detail_path: string}
     */
    private function myPayslip(?string $employment): array
    {
        $row = $employment === null ? null : DB::table('payslips as ps')->join('payroll_periods as pp', 'pp.id', '=', 'ps.payroll_period_id')
            ->where('ps.employment_id', $employment)->whereIn('ps.status', ['published', 'viewed', 'acknowledged'])
            ->orderByDesc('pp.starts_on')->orderByDesc('ps.created_at')
            ->first(['ps.id', 'ps.net_amount', 'ps.currency', 'pp.period_year', 'pp.period_number']);
        if ($row === null) {
            return ['value' => '—', 'filters' => ['own' => true], 'detail_path' => '/mi/boletas'];
        }
        $period = sprintf('%d-%02d', (int) $row->period_year, (int) $row->period_number);

        return ['value' => $row->currency.' '.$row->net_amount, 'filters' => ['own' => true, 'period' => $period, 'payslip_id' => (string) $row->id], 'detail_path' => '/mi/boletas'];
    }

    /**
     * IAR-12 · Relación propia a consultar: la pedida solo si es de la persona del usuario (si no, 404, como en la
     * API); sin pedido, la activa más reciente.
     *
     * @param  array<string, string>  $arguments
     */
    private function own(string $userId, array $arguments): ?string
    {
        $requested = $arguments['employment_id'] ?? null;
        if ($requested === null) {
            return $this->ownEmployment($userId);
        }
        $own = Str::isUuid($requested) ? $this->ownEmployment($userId, $requested) : null;
        if ($own === null) {
            throw new AyniException('not_found', 404, (string) trans('errors.not_found'));
        }

        return $own;
    }

    public function ownEmployment(string $userId, ?string $requested = null): ?string
    {
        $q = DB::table('employments as e')->join('users as u', 'u.person_id', '=', 'e.person_id')->where('u.id', $userId)->whereNull('e.deleted_at');
        if ($requested !== null) {
            return $q->where('e.id', $requested)->value('e.id') === null ? null : $requested;
        }
        $id = $q->orderByRaw("CASE e.status WHEN 'active' THEN 0 WHEN 'suspended' THEN 1 ELSE 2 END")->orderByDesc('e.hire_date')->value('e.id');

        return $id === null ? null : (string) $id;
    }

    /**
     * Contratos vigentes que vencen desde hoy hasta un mes, tres meses o un año después.
     *
     * @return array{value: string, filters: array<string, mixed>, detail_path: string}
     */
    private function expiringContracts(string $userId, string $perm, string $period): array
    {
        $today = LocalDate::today();
        $to = $today->addMonthsNoOverflow(['month' => 1, 'year' => 12][$period] ?? 3)->toDateString();
        $q = DB::table('contracts as c')->join('employments as e', 'e.id', '=', 'c.employment_id')->whereNull('c.deleted_at')->whereNull('e.deleted_at')
            ->where('c.status', 'active')->whereBetween('c.valid_to', [$today->toDateString(), $to]);
        $restricted = $this->applyScope($q, $userId, $perm);

        return ['value' => (string) $q->count(), 'filters' => ['from' => $today->toDateString(), 'to' => $to, 'scope' => $restricted ? 'restricted' : 'organization'], 'detail_path' => '/personas/contratos'];
    }

    private function applyScope(Builder $q, string $userId, string $perm): bool
    {
        $scope = $this->scope->employmentScope($userId, $perm);
        if ($scope === null) {
            return false;
        }
        $q->whereRaw("e.id IN ({$scope[0]})", $scope[1]);

        return true;
    }
}
