<?php

namespace App\Modules\Sst\Application;

use App\Modules\Sst\Domain\InspectionStateMachine as M;
use App\Shared\Audit\AuditLogger;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\OutboxService;
use App\Shared\Tenancy\TenancyScope;
use Illuminate\Support\Facades\DB;

/**
 * SST-3 · Inspecciones con lista de verificación configurable, hallazgos con foto y medida correctiva por hallazgo.
 *
 * - La inspección se completa desde el celular aunque no haya conexión: la sincronización reenvía el mismo client_id
 *   y no duplica la inspección ni sus hallazgos (regla 9).
 * - Cada hallazgo puede generar una medida correctiva con responsable y plazo (SST-4).
 */
final class Inspections
{
    public const KINDS = ['planned', 'unplanned', 'safety_equipment', 'emergency'];

    public const FINDING_KINDS = ['unsafe_condition', 'unsafe_act', 'observation', 'nonconformity'];

    public const RESULTS = ['ok', 'not_ok', 'na'];

    private M $machine;

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly OutboxService $outbox,
        private readonly CorrectiveActions $actions,
    ) {
        $this->machine = new M;
    }

    // ---- Plantillas de lista de verificación

    /**
     * @param  array<string, mixed>  $filters
     * @return list<array<string, mixed>>
     */
    public function templates(array $filters): array
    {
        $q = DB::table('sst_checklist_templates')->whereNull('deleted_at');
        if (isset($filters['status'])) {
            $q->where('status', $filters['status']);
        }
        if (isset($filters['inspection_kind'])) {
            $q->where('inspection_kind', $filters['inspection_kind']);
        }

        return array_values($q->orderBy('name')->get()->map(fn (\stdClass $t): array => $this->presentTemplate($t))->all());
    }

    /**
     * @return array<string, mixed>
     */
    public function template(string $id): array
    {
        return $this->presentTemplate($this->findTemplate($id));
    }

    /**
     * @param  array<string, mixed>  $in
     * @return array<string, mixed>
     */
    public function saveTemplate(?string $id, array $in): array
    {
        $current = $id === null ? null : $this->findTemplate($id);
        $row = [];
        if ($current === null || array_key_exists('name', $in)) {
            $row['name'] = SstSupport::text($in, 'name', true, 200);
        }
        if ($current === null || array_key_exists('inspection_kind', $in)) {
            $row['inspection_kind'] = SstSupport::enum($in, 'inspection_kind', self::KINDS, true);
        }
        if ($current === null || array_key_exists('items', $in)) {
            $row['items'] = json_encode($this->checklistItems($in['items'] ?? null));
        }

        return DB::transaction(function () use ($current, $row): array {
            if ($current === null) {
                $id = (string) DB::table('sst_checklist_templates')->insertGetId(['tenant_id' => TenancyScope::requireTenant(), 'status' => 'active'] + $row);
                $this->audit->record('sst_checklist_template.created', 'sst_checklist_template', $id, null, ['name' => $row['name'] ?? null]);
            } else {
                $id = (string) $current->id;
                DB::table('sst_checklist_templates')->where('id', $id)->update($row);
                $this->audit->record('sst_checklist_template.updated', 'sst_checklist_template', $id, ['name' => $current->name], $row);
            }

            return $this->template($id);
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function archiveTemplate(string $id): array
    {
        $t = $this->findTemplate($id);
        if ((string) $t->status !== 'active') {
            throw SstSupport::conflict('invalid_transition', (string) trans('errors.invalid_transition'));
        }
        DB::transaction(function () use ($id): void {
            DB::table('sst_checklist_templates')->where('id', $id)->update(['status' => 'archived']);
            $this->audit->record('sst_checklist_template.archived', 'sst_checklist_template', $id, ['status' => 'active'], ['status' => 'archived']);
        });

        return $this->template($id);
    }

    // ---- Inspecciones

    /**
     * @param  array<string, mixed>  $filters
     * @return list<array<string, mixed>>
     */
    public function list(array $filters): array
    {
        $q = DB::table('sst_inspections')->whereNull('deleted_at');
        foreach (['legal_entity_id', 'site_id', 'kind', 'status', 'inspector_user_id'] as $f) {
            if (isset($filters[$f])) {
                $q->where($f, $filters[$f]);
            }
        }
        if (isset($filters['from'])) {
            $q->where('inspected_on', '>=', $filters['from']);
        }
        if (isset($filters['to'])) {
            $q->where('inspected_on', '<=', $filters['to']);
        }

        return array_values($q->orderByDesc('inspected_on')->limit(500)->get()->map(fn (\stdClass $i): array => $this->present($i, false))->all());
    }

    /**
     * @return array<string, mixed>
     */
    public function show(string $id): array
    {
        return $this->present($this->find($id), true);
    }

    /**
     * Programa una inspección (o la registra ya hecha si llega con su lista respondida desde el celular).
     *
     * @param  array<string, mixed>  $in
     * @return array<string, mixed>
     */
    public function create(array $in, string $userId): array
    {
        $clientId = $in['client_id'] ?? null;
        if ($clientId !== null && $clientId !== '') {
            if (! SstSupport::isUuid($clientId)) {
                throw SstSupport::invalid('client_id', (string) trans('sst.validation.uuid', ['field' => 'client_id']));
            }
            $existing = DB::table('sst_inspections')->where('client_id', $clientId)->value('id');
            if ($existing !== null) {
                return ['created' => false] + $this->show((string) $existing);
            }
        }
        $template = SstSupport::ref('sst_checklist_templates', $in['sst_checklist_template_id'] ?? null, 'sst_checklist_template_id');
        $row = [
            'legal_entity_id' => (string) SstSupport::ref('legal_entities', $in['legal_entity_id'] ?? null, 'legal_entity_id', true),
            'site_id' => SstSupport::ref('sites', $in['site_id'] ?? null, 'site_id'),
            'kind' => (string) SstSupport::enum($in, 'kind', self::KINDS, true),
            'inspected_on' => (string) SstSupport::date($in['inspected_on'] ?? null, 'inspected_on', true),
            'inspector_user_id' => SstSupport::userRef($in['inspector_user_id'] ?? null, 'inspector_user_id') ?? $userId,
            'area' => SstSupport::text($in, 'area', false, 300),
            'sst_checklist_template_id' => $template,
            'checklist' => $template === null ? null : json_encode(array_map(fn (array $i): array => $i + ['result' => null, 'note' => null],
                (array) json_decode((string) DB::table('sst_checklist_templates')->where('id', $template)->value('items'), true))),
            'client_id' => $clientId === '' ? null : $clientId,
        ];

        $id = DB::transaction(function () use ($row): string {
            $id = (string) DB::table('sst_inspections')->insertGetId(['tenant_id' => TenancyScope::requireTenant(), 'status' => 'scheduled'] + $row);
            $this->audit->record('sst_inspection.scheduled', 'sst_inspection', $id, null, ['kind' => $row['kind'], 'inspected_on' => $row['inspected_on']]);

            return $id;
        });
        if (isset($in['answers']) || isset($in['findings'])) {
            $this->complete($id, $in, $userId);
        }

        return ['created' => true] + $this->show($id);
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
        if (array_key_exists('inspected_on', $in)) {
            $row['inspected_on'] = SstSupport::date($in['inspected_on'], 'inspected_on', true);
        }
        if (array_key_exists('inspector_user_id', $in)) {
            $row['inspector_user_id'] = SstSupport::userRef($in['inspector_user_id'], 'inspector_user_id', true);
        }
        if (array_key_exists('area', $in)) {
            $row['area'] = SstSupport::text($in, 'area', false, 300);
        }
        if (array_key_exists('site_id', $in)) {
            $row['site_id'] = SstSupport::ref('sites', $in['site_id'], 'site_id');
        }
        if ($row !== []) {
            DB::transaction(function () use ($id, $i, $row): void {
                DB::table('sst_inspections')->where('id', $id)->update($row);
                $this->audit->record('sst_inspection.updated', 'sst_inspection', $id, ['inspected_on' => $i->inspected_on], $row);
            });
        }

        return $this->show($id);
    }

    /**
     * Completa la inspección con las respuestas de la lista y los hallazgos. Repetir la misma sincronización
     * (mismo client_id) devuelve la inspección sin duplicar nada.
     *
     * @param  array<string, mixed>  $in
     * @return array<string, mixed>
     */
    public function complete(string $id, array $in, string $userId): array
    {
        $i = $this->find($id);
        if ((string) $i->status === 'done' && isset($in['client_id']) && $i->client_id !== null && (string) $i->client_id === $in['client_id']) {
            return $this->show($id);
        }
        $to = $this->machine->getNextState((string) $i->status, M::COMPLETE);
        $checklist = $this->answers($i, $in['answers'] ?? []);
        $findings = $in['findings'] ?? [];
        if (! is_array($findings) || ! array_is_list($findings)) {
            throw SstSupport::invalid('findings', (string) trans('sst.inspections.findings_invalid'));
        }
        $summary = SstSupport::text($in, 'result_summary');

        return DB::transaction(function () use ($id, $i, $to, $checklist, $findings, $summary, $userId): array {
            DB::table('sst_inspections')->where('id', $id)->update(['status' => $to, 'checklist' => json_encode($checklist), 'result_summary' => $summary, 'completed_at' => now()]);
            foreach ($findings as $n => $f) {
                if (! is_array($f)) {
                    throw SstSupport::invalid("findings.{$n}", (string) trans('sst.inspections.findings_invalid'));
                }
                $this->addFindingRow($i, $f, $userId, "findings.{$n}.");
            }
            $this->audit->record('sst_inspection.completed', 'sst_inspection', $id, ['status' => $i->status], ['status' => $to, 'findings' => count($findings)]);
            $this->outbox->record(DomainEventTypes::SST_INSPECTION_COMPLETED, 'sst_inspection', $id, ['inspection_id' => $id, 'legal_entity_id' => (string) $i->legal_entity_id,
                'findings' => DB::table('sst_inspection_findings')->where('sst_inspection_id', $id)->count()]);

            return $this->show($id);
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function cancel(string $id, ?string $reason): array
    {
        $i = $this->find($id);
        $to = $this->machine->getNextState((string) $i->status, M::CANCEL);
        if ($reason === null) {
            throw SstSupport::invalid('reason', (string) trans('sst.validation.reason_required'));
        }
        DB::transaction(function () use ($id, $i, $to, $reason): void {
            DB::table('sst_inspections')->where('id', $id)->update(['status' => $to, 'cancel_reason' => $reason]);
            $this->audit->record('sst_inspection.cancelled', 'sst_inspection', $id, ['status' => $i->status], ['status' => $to], $reason);
        });

        return $this->show($id);
    }

    /**
     * Agrega un hallazgo a una inspección realizada (idempotente por client_id).
     *
     * @param  array<string, mixed>  $in
     * @return array<string, mixed>
     */
    public function addFinding(string $id, array $in, string $userId): array
    {
        $i = $this->find($id);
        if ((string) $i->status !== 'done') {
            throw SstSupport::conflict('invalid_transition', (string) trans('sst.inspections.not_done'));
        }

        return DB::transaction(function () use ($i, $in, $userId): array {
            $findingId = $this->addFindingRow($i, $in, $userId, '');
            $this->audit->record('sst_inspection.finding_added', 'sst_inspection', (string) $i->id, null, ['finding_id' => $findingId]);

            return $this->presentFinding((array) DB::table('sst_inspection_findings')->where('id', $findingId)->first());
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function setFindingPhoto(string $findingId, string $fileId): array
    {
        $f = $this->findFinding($findingId);
        DB::transaction(function () use ($f, $fileId): void {
            DB::table('sst_inspection_findings')->where('id', $f->id)->update(['photo_file_id' => $fileId]);
            $this->audit->record('sst_inspection.finding_photo', 'sst_inspection', (string) $f->sst_inspection_id, null, ['finding_id' => (string) $f->id, 'file_id' => $fileId]);
        });

        return $this->presentFinding((array) DB::table('sst_inspection_findings')->where('id', $f->id)->first());
    }

    /**
     * Genera la medida correctiva de un hallazgo (una por hallazgo).
     *
     * @param  array<string, mixed>  $in
     * @return array<string, mixed>
     */
    public function findingAction(string $findingId, array $in, string $userId): array
    {
        $f = $this->findFinding($findingId);
        if ($f->corrective_action_id !== null) {
            throw SstSupport::conflict('already_exists', (string) trans('sst.inspections.action_exists'));
        }
        $i = $this->find((string) $f->sst_inspection_id);

        return DB::transaction(function () use ($f, $i, $in, $userId): array {
            $action = $this->actions->create(['source_type' => 'sst_inspection', 'source_id' => (string) $i->id, 'legal_entity_id' => (string) $i->legal_entity_id,
                'description' => $in['description'] ?? $f->description] + $in, $userId);
            DB::table('sst_inspection_findings')->where('id', $f->id)->update(['corrective_action_id' => $action['id']]);

            return $action;
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function present(\stdClass $i, bool $detail): array
    {
        $out = [
            'id' => (string) $i->id, 'legal_entity_id' => (string) $i->legal_entity_id, 'site_id' => $i->site_id === null ? null : (string) $i->site_id,
            'site_name' => $i->site_id === null ? null : DB::table('sites')->where('id', $i->site_id)->value('name'),
            'kind' => (string) $i->kind, 'inspected_on' => substr((string) $i->inspected_on, 0, 10),
            'inspector_user_id' => $i->inspector_user_id === null ? null : (string) $i->inspector_user_id,
            'inspector_name' => SstSupport::userName($i->inspector_user_id === null ? null : (string) $i->inspector_user_id),
            'area' => $i->area, 'sst_checklist_template_id' => $i->sst_checklist_template_id === null ? null : (string) $i->sst_checklist_template_id,
            'result_summary' => $i->result_summary, 'completed_at' => $i->completed_at, 'cancel_reason' => $i->cancel_reason,
            'findings_count' => DB::table('sst_inspection_findings')->where('sst_inspection_id', $i->id)->count(),
            'status' => (string) $i->status,
            'allowed_actions' => array_values(array_diff($this->machine->allowedActions((string) $i->status), [M::UPDATE])),
            'created_at' => $i->created_at, 'updated_at' => $i->updated_at,
        ];
        if ($detail) {
            $out['checklist'] = $i->checklist === null ? [] : json_decode((string) $i->checklist, true);
            $out['findings'] = array_values(DB::table('sst_inspection_findings')->where('sst_inspection_id', $i->id)->orderBy('created_at')->get()
                ->map(fn (\stdClass $f): array => $this->presentFinding((array) $f))->all());
        }

        return $out;
    }

    public function find(string $id): \stdClass
    {
        $i = SstSupport::isUuid($id) ? DB::table('sst_inspections')->where('id', $id)->whereNull('deleted_at')->first() : null;
        if ($i === null) {
            throw SstSupport::notFound();
        }

        return $i;
    }

    /**
     * @return array<string, mixed>
     */
    public function presentTemplate(\stdClass $t): array
    {
        return ['id' => (string) $t->id, 'name' => (string) $t->name, 'inspection_kind' => (string) $t->inspection_kind,
            'items' => array_values((array) json_decode((string) $t->items, true)), 'status' => (string) $t->status,
            'created_at' => $t->created_at, 'updated_at' => $t->updated_at];
    }

    /**
     * @return array<string, mixed>
     */
    public function finding(string $id): array
    {
        return $this->presentFinding((array) $this->findFinding($id));
    }

    private function findFinding(string $id): \stdClass
    {
        $f = SstSupport::isUuid($id) ? DB::table('sst_inspection_findings')->where('id', $id)->first() : null;
        if ($f === null) {
            throw SstSupport::notFound();
        }

        return $f;
    }

    private function findTemplate(string $id): \stdClass
    {
        $t = SstSupport::isUuid($id) ? DB::table('sst_checklist_templates')->where('id', $id)->whereNull('deleted_at')->first() : null;
        if ($t === null) {
            throw SstSupport::notFound();
        }

        return $t;
    }

    /**
     * @param  array<string, mixed>  $f
     * @return array<string, mixed>
     */
    private function presentFinding(array $f): array
    {
        return ['id' => (string) $f['id'], 'description' => (string) $f['description'], 'kind' => (string) $f['kind'], 'risk_level' => $f['risk_level'],
            'photo_file_id' => $f['photo_file_id'] === null ? null : (string) $f['photo_file_id'],
            'corrective_action_id' => $f['corrective_action_id'] === null ? null : (string) $f['corrective_action_id'],
            'client_id' => $f['client_id'] === null ? null : (string) $f['client_id']];
    }

    /**
     * @param  array<string, mixed>  $f
     */
    private function addFindingRow(\stdClass $i, array $f, string $userId, string $prefix): string
    {
        $clientId = $f['client_id'] ?? null;
        if ($clientId !== null && ! SstSupport::isUuid($clientId)) {
            throw SstSupport::invalid($prefix.'client_id', (string) trans('sst.validation.uuid', ['field' => 'client_id']));
        }
        if ($clientId !== null) {
            $existing = DB::table('sst_inspection_findings')->where('client_id', $clientId)->value('id');
            if ($existing !== null) {
                return (string) $existing;
            }
        }
        $row = ['description' => (string) SstSupport::text($f, 'description', true), 'kind' => (string) SstSupport::enum($f, 'kind', self::FINDING_KINDS, true),
            'risk_level' => SstSupport::enum($f, 'risk_level', RiskMatrices::LEVELS), 'client_id' => $clientId];
        $findingId = (string) DB::table('sst_inspection_findings')->insertGetId(['tenant_id' => TenancyScope::requireTenant(), 'sst_inspection_id' => $i->id] + $row);
        if (isset($f['corrective_action']) && is_array($f['corrective_action'])) {
            $action = $this->actions->create(['source_type' => 'sst_inspection', 'source_id' => (string) $i->id, 'legal_entity_id' => (string) $i->legal_entity_id,
                'description' => $f['corrective_action']['description'] ?? $row['description']] + $f['corrective_action'], $userId);
            DB::table('sst_inspection_findings')->where('id', $findingId)->update(['corrective_action_id' => $action['id']]);
        }

        return $findingId;
    }

    /**
     * Respuestas de la lista: cada ítem de la plantilla con su resultado (ok, not_ok, na) y nota.
     *
     * @return list<array<string, mixed>>
     */
    private function answers(\stdClass $i, mixed $answers): array
    {
        if (! is_array($answers)) {
            throw SstSupport::invalid('answers', (string) trans('sst.inspections.answers_invalid'));
        }
        $base = $i->checklist === null ? [] : (array) json_decode((string) $i->checklist, true);
        $byKey = [];
        foreach ($answers as $n => $a) {
            if (! is_array($a) || ! isset($a['key']) || ! is_string($a['key'])) {
                throw SstSupport::invalid("answers.{$n}", (string) trans('sst.inspections.answers_invalid'));
            }
            $byKey[$a['key']] = ['result' => SstSupport::enum($a, 'result', self::RESULTS, true), 'note' => SstSupport::text($a, 'note', false, 1000)];
        }
        $out = [];
        foreach ($base as $item) {
            $out[] = array_merge((array) $item, $byKey[$item['key']] ?? []);
            unset($byKey[$item['key']]);
        }
        foreach ($byKey as $key => $a) {
            $out[] = ['key' => $key, 'label' => $key] + $a;
        }
        foreach ($out as $n => $item) {
            if (($item['required'] ?? false) === true && ($item['result'] ?? null) === null) {
                throw SstSupport::invalid("answers.{$n}", (string) trans('sst.inspections.answer_required', ['item' => (string) $item['label']]));
            }
        }

        return $out;
    }

    /**
     * @return list<array{key: string, label: string, required: bool}>
     */
    private function checklistItems(mixed $items): array
    {
        if (! is_array($items) || $items === [] || ! array_is_list($items)) {
            throw SstSupport::invalid('items', (string) trans('sst.inspections.items_required'));
        }
        $out = [];
        $keys = [];
        foreach ($items as $n => $it) {
            $label = is_array($it) ? SstSupport::text($it, 'label', true, 300) : null;
            if ($label === null) {
                throw SstSupport::invalid("items.{$n}", (string) trans('sst.inspections.items_required'));
            }
            $key = is_string($it['key'] ?? null) && $it['key'] !== '' ? $it['key'] : 'item_'.($n + 1);
            if (isset($keys[$key])) {
                throw SstSupport::invalid("items.{$n}.key", (string) trans('sst.inspections.items_required'));
            }
            $keys[$key] = true;
            $out[] = ['key' => $key, 'label' => $label, 'required' => ($it['required'] ?? false) === true];
        }

        return $out;
    }
}
