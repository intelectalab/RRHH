<?php

namespace App\Modules\Timesheets\Infrastructure\Exports;

use App\Modules\Timesheets\Application\ProjectCosting;
use App\Shared\Exceptions\AyniException;
use App\Shared\Exports\ExportSource;
use App\Shared\Permissions\DataScope;
use App\Shared\Permissions\EffectivePermissions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * TSH-4 · El costeo de proyectos se exporta con el servicio común (UI-11) con el mismo alcance que la pantalla. Por
 * persona, el costo de la persona y por hora solo salen con time.timesheets.cost.view (quedan en el registro de
 * accesos con el canal «export»).
 */
final class ProjectCostsExportSource implements ExportSource
{
    public function __construct(private readonly ProjectCosting $costing, private readonly DataScope $scope) {}

    public function resource(): string
    {
        return 'project_costs';
    }

    public function permission(): string
    {
        return 'time.timesheets.view';
    }

    public function filters(): array
    {
        return ['from', 'to', 'group_by', 'project_id'];
    }

    public function build(array $filters, Request $request, EffectivePermissions $permissions, int $limit): array
    {
        $from = (string) ($filters['from'] ?? '');
        $to = (string) ($filters['to'] ?? '');
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) !== 1 || preg_match('/^\d{4}-\d{2}-\d{2}$/', $to) !== 1) {
            throw new AyniException('validation_failed', 422, (string) trans('timesheets.costs.range_too_long', ['days' => 366]));
        }
        $groupBy = (string) ($filters['group_by'] ?? 'project');
        $user = $request->user();
        abort_if($user === null, 401);
        $scope = $this->scope->employmentScope((string) $user->getAuthIdentifier(), $this->permission());
        $person = DB::table('users')->where('id', $user->getAuthIdentifier())->value('person_id');
        $own = $person === null ? [] : DB::table('employments')->where('person_id', $person)->pluck('id')->map(fn ($id): string => (string) $id)->all();
        $projectId = ($filters['project_id'] ?? '') === '' ? null : (string) $filters['project_id'];
        $rows = $this->costing->report($from, $to, $groupBy, $projectId, function ($q) use ($scope, $own): void {
            if ($scope === null) {
                return;
            }
            [$sql, $bindings] = $scope;
            $q->where(fn ($w) => $w->whereRaw("t.employment_id IN ({$sql})", $bindings)->orWhereIn('p.manager_employment_id', $own));
        });
        $withCost = $groupBy !== 'person' || $permissions->has('time.timesheets.cost.view');
        $columns = $groupBy === 'person' ? ['person_name', 'group_name', 'hours'] : ['group_name', 'hours'];
        if ($withCost) {
            $columns = array_merge($columns, $groupBy === 'person' ? ['person_cost', 'hourly_cost', 'currency'] : ['total_cost', 'currency']);
        }

        return [
            'columns' => $columns,
            'rows' => array_map(function (array $r) use ($groupBy, $withCost): array {
                $line = $groupBy === 'person' ? [(string) ($r['person_name'] ?? ''), (string) $r['group_name'], (string) $r['hours']] : [(string) $r['group_name'], (string) $r['hours']];
                if ($withCost) {
                    $money = $groupBy === 'person' ? [$r['person_cost'] ?? null, $r['hourly_cost'] ?? null] : [$r['total_cost'] ?? null];
                    foreach ($money as $m) {
                        $line[] = is_array($m) ? (string) $m['amount'] : '';
                    }
                    $first = $money[0];
                    $line[] = is_array($first) ? (string) $first['currency'] : '';
                }

                return $line;
            }, array_slice($rows, 0, $limit)),
            'sensitive' => $groupBy === 'person' && $withCost ? ['person_cost', 'hourly_cost'] : [],
            'truncated' => count($rows) > $limit,
        ];
    }
}
