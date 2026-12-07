<?php

namespace App\Modules\Attendance\Application;

use App\Shared\Exceptions\AyniException;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * BHO-5 · Reporte de sobretiempo por unidad, empresa o sede en un rango: horas pagadas (aprobadas con destino pago),
 * compensadas (acreditadas en la bolsa), pendientes de decisión y rechazadas, más lo que la bolsa usó en descansos,
 * pagó al vencer y el saldo de quienes están en el grupo. La unidad y la sede son las de la asignación vigente al
 * final del rango.
 */
final class OvertimeReport
{
    public const GROUPS = ['org_unit', 'legal_entity', 'site'];

    public const MAX_DAYS = 366;

    /**
     * @param  Builder  $employments  relaciones laborales ya limitadas al alcance de quien consulta (employments.id)
     * @return list<array{group_id: string|null, group_name: string|null, people: int, paid_minutes: int, banked_minutes: int, pending_minutes: int, rejected_minutes: int, bank_used_minutes: int, bank_expired_paid_minutes: int, bank_balance_minutes: int}>
     */
    public function build(Builder $employments, string $from, string $to, string $groupBy): array
    {
        if (! in_array($groupBy, self::GROUPS, true)) {
            throw new AyniException('validation_failed', 422, (string) trans('attendance.report.group_by_invalid'));
        }
        if ($to < $from || CarbonImmutable::parse($from)->diffInDays(CarbonImmutable::parse($to)) > self::MAX_DAYS) {
            throw new AyniException('validation_failed', 422, (string) trans('attendance.report.range_too_long', ['days' => self::MAX_DAYS]));
        }
        $ids = $employments->pluck('employments.id')->map(fn ($id): string => (string) $id)->values()->all();
        if ($ids === []) {
            return [];
        }
        $groups = $this->groups($ids, $to, $groupBy);

        /** Minutos por relación laboral y campo. */
        $acc = [];
        foreach (DB::table('overtime_records')->whereIn('employment_id', $ids)->whereBetween('work_date', [$from, $to])
            ->groupBy('employment_id', 'status', 'compensation')->selectRaw('employment_id, status, compensation, sum(minutes) as minutes')->get() as $r) {
            $field = match ((string) $r->status) {
                'approved', 'paid', 'banked' => $r->compensation === 'time_bank' ? 'banked_minutes' : 'paid_minutes',
                'rejected' => 'rejected_minutes',
                default => 'pending_minutes',
            };
            $acc[(string) $r->employment_id][$field] = ($acc[(string) $r->employment_id][$field] ?? 0) + (int) $r->minutes;
        }
        foreach (DB::table('time_bank_entries')->whereIn('employment_id', $ids)->whereBetween('effective_on', [$from, $to])
            ->whereIn('entry_type', ['debit', 'payout'])->groupBy('employment_id', 'entry_type')
            ->selectRaw('employment_id, entry_type, sum(minutes) as minutes')->get() as $r) {
            $field = $r->entry_type === 'debit' ? 'bank_used_minutes' : 'bank_expired_paid_minutes';
            $acc[(string) $r->employment_id][$field] = ($acc[(string) $r->employment_id][$field] ?? 0) + abs((int) $r->minutes);
        }
        // Las devoluciones de descansos cancelados restan lo usado.
        foreach (DB::table('time_bank_entries')->whereIn('employment_id', $ids)->whereBetween('effective_on', [$from, $to])
            ->where('entry_type', 'reversal')->whereNotNull('absence_request_id')->groupBy('employment_id')
            ->selectRaw('employment_id, sum(minutes) as minutes')->get() as $r) {
            $acc[(string) $r->employment_id]['bank_used_minutes'] = ($acc[(string) $r->employment_id]['bank_used_minutes'] ?? 0) - abs((int) $r->minutes);
        }
        foreach (DB::table('time_bank_entries')->whereIn('employment_id', $ids)->where('effective_on', '<=', $to)
            ->groupBy('employment_id')->selectRaw('employment_id, sum(minutes) as minutes')->get() as $r) {
            if ((int) $r->minutes !== 0) {
                $acc[(string) $r->employment_id]['bank_balance_minutes'] = (int) $r->minutes;
            }
        }

        $fields = ['paid_minutes', 'banked_minutes', 'pending_minutes', 'rejected_minutes', 'bank_used_minutes', 'bank_expired_paid_minutes', 'bank_balance_minutes'];
        $out = [];
        foreach ($acc as $employmentId => $values) {
            $g = $groups[$employmentId] ?? ['id' => null, 'name' => null];
            $key = mb_strtolower((string) $g['name']).'|'.($g['id'] ?? '—');
            if (! isset($out[$key])) {
                $out[$key] = ['group_id' => $g['id'], 'group_name' => $g['name'], 'people' => 0] + array_fill_keys($fields, 0);
            }
            $out[$key]['people']++;
            foreach ($values as $field => $minutes) {
                $out[$key][$field] += $minutes;
            }
        }
        ksort($out, SORT_STRING);

        return array_values($out);
    }

    /**
     * @param  array<int, string>  $ids
     * @return array<string, array{id: string|null, name: string|null}>
     */
    private function groups(array $ids, string $asOf, string $groupBy): array
    {
        if ($groupBy === 'legal_entity') {
            return DB::table('employments as e')->leftJoin('legal_entities as l', 'l.id', '=', 'e.legal_entity_id')->whereIn('e.id', $ids)
                ->get(['e.id', 'l.id as gid', 'l.legal_name as gname'])
                ->mapWithKeys(fn ($r): array => [(string) $r->id => ['id' => $r->gid === null ? null : (string) $r->gid, 'name' => $r->gname]])->all();
        }
        $table = $groupBy === 'site' ? 'sites' : 'org_units';
        $column = $groupBy === 'site' ? 'site_id' : 'org_unit_id';
        $q = DB::table('employment_assignments as a')->leftJoin($table.' as g', 'g.id', '=', 'a.'.$column)->whereIn('a.employment_id', $ids)
            ->whereNull('a.deleted_at')
            ->where(fn ($w) => $w->whereNull('a.valid_from')->orWhere('a.valid_from', '<=', $asOf))
            ->where(fn ($w) => $w->whereNull('a.valid_to')->orWhere('a.valid_to', '>=', $asOf));

        return $q->get(['a.employment_id', 'g.id as gid', 'g.name as gname'])
            ->mapWithKeys(fn ($r): array => [(string) $r->employment_id => ['id' => $r->gid === null ? null : (string) $r->gid, 'name' => $r->gname]])->all();
    }
}
