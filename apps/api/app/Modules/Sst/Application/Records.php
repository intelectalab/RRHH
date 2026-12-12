<?php

namespace App\Modules\Sst\Application;

use App\Shared\Audit\AuditLogger;
use App\Shared\Tenancy\TenancyScope;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * SST-8 · Registros obligatorios del sistema de gestión (RM 050-2013-TR y su versión simplificada para MYPE), armados
 * con los datos operativos del módulo sin doble digitación.
 *
 * - Cada registro se exporta por periodo en CSV (completo o simplificado).
 * - RN-SST-01 · Su plazo de conservación es un parámetro legal con vigencia; mientras rige, el dato no se elimina.
 * - Monitoreo de agentes, auditorías y equipos de seguridad se registran aquí para alimentar sus registros.
 */
final class Records
{
    /** Registro => [parámetro de conservación, columnas completas, columnas del formato simplificado]. */
    public const REGISTRIES = [
        'accidents' => ['sst_conservacion_accidentes_anios'],
        'occupational_diseases' => ['sst_conservacion_enfermedades_anios'],
        'dangerous_incidents' => ['sst_conservacion_accidentes_anios'],
        'medical_exams' => ['sst_conservacion_enfermedades_anios'],
        'monitorings' => ['sst_conservacion_otros_anios'],
        'inspections' => ['sst_conservacion_otros_anios'],
        'statistics' => ['sst_conservacion_otros_anios'],
        'safety_equipment' => ['sst_conservacion_otros_anios'],
        'trainings_drills' => ['sst_conservacion_otros_anios'],
        'audits' => ['sst_conservacion_otros_anios'],
    ];

    public function __construct(private readonly SstSupport $support, private readonly AuditLogger $audit, private readonly Dashboard $dashboard) {}

    /**
     * @return list<array<string, mixed>>
     */
    public function catalog(): array
    {
        $out = [];
        foreach (self::REGISTRIES as $code => [$param]) {
            $p = $this->support->legal($param);
            $out[] = ['code' => $code, 'name' => (string) trans('sst.records.names.'.$code), 'retention_parameter' => $param,
                'retention_years' => $p === null || ! is_numeric($p['value']) ? null : (int) $p['value'], 'pending_validation' => $p === null ? true : (bool) $p['pending_validation'],
                'legal_source' => $p['legal_source'] ?? null];
        }

        return $out;
    }

    /**
     * Filas del registro para el periodo (y la empresa, si se indica).
     *
     * @param  array<string, mixed>  $filters
     * @return array{columns: list<string>, rows: list<list<string|int|null>>}
     */
    public function rows(string $code, array $filters): array
    {
        if (! isset(self::REGISTRIES[$code])) {
            throw SstSupport::notFound();
        }
        $from = (string) SstSupport::date($filters['from'] ?? null, 'from', true);
        $to = (string) SstSupport::date($filters['to'] ?? null, 'to', true);
        if ($to < $from) {
            throw SstSupport::invalid('to', (string) trans('sst.records.range'));
        }
        $entity = isset($filters['legal_entity_id']) ? SstSupport::ref('legal_entities', $filters['legal_entity_id'], 'legal_entity_id') : null;
        $simple = ($filters['format'] ?? 'full') === 'simplified';
        $toEnd = CarbonImmutable::parse($to)->addDay()->toDateString();

        return match ($code) {
            'accidents', 'occupational_diseases', 'dangerous_incidents' => $this->incidents($code, $from, $toEnd, $entity, $simple),
            'medical_exams' => $this->exams($from, $to, $entity, $simple),
            'monitorings' => $this->simple('agent_monitorings', 'measured_on', ['measured_on', 'agent_kind', 'agent', 'result', 'limit_reference', 'exceeds_limit'], $from, $to, $entity),
            'inspections' => $this->inspections($from, $to, $entity, $simple),
            'statistics' => $this->statistics($from, $to, $entity),
            'safety_equipment' => $this->equipment($entity),
            'trainings_drills' => $this->trainings($from, $to, $entity),
            'audits' => $this->simple('sst_audits', 'audited_on', ['audited_on', 'kind', 'auditor', 'audit_scope', 'findings_summary'], $from, $to, $entity),
        };
    }

    /**
     * CSV del registro (separador coma, UTF-8 con BOM para hojas de cálculo).
     *
     * @param  array<string, mixed>  $filters
     */
    public function csv(string $code, array $filters, string $userId): string
    {
        $data = $this->rows($code, $filters);
        $fh = fopen('php://temp', 'r+');
        if ($fh === false) {
            throw new \RuntimeException('csv');
        }
        fwrite($fh, "\xEF\xBB\xBF");
        fputcsv($fh, array_map(fn (string $c): string => (string) trans('sst.records.columns.'.$c), $data['columns']), ',', '"', '\\');
        foreach ($data['rows'] as $r) {
            fputcsv($fh, array_map(fn ($v) => $v === null ? '' : (string) $v, $r), ',', '"', '\\');
        }
        rewind($fh);
        $out = (string) stream_get_contents($fh);
        fclose($fh);
        $this->audit->record('sst_record.exported', 'sst_record', null, null, ['code' => $code, 'from' => $filters['from'] ?? null, 'to' => $filters['to'] ?? null,
            'format' => $filters['format'] ?? 'full', 'rows' => count($data['rows'])]);

        return $out;
    }

    // ---- Monitoreo, auditorías y equipos de seguridad (fuentes de sus registros)

    /**
     * @param  array<string, mixed>  $filters
     * @return list<array<string, mixed>>
     */
    public function listOf(string $table, array $filters): array
    {
        $q = DB::table($table)->whereNull('deleted_at');
        foreach (['legal_entity_id', 'site_id', 'kind', 'status'] as $f) {
            if (isset($filters[$f]) && in_array($f, $this->columns($table), true)) {
                $q->where($f, $filters[$f]);
            }
        }

        return array_values($q->orderByDesc('created_at')->limit(500)->get()->map(fn (\stdClass $r): array => $this->presentRow($r))->all());
    }

    /**
     * @param  array<string, mixed>  $in
     * @return array<string, mixed>
     */
    public function createMonitoring(array $in): array
    {
        return $this->insert('agent_monitorings', [
            'legal_entity_id' => SstSupport::ref('legal_entities', $in['legal_entity_id'] ?? null, 'legal_entity_id', true),
            'site_id' => SstSupport::ref('sites', $in['site_id'] ?? null, 'site_id'),
            'agent_kind' => SstSupport::enum($in, 'agent_kind', ['physical', 'chemical', 'biological', 'psychosocial', 'ergonomic'], true),
            'agent' => SstSupport::text($in, 'agent', true, 300), 'measured_on' => SstSupport::date($in['measured_on'] ?? null, 'measured_on', true),
            'result' => SstSupport::text($in, 'result', false, 1000), 'limit_reference' => SstSupport::text($in, 'limit_reference', false, 300),
            'exceeds_limit' => isset($in['exceeds_limit']) ? $in['exceeds_limit'] === true : null,
        ], 'agent_monitoring');
    }

    /**
     * @param  array<string, mixed>  $in
     * @return array<string, mixed>
     */
    public function createAudit(array $in): array
    {
        return $this->insert('sst_audits', [
            'legal_entity_id' => SstSupport::ref('legal_entities', $in['legal_entity_id'] ?? null, 'legal_entity_id', true),
            'audited_on' => SstSupport::date($in['audited_on'] ?? null, 'audited_on', true), 'auditor' => SstSupport::text($in, 'auditor', false, 300),
            'kind' => SstSupport::enum($in, 'kind', ['internal', 'external'], true), 'audit_scope' => SstSupport::text($in, 'audit_scope', false, 2000),
            'findings_summary' => SstSupport::text($in, 'findings_summary'),
        ], 'sst_audit');
    }

    /**
     * @param  array<string, mixed>  $in
     * @return array<string, mixed>
     */
    public function createEquipment(array $in): array
    {
        $kinds = ['extinguisher', 'first_aid_kit', 'alarm', 'emergency_light', 'eyewash', 'defibrillator', 'other'];

        return $this->insert('safety_equipment', [
            'site_id' => SstSupport::ref('sites', $in['site_id'] ?? null, 'site_id', true), 'kind' => SstSupport::enum($in, 'kind', $kinds, true),
            'code' => SstSupport::text($in, 'code', true, 100), 'position_text' => SstSupport::text($in, 'position_text', false, 300),
            'last_inspected_on' => SstSupport::date($in['last_inspected_on'] ?? null, 'last_inspected_on'),
            'next_inspection_on' => SstSupport::date($in['next_inspection_on'] ?? null, 'next_inspection_on'), 'expires_on' => SstSupport::date($in['expires_on'] ?? null, 'expires_on'),
            'status' => SstSupport::enum($in, 'status', ['operational', 'needs_service', 'out_of_service'], false, 'operational'),
        ], 'safety_equipment');
    }

    // ---- Armado de cada registro

    /**
     * @return array{columns: list<string>, rows: list<list<mixed>>}
     */
    private function incidents(string $code, string $from, string $toEnd, ?string $entity, bool $simple): array
    {
        $kinds = ['accidents' => ['work_accident'], 'occupational_diseases' => ['occupational_disease'], 'dangerous_incidents' => ['dangerous_incident', 'incident']][$code];
        $q = DB::table('sst_incidents')->whereNull('deleted_at')->whereIn('kind', $kinds)->where('status', '!=', 'dismissed')
            ->where('occurred_at', '>=', $from)->where('occurred_at', '<', $toEnd)->when($entity !== null, fn ($w) => $w->where('legal_entity_id', $entity));
        $columns = $simple ? ['number', 'occurred_at', 'kind', 'severity', 'lost_days', 'description', 'status']
            : ['number', 'occurred_at', 'kind', 'severity', 'site', 'location', 'affected_count', 'lost_days', 'description', 'root_causes', 'corrective_actions', 'reported_to_authority_at', 'status'];
        $rows = [];
        foreach ($q->orderBy('occurred_at')->get() as $i) {
            $full = ['number' => $i->number, 'occurred_at' => CarbonImmutable::parse((string) $i->occurred_at)->toIso8601String(), 'kind' => trans('sst.kinds.'.$i->kind),
                'severity' => $i->severity === null ? null : trans('sst.severities.'.$i->severity), 'site' => $i->site_id === null ? null : DB::table('sites')->where('id', $i->site_id)->value('name'),
                'location' => $i->location, 'affected_count' => $i->affected_count, 'lost_days' => $i->lost_days, 'description' => $i->description,
                'root_causes' => DB::table('sst_investigations')->where('sst_incident_id', $i->id)->orderByDesc('created_at')->value('root_causes'),
                'corrective_actions' => DB::table('corrective_actions')->where('source_type', 'sst_incident')->where('source_id', $i->id)->count(),
                'reported_to_authority_at' => $i->reported_to_authority_at, 'status' => trans('sst.statuses.'.$i->status)];
            $rows[] = array_map(fn (string $c) => $full[$c], $columns);
        }

        return ['columns' => $columns, 'rows' => $rows];
    }

    /**
     * Registro de exámenes: sin datos clínicos (solo aptitud), RN-SST-04.
     *
     * @return array{columns: list<string>, rows: list<list<mixed>>}
     */
    private function exams(string $from, string $to, ?string $entity, bool $simple): array
    {
        $q = DB::table('occupational_exams as x')->join('employments as e', 'e.id', '=', 'x.employment_id')->whereNull('x.deleted_at')->where('x.status', 'done')
            ->whereBetween('x.exam_on', [$from, $to])->when($entity !== null, fn ($w) => $w->where('e.legal_entity_id', $entity));
        $columns = $simple ? ['worker', 'kind', 'exam_on', 'aptitude'] : ['worker', 'kind', 'exam_on', 'provider', 'aptitude', 'next_exam_on'];
        $rows = [];
        foreach ($q->orderBy('x.exam_on')->get(['x.*']) as $x) {
            $full = ['worker' => SstSupport::personName((string) $x->employment_id), 'kind' => trans('sst.exams.kinds.'.$x->kind), 'exam_on' => substr((string) $x->exam_on, 0, 10),
                'provider' => $x->provider, 'aptitude' => $x->aptitude === null ? null : trans('sst.exams.aptitudes.'.$x->aptitude),
                'next_exam_on' => $x->next_exam_on === null ? null : substr((string) $x->next_exam_on, 0, 10)];
            $rows[] = array_map(fn (string $c) => $full[$c], $columns);
        }

        return ['columns' => $columns, 'rows' => $rows];
    }

    /**
     * @return array{columns: list<string>, rows: list<list<mixed>>}
     */
    private function inspections(string $from, string $to, ?string $entity, bool $simple): array
    {
        $q = DB::table('sst_inspections')->whereNull('deleted_at')->where('status', 'done')->whereBetween('inspected_on', [$from, $to])
            ->when($entity !== null, fn ($w) => $w->where('legal_entity_id', $entity));
        $columns = $simple ? ['inspected_on', 'kind', 'area', 'findings'] : ['inspected_on', 'kind', 'site', 'area', 'inspector', 'findings', 'corrective_actions', 'result_summary'];
        $rows = [];
        foreach ($q->orderBy('inspected_on')->get() as $i) {
            $full = ['inspected_on' => substr((string) $i->inspected_on, 0, 10), 'kind' => trans('sst.inspections.kinds.'.$i->kind),
                'site' => $i->site_id === null ? null : DB::table('sites')->where('id', $i->site_id)->value('name'), 'area' => $i->area,
                'inspector' => SstSupport::userName($i->inspector_user_id === null ? null : (string) $i->inspector_user_id),
                'findings' => DB::table('sst_inspection_findings')->where('sst_inspection_id', $i->id)->count(),
                'corrective_actions' => DB::table('sst_inspection_findings')->where('sst_inspection_id', $i->id)->whereNotNull('corrective_action_id')->count(),
                'result_summary' => $i->result_summary];
            $rows[] = array_map(fn (string $c) => $full[$c], $columns);
        }

        return ['columns' => $columns, 'rows' => $rows];
    }

    /**
     * Registro de estadísticas: un renglón por mes con los índices del tablero.
     *
     * @return array{columns: list<string>, rows: list<list<mixed>>}
     */
    private function statistics(string $from, string $to, ?string $entity): array
    {
        $columns = ['month', 'accidents', 'disabling_accidents', 'lost_days', 'hours_worked', 'frequency_index', 'severity_index', 'accident_index'];
        $rows = [];
        for ($m = CarbonImmutable::parse($from)->startOfMonth(); $m->toDateString() <= $to; $m = $m->addMonth()) {
            $s = $this->dashboard->indices(['legal_entity_id' => $entity, 'from' => max($from, $m->toDateString()), 'to' => min($to, $m->endOfMonth()->toDateString())]);
            $rows[] = [$m->format('Y-m'), $s['accidents'], $s['disabling_accidents'], $s['lost_days'], $s['hours_worked'], $s['frequency_index'], $s['severity_index'], $s['accident_index']];
        }

        return ['columns' => $columns, 'rows' => $rows];
    }

    /**
     * @return array{columns: list<string>, rows: list<list<mixed>>}
     */
    private function equipment(?string $entity): array
    {
        $q = DB::table('safety_equipment as s')->join('sites as t', 't.id', '=', 's.site_id')->whereNull('s.deleted_at')
            ->when($entity !== null, fn ($w) => $w->where('t.legal_entity_id', $entity));
        $columns = ['site', 'kind', 'code', 'position', 'last_inspected_on', 'next_inspection_on', 'expires_on', 'status'];
        $rows = [];
        foreach ($q->orderBy('t.name')->orderBy('s.code')->get(['s.*', 't.name as site_name']) as $s) {
            $rows[] = [$s->site_name, $s->kind, $s->code, $s->position_text, $s->last_inspected_on, $s->next_inspection_on, $s->expires_on, $s->status];
        }

        return ['columns' => $columns, 'rows' => $rows];
    }

    /**
     * @return array{columns: list<string>, rows: list<list<mixed>>}
     */
    private function trainings(string $from, string $to, ?string $entity): array
    {
        $columns = ['date', 'type', 'topic', 'hours', 'trainer', 'participants'];
        $rows = [];
        $t = DB::table('sst_trainings')->whereNull('deleted_at')->where('status', 'held')->whereBetween('held_on', [$from, $to])
            ->when($entity !== null, fn ($w) => $w->where('legal_entity_id', $entity))->orderBy('held_on')->get();
        foreach ($t as $r) {
            $rows[] = [substr((string) $r->held_on, 0, 10), trans('sst.trainings.kinds.'.$r->kind), $r->topic, $r->hours, $r->trainer,
                DB::table('sst_training_attendees')->where('sst_training_id', $r->id)->where('attended', true)->count()];
        }
        $d = DB::table('sst_drills')->whereNull('deleted_at')->whereBetween('held_on', [$from, $to])->when($entity !== null, fn ($w) => $w->where('legal_entity_id', $entity))->orderBy('held_on')->get();
        foreach ($d as $r) {
            $rows[] = [substr((string) $r->held_on, 0, 10), trans('sst.drills.kinds.'.$r->kind), $r->evaluation, null, null, $r->participants_count];
        }
        usort($rows, fn ($a, $b) => strcmp((string) $a[0], (string) $b[0]));

        return ['columns' => $columns, 'rows' => $rows];
    }

    /**
     * @param  list<string>  $columns
     * @return array{columns: list<string>, rows: list<list<mixed>>}
     */
    private function simple(string $table, string $dateColumn, array $columns, string $from, string $to, ?string $entity): array
    {
        $rows = DB::table($table)->whereNull('deleted_at')->whereBetween($dateColumn, [$from, $to])->when($entity !== null, fn ($w) => $w->where('legal_entity_id', $entity))
            ->orderBy($dateColumn)->get()->map(fn (\stdClass $r): array => array_map(fn (string $c) => $r->{$c}, $columns))->all();

        return ['columns' => $columns, 'rows' => array_values($rows)];
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function insert(string $table, array $row, string $entity): array
    {
        return DB::transaction(function () use ($table, $row, $entity): array {
            $id = (string) DB::table($table)->insertGetId(['tenant_id' => TenancyScope::requireTenant()] + $row);
            $this->audit->record($entity.'.created', $entity, $id, null, $row);

            return $this->presentRow(DB::table($table)->where('id', $id)->firstOrFail());
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function presentRow(\stdClass $r): array
    {
        $out = [];
        foreach ((array) $r as $k => $v) {
            if (in_array($k, ['tenant_id', 'deleted_at', 'lock_version'], true)) {
                continue;
            }
            $out[$k] = $v;
        }

        return $out;
    }

    /**
     * @return list<string>
     */
    private function columns(string $table): array
    {
        return array_map(fn ($c) => (string) $c, DB::getSchemaBuilder()->getColumnListing($table));
    }
}
