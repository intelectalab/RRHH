<?php

namespace App\Modules\Sst\Application;

use App\Modules\Sst\Domain\IncidentStateMachine as M;
use App\Shared\Audit\AuditLogger;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\OutboxService;
use App\Shared\Tenancy\TenancyScope;
use App\Shared\Time\LocalDate;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * SST-1 · Accidentes de trabajo, incidentes peligrosos, incidentes y enfermedades ocupacionales con los datos de los
 * formatos referenciales de la RM 050-2013-TR (empresa, sede, lugar, fecha y hora, descripción, personas afectadas,
 * parte del cuerpo, días de descanso, gravedad), su investigación con responsable, causas y medidas (ME-35).
 *
 * - Cualquiera lo reporta, también desde el celular sin conexión (client_id idempotente) y con fotos; el reporte de
 *   un acto o condición insegura puede ser anónimo (RN-SST-12).
 * - RN-SST-01 · Plazo de conservación por tipo desde los parámetros legales con vigencia.
 * - RN-SST-03 · Accidente mortal o incidente peligroso: plazo de notificación a la autoridad (parámetro) con tarea.
 * - RN-SST-02 · Para cerrar: investigación, causas y medidas verificadas o descartadas.
 * - La descripción de la lesión es dato de salud: cifrada y solo con sst.medical_exams.view (reglas 6 y 7).
 */
final class Incidents
{
    public const KINDS = ['work_accident', 'dangerous_incident', 'incident', 'occupational_disease'];

    public const SEVERITIES = ['none', 'minor', 'disabling', 'fatal'];

    private M $machine;

    public function __construct(
        private readonly SstSupport $support,
        private readonly AuditLogger $audit,
        private readonly OutboxService $outbox,
        private readonly CorrectiveActions $actions,
    ) {
        $this->machine = new M;
    }

    /**
     * @param  array<string, string>  $filters
     * @return list<array<string, mixed>>
     */
    public function list(array $filters, bool $health): array
    {
        $q = DB::table('sst_incidents')->whereNull('deleted_at');
        foreach (['kind', 'status', 'site_id', 'legal_entity_id', 'severity'] as $f) {
            if (isset($filters[$f])) {
                $q->where($f, $filters[$f]);
            }
        }
        if (isset($filters['from'])) {
            $q->where('occurred_at', '>=', $filters['from']);
        }
        if (isset($filters['to'])) {
            $q->where('occurred_at', '<', CarbonImmutable::parse($filters['to'])->addDay()->toDateString());
        }
        if (isset($filters['q'])) {
            $q->where(fn ($w) => $w->where('number', 'ilike', '%'.$filters['q'].'%')->orWhere('description', 'ilike', '%'.$filters['q'].'%'));
        }

        return array_values($q->orderByDesc('occurred_at')->limit(500)->get()->map(fn (\stdClass $i): array => $this->present($i, $health, false))->all());
    }

    /**
     * @return array<string, mixed>
     */
    public function show(string $id, bool $health): array
    {
        return $this->present($this->find($id), $health, true);
    }

    /**
     * @param  array<string, mixed>  $in
     * @return array<string, mixed>
     */
    public function report(array $in, ?string $userId): array
    {
        $clientId = $in['client_id'] ?? null;
        if ($clientId !== null && $clientId !== '') {
            if (! SstSupport::isUuid($clientId)) {
                throw SstSupport::invalid('client_id', (string) trans('sst.validation.uuid', ['field' => 'client_id']));
            }
            // Reporte sin conexión reenviado: devuelve el mismo incidente (regla 9).
            $existing = DB::table('sst_incidents')->where('client_id', $clientId)->whereNull('deleted_at')->value('id');
            if ($existing !== null) {
                return ['created' => false] + $this->show((string) $existing, false);
            }
        }
        $kind = (string) SstSupport::enum($in, 'kind', self::KINDS, true);
        $occurred = (string) SstSupport::dateTime($in['occurred_at'] ?? null, 'occurred_at', true);
        if (CarbonImmutable::parse($occurred)->isAfter(now()->addMinutes(5))) {
            throw SstSupport::invalid('occurred_at', (string) trans('sst.incidents.future'));
        }
        // Desde el portal, la empresa sale de la relación laboral de quien reporta.
        $own = ($in['legal_entity_id'] ?? null) === null && $userId !== null ? SstSupport::employmentOfUser($userId) : null;
        $entity = (string) SstSupport::ref('legal_entities', $in['legal_entity_id'] ?? ($own === null ? null : DB::table('employments')->where('id', $own)->value('legal_entity_id')), 'legal_entity_id', true);
        $site = SstSupport::ref('sites', $in['site_id'] ?? null, 'site_id');
        $description = (string) SstSupport::text($in, 'description', true);
        $anonymous = ($in['is_anonymous_report'] ?? false) === true;
        $people = $this->people($in['people'] ?? []);
        $row = [
            'legal_entity_id' => $entity, 'site_id' => $site, 'kind' => $kind, 'occurred_at' => $occurred, 'description' => $description,
            'severity' => SstSupport::enum($in, 'severity', self::SEVERITIES), 'location' => SstSupport::text($in, 'location', false, 500),
            'immediate_actions' => SstSupport::text($in, 'immediate_actions'), 'affected_count' => SstSupport::int($in, 'affected_count', 0, 10000),
            'lost_days' => SstSupport::int($in, 'lost_days', 0, 100000), 'is_anonymous_report' => $anonymous,
            // RN-SST-12 · El reporte anónimo no guarda quién lo hizo.
            'reported_by_user_id' => $anonymous ? null : $userId,
            'retention_until' => $this->retention($kind, substr($occurred, 0, 10)),
            'client_id' => $clientId === '' ? null : $clientId,
        ];

        return DB::transaction(function () use ($row, $people, $anonymous): array {
            $number = $this->nextNumber(substr((string) $row['occurred_at'], 0, 4));
            $id = (string) DB::table('sst_incidents')->insertGetId(['tenant_id' => TenancyScope::requireTenant(), 'number' => $number, 'status' => 'reported'] + $row);
            $this->writePeople($id, $people);
            $this->audit->record('sst_incident.reported', 'sst_incident', $id, null, ['number' => $number, 'kind' => $row['kind'], 'anonymous' => $anonymous]);
            $this->outbox->record(DomainEventTypes::SST_INCIDENT_REPORTED, 'sst_incident', $id, ['incident_id' => $id, 'kind' => $row['kind'], 'legal_entity_id' => $row['legal_entity_id']]);
            $this->support->notify('sst.incident_reported', $this->support->sstUsers(), ['number' => $number, 'kind' => (string) trans('sst.kinds.'.$row['kind'])], 'sst_incident', $id);

            return ['created' => true] + $this->show($id, false);
        });
    }

    /**
     * @param  array<string, mixed>  $in
     * @return array<string, mixed>
     */
    public function update(string $id, array $in): array
    {
        $i = $this->find($id);
        $this->machine->getNextState((string) $i->status, M::UPDATE);
        $row = [];
        foreach (['location' => 500, 'immediate_actions' => 5000, 'description' => 5000] as $f => $max) {
            if (array_key_exists($f, $in)) {
                $row[$f] = SstSupport::text($in, $f, $f === 'description', $max);
            }
        }
        foreach (['affected_count', 'lost_days'] as $f) {
            if (array_key_exists($f, $in)) {
                $row[$f] = SstSupport::int($in, $f, 0, 100000);
            }
        }
        if (array_key_exists('site_id', $in)) {
            $row['site_id'] = SstSupport::ref('sites', $in['site_id'], 'site_id');
        }
        if (array_key_exists('severity', $in)) {
            $row['severity'] = SstSupport::enum($in, 'severity', self::SEVERITIES);
        }
        $people = array_key_exists('people', $in) ? $this->people($in['people']) : null;

        return DB::transaction(function () use ($id, $i, $row, $people): array {
            if ($row !== []) {
                DB::table('sst_incidents')->where('id', $id)->update($row);
            }
            if ($people !== null) {
                DB::table('sst_incident_people')->where('sst_incident_id', $id)->delete();
                $this->writePeople($id, $people);
            }
            $this->audit->record('sst_incident.updated', 'sst_incident', $id, array_intersect_key((array) $i, $row), $row);

            return $this->show($id, false);
        });
    }

    /**
     * Clasifica tipo y gravedad; RN-SST-03 abre el plazo de notificación a la autoridad cuando corresponde.
     *
     * @param  array<string, mixed>  $in
     * @return array<string, mixed>
     */
    public function classify(string $id, array $in, string $userId): array
    {
        $i = $this->find($id);
        $to = $this->machine->getNextState((string) $i->status, M::CLASSIFY);
        $kind = (string) SstSupport::enum($in, 'kind', self::KINDS, true, (string) $i->kind);
        $severity = (string) SstSupport::enum($in, 'severity', self::SEVERITIES, true, $i->severity === null ? null : (string) $i->severity);
        $lost = array_key_exists('lost_days', $in) ? SstSupport::int($in, 'lost_days', 0, 100000) : ($i->lost_days === null ? null : (int) $i->lost_days);
        $notify = $kind === 'dangerous_incident' || $severity === 'fatal';

        return DB::transaction(function () use ($id, $i, $to, $kind, $severity, $lost, $notify, $userId): array {
            $due = null;
            $pending = false;
            if ($notify) {
                $code = $severity === 'fatal' ? 'sst_notificacion_mortal_horas' : 'sst_notificacion_incidente_peligroso_horas';
                $p = $this->support->legal($code, substr((string) $i->occurred_at, 0, 10));
                $hours = $p !== null && is_numeric($p['value']) ? (int) $p['value'] : null;
                $pending = $hours === null;
                $start = CarbonImmutable::parse((string) $i->occurred_at);
                if ($hours !== null) {
                    $due = $start->addHours($hours);
                    DB::table('compliance_deadlines')->insertOrIgnore(['tenant_id' => TenancyScope::requireTenant(), 'legal_entity_id' => $i->legal_entity_id,
                        'subject_type' => 'sst_incident', 'subject_id' => $id, 'deadline_code' => 'sst_authority_notification', 'parameter_code' => $code,
                        'parameter_value' => $hours, 'day_kind' => 'hours', 'starts_at' => $start->format('Y-m-d H:i:sP'), 'due_at' => $due->format('Y-m-d H:i:sP'),
                        'responsible_user_id' => $userId, 'status' => 'running']);
                }
                $role = DB::table('roles')->where('system_role_code', 'sst')->value('id');
                DB::table('hr_tasks')->insert(['tenant_id' => TenancyScope::requireTenant(),
                    'title' => mb_substr((string) trans('sst.incidents.authority_task', ['number' => $i->number]), 0, 200),
                    'description' => (string) trans($pending ? 'sst.incidents.authority_task_pending' : 'sst.incidents.authority_task_body', ['due' => $due?->toIso8601String() ?? '']),
                    'assignee_user_id' => $userId, 'assignee_role_id' => $role, 'created_by_user_id' => $userId, 'subject_type' => 'sst_incident', 'subject_id' => $id,
                    'due_on' => $due?->toDateString(), 'priority' => 'urgent', 'status' => 'pending']);
            }
            DB::table('sst_incidents')->where('id', $id)->update(['status' => $to, 'kind' => $kind, 'severity' => $severity, 'lost_days' => $lost,
                'classified_at' => now(), 'authority_due_at' => $due?->format('Y-m-d H:i:sP'), 'retention_until' => $this->retention($kind, substr((string) $i->occurred_at, 0, 10))]);
            $this->audit->record('sst_incident.classified', 'sst_incident', $id, ['status' => $i->status, 'kind' => $i->kind, 'severity' => $i->severity],
                ['status' => $to, 'kind' => $kind, 'severity' => $severity, 'authority_due_at' => $due?->toIso8601String(), 'authority_deadline_pending_validation' => $pending]);
            $this->outbox->record(DomainEventTypes::SST_INCIDENT_CLASSIFIED, 'sst_incident', $id, ['incident_id' => $id, 'kind' => $kind, 'severity' => $severity,
                'requires_authority_notification' => $notify]);

            return $this->show($id, false);
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function dismiss(string $id, ?string $reason): array
    {
        $i = $this->find($id);
        $to = $this->machine->getNextState((string) $i->status, M::DISMISS);
        if ($reason === null) {
            throw SstSupport::invalid('reason', (string) trans('sst.validation.reason_required'));
        }
        DB::transaction(function () use ($id, $i, $to, $reason): void {
            DB::table('sst_incidents')->where('id', $id)->update(['status' => $to, 'discard_reason' => $reason]);
            $this->audit->record('sst_incident.dismissed', 'sst_incident', $id, ['status' => $i->status], ['status' => $to], $reason);
        });

        return $this->show($id, false);
    }

    /**
     * Abre la investigación con su responsable.
     *
     * @param  array<string, mixed>  $in
     * @return array<string, mixed>
     */
    public function investigate(string $id, array $in): array
    {
        $i = $this->find($id);
        $to = $this->machine->getNextState((string) $i->status, M::INVESTIGATE);
        $lead = (string) SstSupport::userRef($in['lead_user_id'] ?? null, 'lead_user_id', true);
        DB::transaction(function () use ($id, $i, $to, $lead, $in): void {
            DB::table('sst_incidents')->where('id', $id)->update(['status' => $to, 'investigation_lead_user_id' => $lead]);
            DB::table('sst_investigations')->insert(['tenant_id' => TenancyScope::requireTenant(), 'sst_incident_id' => $id, 'lead_user_id' => $lead,
                'method' => SstSupport::text($in, 'method', false, 200), 'started_on' => LocalDate::string()]);
            $this->audit->record('sst_incident.investigation_started', 'sst_incident', $id, ['status' => $i->status], ['status' => $to, 'lead_user_id' => $lead]);
            $this->outbox->record(DomainEventTypes::SST_INVESTIGATION_STARTED, 'sst_incident', $id, ['incident_id' => $id, 'lead_user_id' => $lead]);
        });
        $this->support->notify('sst.investigation_assigned', [$lead], ['number' => (string) $i->number], 'sst_incident', $id);

        return $this->show($id, false);
    }

    /**
     * Registra causas, método y conclusiones de la investigación abierta.
     *
     * @param  array<string, mixed>  $in
     * @return array<string, mixed>
     */
    public function recordInvestigation(string $id, array $in): array
    {
        $i = $this->find($id);
        if (! in_array((string) $i->status, ['under_investigation', 'actions_in_progress'], true)) {
            throw SstSupport::conflict('invalid_transition', (string) trans('sst.incidents.no_open_investigation'));
        }
        $inv = DB::table('sst_investigations')->where('sst_incident_id', $id)->orderByDesc('created_at')->first();
        if ($inv === null) {
            throw SstSupport::conflict('invalid_transition', (string) trans('sst.incidents.no_open_investigation'));
        }
        $row = [];
        foreach (['root_causes', 'method', 'conclusions'] as $f) {
            if (array_key_exists($f, $in)) {
                $row[$f] = SstSupport::text($in, $f, false, $f === 'method' ? 200 : 10000);
            }
        }
        DB::transaction(function () use ($id, $inv, $row): void {
            DB::table('sst_investigations')->where('id', $inv->id)->update($row);
            $this->audit->record('sst_incident.investigation_updated', 'sst_incident', $id, array_intersect_key((array) $inv, $row), $row);
        });

        return $this->show($id, false);
    }

    /**
     * Define las medidas correctivas de la investigación (requiere causas).
     *
     * @param  array<string, mixed>  $in
     * @return array<string, mixed>
     */
    public function defineMeasures(string $id, array $in, string $userId): array
    {
        $i = $this->find($id);
        $to = $this->machine->getNextState((string) $i->status, M::DEFINE_MEASURES);
        $inv = DB::table('sst_investigations')->where('sst_incident_id', $id)->orderByDesc('created_at')->first();
        if ($inv === null || trim((string) $inv->root_causes) === '') {
            throw SstSupport::invalid('root_causes', (string) trans('sst.incidents.causes_required'));
        }
        $measures = $in['measures'] ?? null;
        if (! is_array($measures) || $measures === [] || ! array_is_list($measures)) {
            throw SstSupport::invalid('measures', (string) trans('sst.incidents.measures_required'));
        }

        return DB::transaction(function () use ($id, $i, $to, $measures, $userId): array {
            foreach ($measures as $n => $m) {
                if (! is_array($m)) {
                    throw SstSupport::invalid("measures.{$n}", (string) trans('sst.incidents.measures_required'));
                }
                $this->actions->create(['source_type' => 'sst_incident', 'source_id' => $id, 'legal_entity_id' => (string) $i->legal_entity_id] + $m, $userId);
            }
            DB::table('sst_incidents')->where('id', $id)->update(['status' => $to]);
            $this->audit->record('sst_incident.measures_defined', 'sst_incident', $id, ['status' => $i->status], ['status' => $to, 'measures' => count($measures)]);

            return $this->show($id, false);
        });
    }

    /**
     * RN-SST-02 · Cierra el incidente: con medidas, todas verificadas o descartadas; sin medidas, con conclusiones y
     * fundamento del cierre.
     *
     * @return array<string, mixed>
     */
    public function close(string $id, ?string $notes): array
    {
        $i = $this->find($id);
        $to = $this->machine->getNextState((string) $i->status, M::CLOSE);
        $inv = DB::table('sst_investigations')->where('sst_incident_id', $id)->orderByDesc('created_at')->first();
        if ($inv === null || trim((string) $inv->root_causes) === '' || trim((string) $inv->conclusions) === '') {
            throw SstSupport::invalid('conclusions', (string) trans('sst.incidents.investigation_incomplete'));
        }
        if ((string) $i->status === 'under_investigation' && $notes === null) {
            throw SstSupport::invalid('closing_notes', (string) trans('sst.incidents.closing_notes_required'));
        }
        $open = DB::table('corrective_actions')->where('source_type', 'sst_incident')->where('source_id', $id)
            ->whereNotIn('status', ['verified', 'cancelled'])->count();
        if ($open > 0) {
            throw SstSupport::conflict('open_corrective_actions', (string) trans('sst.incidents.open_actions', ['count' => $open]));
        }
        DB::transaction(function () use ($id, $i, $to, $inv, $notes): void {
            DB::table('sst_incidents')->where('id', $id)->update(['status' => $to, 'closing_notes' => $notes]);
            DB::table('sst_investigations')->where('id', $inv->id)->update(['closed_on' => LocalDate::string()]);
            $this->audit->record('sst_incident.closed', 'sst_incident', $id, ['status' => $i->status], ['status' => $to], $notes);
            $this->outbox->record(DomainEventTypes::SST_INCIDENT_CLOSED, 'sst_incident', $id, ['incident_id' => $id, 'kind' => (string) $i->kind]);
        });

        return $this->show($id, false);
    }

    /**
     * Registra la notificación a la autoridad (fecha y número de cargo) y cumple su plazo.
     *
     * @param  array<string, mixed>  $in
     * @return array<string, mixed>
     */
    public function registerAuthorityNotification(string $id, array $in): array
    {
        $i = $this->find($id);
        if (in_array((string) $i->status, ['dismissed'], true)) {
            throw SstSupport::conflict('invalid_transition', (string) trans('sst.incidents.dismissed'));
        }
        $at = (string) SstSupport::dateTime($in['reported_at'] ?? null, 'reported_at', true);
        $ref = SstSupport::text($in, 'authority_reference', true, 200);
        DB::transaction(function () use ($id, $i, $at, $ref): void {
            DB::table('sst_incidents')->where('id', $id)->update(['reported_to_authority_at' => $at, 'authority_reference' => $ref]);
            $d = DB::table('compliance_deadlines')->where('subject_type', 'sst_incident')->where('subject_id', $id)->where('deadline_code', 'sst_authority_notification')->first();
            if ($d !== null && (string) $d->status === 'running') {
                DB::table('compliance_deadlines')->where('id', $d->id)->update(['met_at' => $at,
                    'status' => CarbonImmutable::parse($at)->greaterThan(CarbonImmutable::parse((string) $d->due_at)) ? 'met_late' : 'met']);
            }
            DB::table('hr_tasks')->where('subject_type', 'sst_incident')->where('subject_id', $id)->whereIn('status', ['pending', 'in_progress'])
                ->update(['status' => 'done', 'completed_at' => now()]);
            $this->audit->record('sst_incident.authority_notified', 'sst_incident', $id, ['reported_to_authority_at' => $i->reported_to_authority_at],
                ['reported_to_authority_at' => $at, 'authority_reference' => $ref]);
        });

        return $this->show($id, false);
    }

    /**
     * Agrega una foto o archivo ya guardado al incidente.
     *
     * @return array<string, mixed>
     */
    public function attachFile(string $id, string $fileId, ?string $caption): array
    {
        $i = $this->find($id);
        if (in_array((string) $i->status, ['closed', 'dismissed'], true)) {
            throw SstSupport::conflict('invalid_transition', (string) trans('sst.incidents.closed'));
        }
        DB::transaction(function () use ($id, $fileId, $caption): void {
            DB::table('sst_incident_files')->insert(['tenant_id' => TenancyScope::requireTenant(), 'sst_incident_id' => $id, 'stored_file_id' => $fileId, 'caption' => $caption]);
            $this->audit->record('sst_incident.file_attached', 'sst_incident', $id, null, ['stored_file_id' => $fileId]);
        });

        return $this->show($id, false);
    }

    /**
     * SST-8 · RN-SST-01 · Un registro dentro de su plazo de conservación no se elimina.
     */
    public function delete(string $id, ?string $reason): void
    {
        $i = $this->find($id);
        if ($i->retention_until !== null && substr((string) $i->retention_until, 0, 10) >= LocalDate::string()) {
            throw SstSupport::conflict('retention_active', (string) trans('sst.records.retention_active', ['until' => substr((string) $i->retention_until, 0, 10)]));
        }
        DB::transaction(function () use ($id, $reason): void {
            DB::table('sst_incidents')->where('id', $id)->update(['deleted_at' => now()]);
            $this->audit->record('sst_incident.deleted', 'sst_incident', $id, null, null, $reason);
        });
    }

    // ---- Presentación

    /**
     * @return array<string, mixed>
     */
    public function present(\stdClass $i, bool $health, bool $detail): array
    {
        $out = [
            'id' => (string) $i->id, 'number' => (string) $i->number, 'kind' => (string) $i->kind, 'severity' => $i->severity,
            'legal_entity_id' => (string) $i->legal_entity_id, 'site_id' => $i->site_id === null ? null : (string) $i->site_id,
            'site_name' => $i->site_id === null ? null : DB::table('sites')->where('id', $i->site_id)->value('name'),
            'occurred_at' => CarbonImmutable::parse((string) $i->occurred_at)->toIso8601String(), 'location' => $i->location,
            'description' => (string) $i->description, 'immediate_actions' => $i->immediate_actions,
            'affected_count' => $i->affected_count === null ? null : (int) $i->affected_count, 'lost_days' => $i->lost_days === null ? null : (int) $i->lost_days,
            'is_anonymous_report' => (bool) $i->is_anonymous_report, 'reported_by_user_id' => $i->reported_by_user_id === null ? null : (string) $i->reported_by_user_id,
            'reported_by_name' => SstSupport::userName($i->reported_by_user_id === null ? null : (string) $i->reported_by_user_id),
            'authority_due_at' => $i->authority_due_at === null ? null : CarbonImmutable::parse((string) $i->authority_due_at)->toIso8601String(),
            'reported_to_authority_at' => $i->reported_to_authority_at === null ? null : CarbonImmutable::parse((string) $i->reported_to_authority_at)->toIso8601String(),
            'authority_reference' => $i->authority_reference, 'discard_reason' => $i->discard_reason, 'closing_notes' => $i->closing_notes,
            'investigation_lead_user_id' => $i->investigation_lead_user_id === null ? null : (string) $i->investigation_lead_user_id,
            'retention_until' => $i->retention_until === null ? null : substr((string) $i->retention_until, 0, 10),
            'status' => (string) $i->status,
            'allowed_actions' => array_values(array_diff($this->machine->allowedActions((string) $i->status), [M::UPDATE])),
            'created_at' => $i->created_at, 'updated_at' => $i->updated_at,
        ];
        if ($detail) {
            $out['people'] = array_values(DB::table('sst_incident_people')->where('sst_incident_id', $i->id)->orderBy('created_at')->get()
                ->map(fn (\stdClass $p): array => ['id' => (string) $p->id, 'employment_id' => $p->employment_id === null ? null : (string) $p->employment_id,
                    'person_name' => $p->employment_id === null ? $p->external_person_name : SstSupport::personName((string) $p->employment_id),
                    'external_person_name' => $p->external_person_name, 'role' => (string) $p->role, 'body_part' => $p->body_part,
                    'medical_leave_days' => $p->medical_leave_days === null ? null : (int) $p->medical_leave_days])->all());
            // Regla 6 · La descripción de la lesión es dato de salud: viaja aparte y el controlador la quita sin permiso
            // (y registra la lectura cuando viaja, regla 7).
            if ($health) {
                $out['injury_details'] = array_values(DB::table('sst_incident_people')->where('sst_incident_id', $i->id)->whereNotNull('injury_description_enc')
                    ->orderBy('created_at')->get(['id', 'injury_description_enc'])
                    ->map(fn (\stdClass $p): array => ['person_id' => (string) $p->id, 'injury_description' => Crypt::decryptString((string) $p->injury_description_enc)])->all());
            }
            $inv = DB::table('sst_investigations')->where('sst_incident_id', $i->id)->orderByDesc('created_at')->first();
            $out['investigation'] = $inv === null ? null : ['id' => (string) $inv->id, 'lead_user_id' => $inv->lead_user_id === null ? null : (string) $inv->lead_user_id,
                'lead_name' => SstSupport::userName($inv->lead_user_id === null ? null : (string) $inv->lead_user_id), 'method' => $inv->method,
                'root_causes' => $inv->root_causes, 'conclusions' => $inv->conclusions,
                'started_on' => $inv->started_on === null ? null : substr((string) $inv->started_on, 0, 10), 'closed_on' => $inv->closed_on === null ? null : substr((string) $inv->closed_on, 0, 10)];
            $out['corrective_actions'] = $this->actions->listFor('sst_incident', (string) $i->id);
            $out['files'] = array_values(DB::table('sst_incident_files as f')->join('stored_files as s', 's.id', '=', 'f.stored_file_id')
                ->where('f.sst_incident_id', $i->id)->orderBy('f.created_at')->get(['f.id', 'f.stored_file_id', 'f.caption', 's.original_name', 's.mime_type'])
                ->map(fn (\stdClass $f): array => ['id' => (string) $f->id, 'stored_file_id' => (string) $f->stored_file_id, 'caption' => $f->caption,
                    'name' => $f->original_name, 'mime_type' => $f->mime_type])->all());
        }

        return $out;
    }

    public function find(string $id): \stdClass
    {
        $i = SstSupport::isUuid($id) ? DB::table('sst_incidents')->where('id', $id)->whereNull('deleted_at')->first() : null;
        if ($i === null) {
            throw SstSupport::notFound();
        }

        return $i;
    }

    /** RN-SST-01 · Fecha hasta la que se conserva el registro, según el tipo (parámetro legal con vigencia). */
    public function retention(string $kind, string $date): ?string
    {
        $code = match ($kind) {
            'work_accident', 'dangerous_incident' => 'sst_conservacion_accidentes_anios',
            'occupational_disease' => 'sst_conservacion_enfermedades_anios',
            default => 'sst_conservacion_otros_anios',
        };
        $years = $this->support->legalInt($code, $date);

        return $years === null ? null : CarbonImmutable::parse($date)->addYears($years)->toDateString();
    }

    private function nextNumber(string $year): string
    {
        // Correlativo por año dentro de la organización; el bloqueo evita números repetidos en reportes simultáneos.
        DB::select('SELECT pg_advisory_xact_lock(hashtext(?))', [TenancyScope::requireTenant().'|sst_incident|'.$year]);
        $last = DB::table('sst_incidents')->where('number', 'like', "SST-{$year}-%")->orderByDesc('number')->value('number');
        $n = $last === null ? 1 : ((int) substr((string) $last, -5)) + 1;

        return sprintf('SST-%s-%05d', $year, $n);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function people(mixed $people): array
    {
        if ($people === null) {
            return [];
        }
        if (! is_array($people) || ! array_is_list($people)) {
            throw SstSupport::invalid('people', (string) trans('sst.incidents.people_invalid'));
        }
        $out = [];
        foreach ($people as $n => $p) {
            if (! is_array($p)) {
                throw SstSupport::invalid("people.{$n}", (string) trans('sst.incidents.people_invalid'));
            }
            $emp = SstSupport::ref('employments', $p['employment_id'] ?? null, "people.{$n}.employment_id");
            $external = SstSupport::text($p, 'external_person_name', false, 200);
            if ($emp === null && $external === null) {
                // Accidente de un tercero (contratista o visitante): se registra por su nombre.
                throw SstSupport::invalid("people.{$n}.employment_id", (string) trans('sst.incidents.person_required'));
            }
            $injury = SstSupport::text($p, 'injury_description', false, 5000);
            $out[] = ['employment_id' => $emp, 'external_person_name' => $external,
                'role' => SstSupport::enum($p, 'role', ['injured', 'witness', 'involved'], true), 'body_part' => SstSupport::text($p, 'body_part', false, 200),
                'medical_leave_days' => SstSupport::int($p, 'medical_leave_days', 0, 100000),
                'injury_description_enc' => $injury === null ? null : Crypt::encryptString($injury)];
        }

        return $out;
    }

    /**
     * @param  list<array<string, mixed>>  $people
     */
    private function writePeople(string $id, array $people): void
    {
        foreach ($people as $p) {
            DB::table('sst_incident_people')->insert(['tenant_id' => TenancyScope::requireTenant(), 'sst_incident_id' => $id] + $p);
        }
    }
}
