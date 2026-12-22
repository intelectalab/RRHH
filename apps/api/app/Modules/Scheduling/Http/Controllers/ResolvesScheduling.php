<?php

namespace App\Modules\Scheduling\Http\Controllers;

use App\Modules\Scheduling\Application\ShiftPlanner;
use App\Shared\Exceptions\AyniException;
use App\Shared\Exceptions\InvalidFilterException;
use App\Shared\Permissions\DataScope;
use App\Shared\Time\LocalDate;
use App\Shared\Vigencia\EffectiveDated;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * TUR · Ayudas comunes de los controladores: alcance por relación laboral (regla 6, en la consulta), búsqueda
 * por id con 404 y lectura de fechas y rangos.
 */
trait ResolvesScheduling
{
    abstract protected function scope(): DataScope;

    protected function userId(Request $request): string
    {
        return (string) $request->user()?->getAuthIdentifier();
    }

    /** 404 si la relación laboral no existe o está fuera del alcance del permiso. */
    protected function employmentInScope(Request $request, string $employmentId, string $permission): string
    {
        abort_unless(preg_match('/^[0-9a-f-]{36}$/i', $employmentId) === 1, 404);
        $q = DB::table('employments')->where('id', $employmentId)->whereNull('deleted_at');
        $this->scope()->applyEmployment($q, $request, $permission, 'id');
        abort_unless($q->exists(), 404);

        return strtolower($employmentId);
    }

    /**
     * Relaciones laborales a planificar: las indicadas, o las de una unidad (con sus unidades hijas) o sede a la
     * fecha; siempre dentro del alcance del permiso.
     *
     * @param  array<string, mixed>  $data
     * @return list<string>
     */
    protected function targetEmployments(Request $request, array $data, string $permission, string $date): array
    {
        $q = DB::table('employments as e')->whereNull('e.deleted_at')->whereNotIn('e.status', ['cancelled', 'terminated']);
        if (! empty($data['employment_ids'])) {
            $q->whereIn('e.id', (array) $data['employment_ids']);
        } elseif (! empty($data['org_unit_id']) || ! empty($data['site_id'])) {
            $a = DB::table('employment_assignments as a')->whereNull('a.deleted_at')->select('a.employment_id');
            EffectiveDated::applyAsOf($a, $date, 'a.valid_from', 'a.valid_to');
            if (! empty($data['org_unit_id'])) {
                $a->whereRaw('a.org_unit_id IN (WITH RECURSIVE tree AS (SELECT id FROM org_units WHERE id = ? UNION SELECT c.id FROM org_units c JOIN tree t ON c.parent_id = t.id) SELECT id FROM tree)', [$data['org_unit_id']]);
            }
            if (! empty($data['site_id'])) {
                $a->where('a.site_id', $data['site_id']);
            }
            $q->whereIn('e.id', $a);
        } else {
            throw new AyniException('validation_failed', 422, (string) trans('scheduling.no_people'), [['field' => 'employment_ids', 'rule' => 'required_without', 'message' => (string) trans('scheduling.no_people')]]);
        }
        $this->scope()->applyEmployment($q, $request, $permission, 'e.id');
        /** @var list<string> $ids */
        $ids = $q->orderBy('e.employee_code')->pluck('e.id')->map(fn ($id) => (string) $id)->values()->all();
        if (! empty($data['employment_ids']) && count($ids) !== count(array_unique((array) $data['employment_ids']))) {
            // Alguna relación no existe o está fuera del alcance: no se revela cuál.
            abort(404);
        }

        return $ids;
    }

    /**
     * @return array{0: string, 1: string}
     */
    protected function range(Request $request, string $fromKey = 'from', string $toKey = 'to'): array
    {
        $from = $request->input($fromKey);
        $to = $request->input($toKey);
        foreach ([$fromKey => $from, $toKey => $to] as $value) {
            if (! is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1 || strtotime($value) === false) {
                throw new InvalidFilterException((string) trans('errors.invalid_filter'), [$fromKey, $toKey]);
            }
        }
        /** @var string $from */
        /** @var string $to */
        if ($to < $from || count(ShiftPlanner::dates($from, $to)) > ShiftPlanner::MAX_RANGE_DAYS) {
            if ($request->isMethod('GET')) {
                throw new InvalidFilterException((string) trans('scheduling.range_too_long', ['days' => ShiftPlanner::MAX_RANGE_DAYS]), [$fromKey, $toKey]);
            }
            throw new AyniException('validation_failed', 422, (string) trans('scheduling.range_too_long', ['days' => ShiftPlanner::MAX_RANGE_DAYS]),
                [['field' => $toKey, 'rule' => 'range', 'message' => (string) trans('scheduling.range_too_long', ['days' => ShiftPlanner::MAX_RANGE_DAYS])]]);
        }

        return [$from, $to];
    }

    protected function asOf(Request $request, string $key = 'as_of'): string
    {
        $asOf = $request->query($key);
        if ($asOf === null) {
            return LocalDate::string();
        }
        if (! is_string($asOf) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $asOf) !== 1 || strtotime($asOf) === false) {
            throw new InvalidFilterException((string) trans('errors.invalid_filter'), [$key]);
        }

        return $asOf;
    }

    /**
     * @template T of Model
     *
     * @param  class-string<T>  $class
     * @return T
     */
    protected function findOr404(string $class, string $id): Model
    {
        abort_unless(preg_match('/^[0-9a-f-]{36}$/i', $id) === 1, 404);
        $model = $class::query()->whereKey($id)->first();
        abort_unless($model instanceof $class, 404);

        return $model;
    }
}
