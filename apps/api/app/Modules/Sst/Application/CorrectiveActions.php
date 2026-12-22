<?php

namespace App\Modules\Sst\Application;

use App\Modules\Sst\Domain\CorrectiveActionStateMachine as M;
use App\Shared\Audit\AuditLogger;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\OutboxService;
use App\Shared\Tenancy\TenancyScope;
use App\Shared\Time\LocalDate;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * SST-4 · Medidas correctivas y preventivas originadas en accidentes, inspecciones, auditorías y monitoreos (ME-36),
 * con responsable, plazo, evidencia de ejecución y verificación de eficacia por otra persona. Cada medida crea su tarea
 * en el motor de tareas (hr_tasks); la tarea se cierra al verificarse o descartarse la medida.
 *
 * - Una medida no se ejecuta sin evidencia.
 * - RN-SST-06 · Una medida vencida pasa a «Vencida», avisa al responsable y a SST, y después de los días del parámetro
 *   sst.medida_escalar_dias se escala al jefe del responsable.
 */
final class CorrectiveActions
{
    public const SOURCES = ['sst_incident', 'sst_inspection', 'sst_audit', 'agent_monitoring', 'other'];

    private M $machine;

    public function __construct(
        private readonly SstSupport $support,
        private readonly AuditLogger $audit,
        private readonly OutboxService $outbox,
    ) {
        $this->machine = new M;
    }

    /**
     * @param  array<string, string>  $filters
     * @return list<array<string, mixed>>
     */
    public function list(array $filters): array
    {
        $q = DB::table('corrective_actions');
        foreach (['status', 'source_type', 'source_id', 'responsible_user_id', 'legal_entity_id', 'kind'] as $f) {
            if (isset($filters[$f])) {
                $q->where($f, $filters[$f]);
            }
        }
        if (($filters['overdue'] ?? null) === 'true') {
            $q->where('status', 'overdue');
        }

        return array_values($q->orderBy('due_on')->orderBy('created_at')->limit(500)->get()->map(fn (\stdClass $a): array => $this->present($a))->all());
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listFor(string $sourceType, string $sourceId): array
    {
        return $this->list(['source_type' => $sourceType, 'source_id' => $sourceId]);
    }

    /**
     * @return array<string, mixed>
     */
    public function show(string $id): array
    {
        return $this->present($this->find($id));
    }

    /**
     * @param  array<string, mixed>  $in
     * @return array<string, mixed>
     */
    public function create(array $in, string $userId): array
    {
        $source = (string) SstSupport::enum($in, 'source_type', self::SOURCES, true);
        $sourceId = $in['source_id'] ?? null;
        if ($source !== 'other' && ! SstSupport::isUuid($sourceId)) {
            throw SstSupport::invalid('source_id', (string) trans('sst.validation.required', ['field' => 'source_id']));
        }
        $table = ['sst_incident' => 'sst_incidents', 'sst_inspection' => 'sst_inspections', 'sst_audit' => 'sst_audits', 'agent_monitoring' => 'agent_monitorings'][$source] ?? null;
        if ($table !== null && ! DB::table($table)->where('id', $sourceId)->whereNull('deleted_at')->exists()) {
            throw SstSupport::invalid('source_id', (string) trans('sst.validation.reference', ['field' => 'source_id']));
        }
        $description = (string) SstSupport::text($in, 'description', true);
        $responsible = (string) SstSupport::userRef($in['responsible_user_id'] ?? null, 'responsible_user_id', true);
        $due = (string) SstSupport::date($in['due_on'] ?? null, 'due_on', true);
        if ($due < LocalDate::string()) {
            throw SstSupport::invalid('due_on', (string) trans('sst.actions.due_in_past'));
        }
        $entity = SstSupport::ref('legal_entities', $in['legal_entity_id'] ?? null, 'legal_entity_id');
        if ($entity === null && $table !== null) {
            $entity = DB::table($table)->where('id', $sourceId)->value('legal_entity_id');
        }
        $kind = (string) SstSupport::enum($in, 'kind', ['corrective', 'preventive'], false, 'corrective');

        return DB::transaction(function () use ($source, $sourceId, $description, $responsible, $due, $entity, $kind, $userId): array {
            $task = (string) DB::table('hr_tasks')->insertGetId(['tenant_id' => TenancyScope::requireTenant(),
                'title' => mb_substr((string) trans('sst.actions.task_title', ['description' => mb_substr($description, 0, 120)]), 0, 200), 'description' => $description,
                'assignee_user_id' => $responsible, 'created_by_user_id' => $userId, 'subject_type' => 'corrective_action', 'due_on' => $due,
                'priority' => 'high', 'status' => 'pending']);
            $id = (string) DB::table('corrective_actions')->insertGetId(['tenant_id' => TenancyScope::requireTenant(), 'source_type' => $source,
                'source_id' => $sourceId ?? (string) Str::uuid(), 'description' => $description, 'responsible_user_id' => $responsible, 'due_on' => $due,
                'status' => 'open', 'legal_entity_id' => $entity, 'kind' => $kind, 'hr_task_id' => $task]);
            DB::table('hr_tasks')->where('id', $task)->update(['subject_id' => $id]);
            $this->audit->record('corrective_action.created', 'corrective_action', $id, null, ['source_type' => $source, 'source_id' => $sourceId, 'responsible_user_id' => $responsible, 'due_on' => $due]);
            $this->outbox->record(DomainEventTypes::TASK_ASSIGNED, 'task', $task, ['task_id' => $task, 'assignee_user_id' => $responsible, 'assignee_role_id' => null, 'due_on' => $due]);
            $this->outbox->record(DomainEventTypes::SST_CORRECTIVE_ACTION_CREATED, 'corrective_action', $id, ['corrective_action_id' => $id, 'source_type' => $source, 'responsible_user_id' => $responsible, 'due_on' => $due]);

            return $this->show($id);
        });
    }

    /**
     * Cambia responsable, plazo o descripción mientras la medida no está ejecutada.
     *
     * @param  array<string, mixed>  $in
     * @return array<string, mixed>
     */
    public function update(string $id, array $in): array
    {
        $a = $this->find($id);
        if (! in_array((string) $a->status, ['open', 'in_progress', 'overdue'], true)) {
            throw SstSupport::conflict('invalid_transition', (string) trans('sst.actions.not_editable'));
        }
        $row = [];
        if (array_key_exists('description', $in)) {
            $row['description'] = SstSupport::text($in, 'description', true);
        }
        if (array_key_exists('responsible_user_id', $in)) {
            $row['responsible_user_id'] = SstSupport::userRef($in['responsible_user_id'], 'responsible_user_id', true);
        }
        if (array_key_exists('due_on', $in)) {
            $row['due_on'] = SstSupport::date($in['due_on'], 'due_on', true);
            if ($row['due_on'] >= LocalDate::string() && (string) $a->status === 'overdue') {
                // Reprogramar una vencida no la saca de «Vencida»: queda el registro del incumplimiento.
                $row['due_on'] = $row['due_on'];
            }
        }
        DB::transaction(function () use ($id, $a, $row): void {
            DB::table('corrective_actions')->where('id', $id)->update($row);
            if ($a->hr_task_id !== null) {
                DB::table('hr_tasks')->where('id', $a->hr_task_id)->update(array_filter(['assignee_user_id' => $row['responsible_user_id'] ?? null,
                    'due_on' => $row['due_on'] ?? null, 'description' => $row['description'] ?? null]));
            }
            $this->audit->record('corrective_action.updated', 'corrective_action', $id, array_intersect_key((array) $a, $row), $row);
        });

        return $this->show($id);
    }

    /**
     * Iniciar, ejecutar (con evidencia), verificar (otra persona), rechazar la verificación o descartar (con motivo).
     *
     * @param  array<string, mixed>  $in
     * @return array<string, mixed>
     */
    public function act(string $id, string $action, array $in, string $userId): array
    {
        $a = $this->find($id);
        $to = $this->machine->getNextState((string) $a->status, $action);
        $reason = SstSupport::text($in, 'reason', false, 2000);
        $row = ['status' => $to];
        $responsible = $a->responsible_user_id === null ? null : (string) $a->responsible_user_id;
        $canVerify = $this->support->has($userId, 'sst.corrective_actions.verify');
        if (in_array($action, [M::START, M::EXECUTE], true) && $responsible !== $userId && ! $canVerify) {
            // «Solo sobre lo propio o asignado» para quien no administra SST.
            throw SstSupport::notFound();
        }
        switch ($action) {
            case M::EXECUTE:
                $file = $in['evidence_file_id'] ?? $a->evidence_file_id;
                if ($file === null || $file === '') {
                    throw SstSupport::invalid('evidence_file_id', (string) trans('sst.actions.evidence_required'));
                }
                $row['evidence_file_id'] = SstSupport::ref('stored_files', $file, 'evidence_file_id', true);
                $row['executed_at'] = now();
                $row['completed_on'] = LocalDate::string();
                break;
            case M::VERIFY:
                if (! $canVerify) {
                    throw SstSupport::notFound();
                }
                if ($responsible === $userId) {
                    // ME-36 · La eficacia la verifica una persona distinta del responsable.
                    throw SstSupport::conflict('self_verification', (string) trans('sst.actions.self_verification'));
                }
                $row['verified_at'] = now();
                $row['verified_by_user_id'] = $userId;
                $row['verification_notes'] = SstSupport::text($in, 'verification_notes', false, 5000);
                break;
            case M::REJECT:
            case M::DISCARD:
                if ($reason === null) {
                    throw SstSupport::invalid('reason', (string) trans('sst.validation.reason_required'));
                }
                if ($action === M::DISCARD) {
                    $row['discard_reason'] = $reason;
                } else {
                    $row['verification_notes'] = $reason;
                }
                break;
        }

        return DB::transaction(function () use ($id, $a, $action, $row, $to, $reason): array {
            DB::table('corrective_actions')->where('id', $id)->update($row);
            if ($a->hr_task_id !== null) {
                $taskStatus = match ($to) {
                    'verified' => 'done', 'cancelled' => 'cancelled', 'in_progress', 'done', 'overdue' => 'in_progress', default => null,
                };
                if ($taskStatus !== null) {
                    DB::table('hr_tasks')->where('id', $a->hr_task_id)->update(['status' => $taskStatus, 'completed_at' => in_array($taskStatus, ['done', 'cancelled'], true) ? now() : null]);
                }
            }
            $this->audit->record('corrective_action.'.$action, 'corrective_action', $id, ['status' => $a->status], array_diff_key($row, ['executed_at' => 1, 'verified_at' => 1]), $reason);
            $event = match ($action) {
                M::VERIFY => DomainEventTypes::SST_CORRECTIVE_ACTION_VERIFIED, M::EXECUTE => DomainEventTypes::SST_CORRECTIVE_ACTION_EXECUTED, default => null,
            };
            if ($event !== null) {
                $this->outbox->record($event, 'corrective_action', $id, ['corrective_action_id' => $id, 'source_type' => (string) $a->source_type, 'source_id' => (string) $a->source_id]);
            }

            return $this->show($id);
        });
    }

    /**
     * Guarda la evidencia sin cambiar el estado (se usa antes de ejecutar).
     *
     * @return array<string, mixed>
     */
    public function setEvidence(string $id, string $fileId): array
    {
        $a = $this->find($id);
        if (in_array((string) $a->status, ['verified', 'cancelled'], true)) {
            throw SstSupport::conflict('invalid_transition', (string) trans('sst.actions.not_editable'));
        }
        DB::transaction(function () use ($id, $fileId): void {
            DB::table('corrective_actions')->where('id', $id)->update(['evidence_file_id' => $fileId]);
            $this->audit->record('corrective_action.evidence_attached', 'corrective_action', $id, null, ['evidence_file_id' => $fileId]);
        });

        return $this->show($id);
    }

    /**
     * RN-SST-06 · Vence las medidas con el plazo superado y escala las que siguen vencidas tras los días del parámetro.
     *
     * @return array{expired: int, escalated: int}
     */
    public function sweep(): array
    {
        $today = LocalDate::string();
        $expired = 0;
        $escalated = 0;
        foreach (DB::table('corrective_actions')->whereIn('status', ['open', 'in_progress'])->where('due_on', '<', $today)->get() as $a) {
            DB::transaction(function () use ($a): void {
                DB::table('corrective_actions')->where('id', $a->id)->where('status', $a->status)->update(['status' => 'overdue']);
                $this->audit->record('corrective_action.expire', 'corrective_action', (string) $a->id, ['status' => $a->status], ['status' => 'overdue']);
                $this->outbox->record(DomainEventTypes::SST_CORRECTIVE_ACTION_OVERDUE, 'corrective_action', (string) $a->id,
                    ['corrective_action_id' => (string) $a->id, 'responsible_user_id' => $a->responsible_user_id === null ? null : (string) $a->responsible_user_id, 'due_on' => substr((string) $a->due_on, 0, 10)]);
            });
            $this->support->notify('sst.corrective_action_overdue', array_merge([(string) $a->responsible_user_id], $this->support->sstUsers()),
                ['description' => mb_substr((string) $a->description, 0, 120), 'due_on' => substr((string) $a->due_on, 0, 10)], 'corrective_action', (string) $a->id);
            $expired++;
        }
        foreach (DB::table('corrective_actions')->where('status', 'overdue')->whereNull('escalated_at')->get() as $a) {
            $days = (int) ($this->support->param('sst.medida_escalar_dias', $a->legal_entity_id === null ? null : (string) $a->legal_entity_id) ?? 3);
            if (CarbonImmutable::parse(substr((string) $a->due_on, 0, 10))->addDays($days)->toDateString() >= $today) {
                continue;
            }
            $employment = $a->responsible_user_id === null ? null : SstSupport::employmentOfUser((string) $a->responsible_user_id);
            $managers = $employment === null ? [] : SstSupport::managerUsersOf($employment);
            DB::transaction(function () use ($a): void {
                DB::table('corrective_actions')->where('id', $a->id)->update(['escalated_at' => now()]);
                $this->audit->record('corrective_action.escalated', 'corrective_action', (string) $a->id, null, ['escalated' => true]);
            });
            $this->support->notify('sst.corrective_action_escalated', array_merge($managers, $this->support->sstUsers()),
                ['description' => mb_substr((string) $a->description, 0, 120), 'due_on' => substr((string) $a->due_on, 0, 10),
                    'responsible' => (string) (SstSupport::userName($a->responsible_user_id === null ? null : (string) $a->responsible_user_id) ?? '')], 'corrective_action', (string) $a->id);
            $escalated++;
        }

        return ['expired' => $expired, 'escalated' => $escalated];
    }

    /**
     * @return array<string, mixed>
     */
    public function present(\stdClass $a): array
    {
        return [
            'id' => (string) $a->id, 'source_type' => (string) $a->source_type, 'source_id' => (string) $a->source_id, 'kind' => (string) $a->kind,
            'description' => (string) $a->description, 'legal_entity_id' => $a->legal_entity_id === null ? null : (string) $a->legal_entity_id,
            'responsible_user_id' => $a->responsible_user_id === null ? null : (string) $a->responsible_user_id,
            'responsible_name' => SstSupport::userName($a->responsible_user_id === null ? null : (string) $a->responsible_user_id),
            'due_on' => $a->due_on === null ? null : substr((string) $a->due_on, 0, 10), 'completed_on' => $a->completed_on === null ? null : substr((string) $a->completed_on, 0, 10),
            'evidence_file_id' => $a->evidence_file_id === null ? null : (string) $a->evidence_file_id,
            'verified_by_user_id' => $a->verified_by_user_id === null ? null : (string) $a->verified_by_user_id,
            'verification_notes' => $a->verification_notes, 'discard_reason' => $a->discard_reason,
            'escalated' => $a->escalated_at !== null, 'hr_task_id' => $a->hr_task_id === null ? null : (string) $a->hr_task_id,
            'status' => (string) $a->status,
            'allowed_actions' => array_values(array_diff($this->machine->allowedActions((string) $a->status), [M::EXPIRE])),
            'created_at' => $a->created_at, 'updated_at' => $a->updated_at,
        ];
    }

    public function find(string $id): \stdClass
    {
        $a = SstSupport::isUuid($id) ? DB::table('corrective_actions')->where('id', $id)->first() : null;
        if ($a === null) {
            throw SstSupport::notFound();
        }

        return $a;
    }
}
