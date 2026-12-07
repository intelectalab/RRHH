<?php

namespace App\Modules\Timesheets\Application;

use App\Modules\Timesheets\Infrastructure\Models\Timesheet;
use App\Shared\Exceptions\AyniException;
use App\Shared\Labor\MasterData;
use App\Shared\Settings\ParameterResolver;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * TSH-4 · Costeo de proyectos con el tiempo aprobado (RN-TSH-04).
 *
 * El costo por hora de cada línea se fija al aprobar la hoja y se obtiene a la fecha de la línea: la tarifa de costo
 * del miembro en el proyecto si la tiene; si no, el sueldo vigente del servicio de datos maestros (HIS-6) llevado a
 * hora con hojas_tiempo.horas_mes_costeo (estimación de la organización). El costo por hora y el de cada persona son
 * sensibles (time.timesheets.cost.view); el total de un proyecto, cliente o centro de costo no revela sueldos.
 */
final class ProjectCosting
{
    public const GROUPS = ['project', 'client', 'cost_center', 'person'];

    /** Periodos de pago por mes, para llevar un sueldo no mensual a mensual. */
    private const PER_MONTH = ['monthly' => '1', 'biweekly' => '2', 'weekly' => '4.3333', 'daily' => '30'];

    public function __construct(private readonly MasterData $master, private readonly ParameterResolver $parameters) {}

    public function cost(Timesheet $sheet): void
    {
        $employmentId = (string) $sheet->employment_id;
        $legalEntity = DB::table('employments')->where('id', $employmentId)->value('legal_entity_id');
        foreach (DB::table('timesheet_entries')->where('timesheet_id', $sheet->id)->get() as $e) {
            $date = substr((string) $e->work_date, 0, 10);
            [$rate, $currency, $source] = $this->hourlyCost($employmentId, (string) $e->project_id, $date, $legalEntity === null ? null : (string) $legalEntity);
            DB::table('timesheet_entries')->where('id', $e->id)->update([
                'hourly_cost' => $rate === null ? null : (string) $rate,
                'cost_amount' => $rate === null ? null : (string) $rate->multipliedBy((string) $e->hours)->toScale(2, RoundingMode::HALF_UP),
                'currency' => $currency,
                'cost_source' => $source,
            ]);
        }
    }

    /**
     * @return array{0: BigDecimal|null, 1: string|null, 2: string}
     */
    public function hourlyCost(string $employmentId, string $projectId, string $date, ?string $legalEntityId): array
    {
        $member = DB::table('project_members')->where('project_id', $projectId)->where('employment_id', $employmentId)->first(['cost_rate', 'currency']);
        if ($member !== null && $member->cost_rate !== null) {
            return [BigDecimal::of((string) $member->cost_rate)->toScale(2, RoundingMode::HALF_UP), $member->currency === null ? null : (string) $member->currency, 'project_rate'];
        }
        $salary = $this->master->salaryAt($employmentId, $date);
        if ($salary === null) {
            return [null, null, 'unavailable'];
        }
        $amount = BigDecimal::of($salary['amount']);
        if ($salary['pay_frequency'] === 'hourly') {
            return [$amount->toScale(2, RoundingMode::HALF_UP), $salary['currency'], 'salary'];
        }
        $hours = BigDecimal::of((string) ($this->parameters->value('hojas_tiempo.horas_mes_costeo', $legalEntityId, $date) ?? '240'));
        if ($hours->isNegativeOrZero()) {
            return [null, null, 'unavailable'];
        }
        $monthly = $amount->multipliedBy(self::PER_MONTH[$salary['pay_frequency']] ?? '1');

        return [$monthly->dividedBy($hours, 2, RoundingMode::HALF_UP), $salary['currency'], 'salary'];
    }

    /**
     * Horas y costo del tiempo aprobado (o bloqueado) en el rango, por proyecto, cliente, centro de costo o persona y
     * proyecto. Solo el agrupamiento por persona lleva costo por persona y por hora (campos sensibles).
     *
     * @param  callable(Builder): void  $scope  limita las líneas al alcance de quien consulta
     * @return list<array<string, mixed>>
     */
    public function report(string $from, string $to, string $groupBy, ?string $projectId, callable $scope): array
    {
        if (! in_array($groupBy, self::GROUPS, true)) {
            throw new AyniException('validation_failed', 422, (string) trans('timesheets.costs.group_by_invalid'));
        }
        if ($to < $from || CarbonImmutable::parse($from)->diffInDays(CarbonImmutable::parse($to)) > 366) {
            throw new AyniException('validation_failed', 422, (string) trans('timesheets.costs.range_too_long', ['days' => 366]));
        }
        $q = DB::table('timesheet_entries as e')->join('timesheets as t', 't.id', '=', 'e.timesheet_id')->join('projects as p', 'p.id', '=', 'e.project_id')
            ->leftJoin('cost_centers as c', 'c.id', '=', 'p.cost_center_id')
            ->whereIn('t.status', ['approved', 'locked'])->whereBetween('e.work_date', [$from, $to])
            ->when($projectId !== null, fn ($w) => $w->where('e.project_id', $projectId));
        $scope($q);
        [$key, $name, $extra] = match ($groupBy) {
            'project' => ['p.id', "p.code || ' · ' || p.name", ['p.client_name', 'p.is_billable', 'p.budget_hours']],
            'client' => ["coalesce(p.client_name, '')", "coalesce(p.client_name, '')", []],
            'cost_center' => ["coalesce(c.id::text, '')", "coalesce(c.name, '')", []],
            'person' => ["t.employment_id::text || '|' || p.id::text", "p.code || ' · ' || p.name", ['t.employment_id', 'p.id as project_id']],
        };
        $select = array_merge(["{$key} as group_key", "{$name} as group_name", 'sum(e.hours) as hours', 'sum(e.cost_amount) as cost', 'max(e.currency) as currency',
            'count(e.id) filter (where e.cost_amount is null) as uncosted_lines'], $extra);
        $groupCols = array_merge([DB::raw($key), DB::raw($name)], array_map(fn (string $c): string => explode(' as ', $c)[0], $extra));
        $rows = $q->selectRaw(implode(', ', $select))->groupBy($groupCols)->orderBy('group_name')->limit(2000)->get();

        $names = [];
        if ($groupBy === 'person') {
            $names = DB::table('employments as em')->join('people as pe', 'pe.id', '=', 'em.person_id')->whereIn('em.id', $rows->pluck('employment_id')->unique()->values())
                ->get(['em.id', 'pe.first_names', 'pe.paternal_surname'])->mapWithKeys(fn ($r): array => [(string) $r->id => trim($r->first_names.' '.$r->paternal_surname)])->all();
        }

        return array_values($rows->map(function ($r) use ($groupBy, $names): array {
            $money = fn ($v): ?array => $v === null ? null : ['amount' => (string) BigDecimal::of((string) $v)->toScale(2, RoundingMode::HALF_UP), 'currency' => (string) ($r->currency ?? 'PEN')];
            $row = [
                'id' => (string) $r->group_key,
                'group_by' => $groupBy,
                'group_key' => (string) $r->group_key,
                'group_name' => (string) $r->group_name,
                'hours' => (string) BigDecimal::of((string) $r->hours)->toScale(2),
                'uncosted_lines' => (int) $r->uncosted_lines,
            ];
            if ($groupBy === 'person') {
                $hours = BigDecimal::of((string) $r->hours);
                $row += [
                    'employment_id' => (string) $r->employment_id,
                    'person_name' => $names[(string) $r->employment_id] ?? null,
                    'project_id' => (string) $r->project_id,
                ];
                // Sin costo (líneas sin sueldo ni tarifa) los montos no viajan.
                if ($r->cost !== null) {
                    $row['person_cost'] = $money($r->cost);
                    if (! $hours->isZero()) {
                        $row['hourly_cost'] = $money(BigDecimal::of((string) $r->cost)->dividedBy($hours, 2, RoundingMode::HALF_UP));
                    }
                }
            } else {
                if ($r->cost !== null) {
                    $row['total_cost'] = $money($r->cost);
                }
                if ($groupBy === 'project') {
                    $row += ['project_id' => (string) $r->group_key, 'client_name' => $r->client_name, 'billable' => (bool) $r->is_billable,
                        'budget_hours' => $r->budget_hours === null ? null : (string) $r->budget_hours];
                }
            }

            return $row;
        })->all());
    }
}
