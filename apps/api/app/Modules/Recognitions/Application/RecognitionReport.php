<?php

namespace App\Modules\Recognitions\Application;

use App\Shared\Time\LocalDate;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * REC-4 · Reportes de reconocimiento: por valor, por unidad (incluidas las unidades sin reconocimientos en el periodo),
 * quiénes reconocen y quiénes son reconocidos. Se filtra por empresa y sede; lo ocultado por moderación no cuenta.
 */
final class RecognitionReport
{
    public function __construct(private readonly RecognitionsAccess $access) {}

    /**
     * @param  array<string, string>  $filters
     * @return array<string, mixed>
     */
    public function build(array $filters): array
    {
        $from = $this->date($filters['from'] ?? null, 'from') ?? LocalDate::today()->startOfMonth()->toDateString();
        $to = $this->date($filters['to'] ?? null, 'to') ?? LocalDate::string();
        if ($to < $from) {
            throw RecognitionsAccess::invalid('to', (string) trans('recognitions.report.range_invalid'));
        }
        $entity = $this->uuid($filters['legal_entity_id'] ?? null, 'legal_entity_id');
        $site = $this->uuid($filters['site_id'] ?? null, 'site_id');

        // El día de un reconocimiento es el de la organización, no el de UTC (regla 12).
        $tz = LocalDate::timezone();
        // Una fila por receptor de un reconocimiento del periodo, con la empresa y la sede vigentes a esa fecha.
        $received = fn (): Builder => DB::table('recognition_recipients as rr')
            ->join('recognitions as r', 'r.id', '=', 'rr.recognition_id')
            ->join('employments as e', 'e.id', '=', 'rr.employment_id')
            ->whereNull('r.deleted_at')->whereNull('r.hidden_at')
            ->whereRaw('(r.created_at AT TIME ZONE ?)::date BETWEEN ?::date AND ?::date', [$tz, $from, $to])
            ->when($entity !== null, fn (Builder $q) => $q->where('e.legal_entity_id', $entity))
            ->when($site !== null, fn (Builder $q) => $q->whereExists(fn (Builder $s) => $s->from('employment_assignments as a')
                ->whereColumn('a.employment_id', 'rr.employment_id')->whereNull('a.deleted_at')->where('a.site_id', $site)
                ->whereRaw('a.valid_from <= (r.created_at AT TIME ZONE ?)::date', [$tz])->whereRaw('(a.valid_to IS NULL OR a.valid_to >= (r.created_at AT TIME ZONE ?)::date)', [$tz])));

        $values = DB::table('company_values')->whereNull('deleted_at')->orderBy('sort_order')->orderBy('name')->get(['id', 'name', 'status']);
        $byValueCounts = $received()->selectRaw('r.company_value_id, count(DISTINCT r.id) as total')->groupBy('r.company_value_id')->pluck('total', 'company_value_id');
        $byValue = [];
        foreach ($values as $v) {
            $n = (int) ($byValueCounts[(string) $v->id] ?? 0);
            if ($n > 0 || (string) $v->status === 'active') {
                $byValue[] = ['company_value_id' => (string) $v->id, 'name' => (string) $v->name, 'recognitions' => $n];
            }
        }

        $units = DB::table('org_units')->whereNull('deleted_at')->where('status', 'active')
            ->when($entity !== null, fn (Builder $q) => $q->where(fn (Builder $w) => $w->whereNull('legal_entity_id')->orWhere('legal_entity_id', $entity)))
            ->orderBy('name')->get(['id', 'code', 'name']);
        $byUnitCounts = $received()->selectRaw('rr.org_unit_id, count(*) as total')->groupBy('rr.org_unit_id')->pluck('total', 'org_unit_id');
        $byUnit = [];
        foreach ($units as $u) {
            $n = (int) ($byUnitCounts[(string) $u->id] ?? 0);
            $byUnit[] = ['org_unit_id' => (string) $u->id, 'code' => (string) $u->code, 'name' => (string) $u->name, 'recognitions_received' => $n, 'without_recognitions' => $n === 0];
        }

        $receivers = $received()->selectRaw('rr.employment_id, count(*) as total')->groupBy('rr.employment_id')->orderByDesc('total')->limit(20)->get();
        $givers = $received()->selectRaw('r.giver_user_id, count(DISTINCT r.id) as total')->groupBy('r.giver_user_id')->orderByDesc('total')->limit(20)->get();
        $totals = $received()->selectRaw('count(DISTINCT r.id) as recognitions, count(DISTINCT rr.employment_id) as recipients, count(DISTINCT r.giver_user_id) as givers')->first();

        return [
            'from' => $from, 'to' => $to, 'legal_entity_id' => $entity, 'site_id' => $site,
            'totals' => [
                'recognitions' => (int) ($totals->recognitions ?? 0), 'recipients' => (int) ($totals->recipients ?? 0), 'givers' => (int) ($totals->givers ?? 0),
                'units_without_recognitions' => count(array_filter($byUnit, fn (array $u): bool => $u['without_recognitions'])),
            ],
            'by_value' => $byValue,
            'by_unit' => $byUnit,
            'top_receivers' => array_values($receivers->map(fn (\stdClass $x): array => ['employment_id' => (string) $x->employment_id,
                'name' => $this->access->personName((string) $x->employment_id), 'recognitions' => (int) $x->total])->all()),
            'top_givers' => array_values($givers->map(fn (\stdClass $x): array => ['user_id' => (string) $x->giver_user_id,
                'name' => DB::table('users')->where('id', $x->giver_user_id)->value('display_name'), 'recognitions' => (int) $x->total])->all()),
        ];
    }

    private function date(?string $v, string $field): ?string
    {
        if ($v === null) {
            return null;
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) !== 1 || ! checkdate((int) substr($v, 5, 2), (int) substr($v, 8, 2), (int) substr($v, 0, 4))) {
            throw RecognitionsAccess::invalid($field, (string) trans('recognitions.report.date_invalid'));
        }

        return $v;
    }

    private function uuid(?string $v, string $field): ?string
    {
        if ($v === null) {
            return null;
        }
        if (preg_match('/^[0-9a-f-]{36}$/i', $v) !== 1) {
            throw RecognitionsAccess::invalid($field, (string) trans('recognitions.report.filter_invalid'));
        }

        return $v;
    }
}
