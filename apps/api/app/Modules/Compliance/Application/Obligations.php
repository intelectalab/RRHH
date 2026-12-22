<?php

namespace App\Modules\Compliance\Application;

use App\Shared\Audit\AuditLogger;
use App\Shared\Files\FileService;
use App\Shared\Settings\ParameterResolver;
use App\Shared\Setup\CountryPackData;
use App\Shared\Tenancy\TenancyScope;
use App\Shared\Time\LocalDate;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/**
 * CUM-1 a CUM-5 · Tablero de cumplimiento: catálogo, obligaciones por empresa con semáforo y explicación, responsable,
 * evidencias con vigencia, reevaluación, calendario de vencimientos, indicadores y trabajadores sin póliza.
 */
final class Obligations
{
    public const STATUSES = ['compliant', 'at_risk', 'non_compliant', 'not_applicable', 'unknown'];

    public function __construct(
        private readonly ComplianceAccess $access,
        private readonly ObligationEvaluator $evaluator,
        private readonly ComplianceLedger $ledger,
        private readonly AuditLogger $audit,
        private readonly FileService $files,
    ) {}

    /** @return list<array<string, mixed>> */
    public function templates(): array
    {
        return array_values(DB::table('compliance_obligation_templates')->where('country_code', CountryPackData::tenantCountry())->orderBy('code')->get()
            ->map(fn (\stdClass $t): array => ['code' => (string) $t->code, 'name' => (string) $t->name, 'legal_basis' => $t->legal_basis,
                'frequency' => (string) $t->frequency, 'applicability_rule' => json_decode((string) $t->applicability_rule, true), 'evidence_hint' => $t->evidence_hint])->all());
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return list<array<string, mixed>>
     */
    public function list(string $userId, array $filters): array
    {
        $entities = $this->access->entities($userId, 'compliance.obligations.view');
        $q = $this->base()->whereIn('o.legal_entity_id', $entities === [] ? ['00000000-0000-0000-0000-000000000000'] : $entities);
        if (is_string($filters['legal_entity_id'] ?? null) && $filters['legal_entity_id'] !== '') {
            $q->where('o.legal_entity_id', $filters['legal_entity_id']);
        }
        if (is_string($filters['status'] ?? null) && in_array($filters['status'], self::STATUSES, true)) {
            $q->where('o.status', $filters['status']);
        }

        return array_values($q->orderBy('le.legal_name')->orderBy('o.name')->get()->map(fn (\stdClass $o): array => $this->present($o))->all());
    }

    /** @return array<string, mixed> */
    public function show(string $userId, string $id): array
    {
        $o = $this->find($userId, $id, 'compliance.obligations.view');
        $out = $this->present($o);
        $out['evidences'] = DB::table('compliance_evidences as v')->leftJoin('users as u', 'u.id', '=', 'v.uploaded_by_user_id')
            ->where('v.compliance_obligation_id', $id)->orderByDesc('v.created_at')
            ->get(['v.id', 'v.description', 'v.document_id', 'v.stored_file_id', 'v.period_code', 'v.valid_from', 'v.valid_until', 'v.created_at', 'u.display_name'])
            ->map(fn (\stdClass $v): array => ['id' => (string) $v->id, 'description' => (string) $v->description, 'document_id' => $v->document_id, 'file_id' => $v->stored_file_id,
                'period_code' => $v->period_code, 'valid_from' => $v->valid_from, 'valid_until' => $v->valid_until,
                'expired' => $v->valid_until !== null && (string) $v->valid_until < LocalDate::string(), 'uploaded_by' => $v->display_name, 'created_at' => (string) $v->created_at])->all();
        // Historial de estado: la cadena del libro de la obligación (inalterable).
        $out['history'] = DB::table('compliance_ledger_entries')->where('chain_key', 'obligation:'.$id)->orderBy('seq')->get(['seq', 'payload', 'occurred_at', 'entry_hash'])
            ->map(function (\stdClass $e): array {
                $p = json_decode((string) $e->payload, true) ?: [];

                return ['seq' => (int) $e->seq, 'from' => $p['from'] ?? null, 'to' => $p['to'] ?? null, 'explanation' => $p['explanation'] ?? null,
                    'occurred_at' => (string) $e->occurred_at, 'entry_hash' => (string) $e->entry_hash];
            })->all();

        return $out;
    }

    /**
     * CUM-3 · Responsable, vencimiento, próxima revisión y notas (el estado no se edita: lo calcula la evaluación).
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function update(string $userId, string $id, array $input): array
    {
        $o = $this->find($userId, $id, 'compliance.obligations.update');
        $changes = [];
        if (array_key_exists('responsible_user_id', $input)) {
            $r = $input['responsible_user_id'];
            if ($r !== null && (! is_string($r) || ! DB::table('users')->where('id', $r)->whereNull('deleted_at')->where('status', 'active')->exists())) {
                throw ComplianceAccess::invalid('responsible_user_id', (string) trans('compliance.errors.responsible'));
            }
            $changes['responsible_user_id'] = $r;
        }
        foreach (['due_on', 'next_review_on'] as $f) {
            if (array_key_exists($f, $input)) {
                $v = $input[$f];
                if ($v !== null && (! is_string($v) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $v))) {
                    throw ComplianceAccess::invalid($f, (string) trans('compliance.errors.date'));
                }
                $changes[$f] = $v;
            }
        }
        if (array_key_exists('notes', $input)) {
            $changes['notes'] = is_string($input['notes']) ? mb_substr($input['notes'], 0, 4000) : null;
        }
        if ($changes === []) {
            throw ComplianceAccess::invalid('responsible_user_id', (string) trans('compliance.errors.nothing_to_update'));
        }
        $before = array_intersect_key((array) $o, $changes);
        DB::transaction(function () use ($id, $changes, $before): void {
            DB::table('compliance_obligations')->where('id', $id)->update($changes);
            $this->audit->record('compliance.obligation_updated', 'ComplianceObligation', $id, $before, $changes);
        });

        return $this->show($userId, $id);
    }

    /**
     * CUM-3 · Adjunta evidencia (documento del legajo o archivo) con vigencia y reevalúa la obligación (RN-CUM-10).
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function attachEvidence(string $userId, string $id, array $input, ?UploadedFile $file): array
    {
        $this->find($userId, $id, 'compliance.obligations.attach_evidence');
        $description = is_string($input['description'] ?? null) ? trim($input['description']) : '';
        if ($description === '') {
            throw ComplianceAccess::invalid('description', (string) trans('compliance.errors.evidence_description'));
        }
        foreach (['valid_from', 'valid_until'] as $f) {
            $v = $input[$f] ?? null;
            if ($v !== null && $v !== '' && (! is_string($v) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $v))) {
                throw ComplianceAccess::invalid($f, (string) trans('compliance.errors.date'));
            }
        }
        $document = $input['document_id'] ?? null;
        if ($document !== null && (! is_string($document) || ! DB::table('documents')->where('id', $document)->whereNull('deleted_at')->exists())) {
            throw ComplianceAccess::invalid('document_id', (string) trans('compliance.errors.document'));
        }
        DB::transaction(function () use ($userId, $id, $input, $file, $description, $document): void {
            $stored = $file === null ? null : (string) $this->files->upload($file, $file->getClientOriginalName(), (string) $file->getMimeType(), null, $userId)->id;
            $evidence = (string) DB::table('compliance_evidences')->insertGetId(['tenant_id' => TenancyScope::requireTenant(), 'compliance_obligation_id' => $id,
                'document_id' => $document, 'stored_file_id' => $stored, 'description' => mb_substr($description, 0, 2000),
                'period_code' => is_string($input['period_code'] ?? null) ? mb_substr($input['period_code'], 0, 20) : null,
                'valid_from' => ($input['valid_from'] ?? '') ?: null, 'valid_until' => ($input['valid_until'] ?? '') ?: null, 'uploaded_by_user_id' => $userId]);
            $this->ledger->append('obligation:'.$id, 'obligation.evidence_attached', 'compliance_obligation', $id,
                ['evidence_id' => $evidence, 'description' => $description, 'valid_until' => ($input['valid_until'] ?? '') ?: null], 'user', $userId);
            $this->audit->record('compliance.evidence_attached', 'ComplianceObligation', $id, null, ['evidence_id' => $evidence]);
        });
        $this->evaluator->evaluateObligation($id);

        return $this->show($userId, $id);
    }

    /** @return array<string, mixed> */
    public function reevaluate(string $userId, string $id): array
    {
        $this->find($userId, $id, 'compliance.obligations.reevaluate');
        $this->evaluator->evaluateObligation($id);

        return $this->show($userId, $id);
    }

    /**
     * Evalúa todas las obligaciones de las empresas al alcance (o de una).
     *
     * @return array{evaluated: int, changed: int}
     */
    public function evaluate(string $userId, ?string $entityId): array
    {
        $entities = $this->access->entities($userId, 'compliance.obligations.reevaluate');
        if ($entityId !== null) {
            if (! in_array($entityId, $entities, true)) {
                throw ComplianceAccess::notFound();
            }
            $entities = [$entityId];
        }
        $changed = 0;
        foreach ($entities as $e) {
            $changed += $this->evaluator->evaluateEntity($e);
        }

        return ['evaluated' => count($entities), 'changed' => $changed];
    }

    /**
     * CUM-2 · Tablero: por empresa, conteo por estado y las obligaciones con su semáforo.
     *
     * @return list<array<string, mixed>>
     */
    public function board(string $userId, ?string $entityId): array
    {
        $entities = $this->access->entities($userId, 'compliance.obligations.view');
        if ($entityId !== null) {
            $entities = array_values(array_intersect($entities, [$entityId]));
        }
        $out = [];
        foreach (DB::table('legal_entities')->whereIn('id', $entities === [] ? ['00000000-0000-0000-0000-000000000000'] : $entities)->orderBy('legal_name')->get(['id', 'legal_name']) as $e) {
            $items = $this->base()->where('o.legal_entity_id', $e->id)->orderBy('o.name')->get()->map(fn (\stdClass $o): array => $this->present($o))->all();
            $counts = array_fill_keys(self::STATUSES, 0);
            foreach ($items as $i) {
                $counts[$i['status']]++;
            }
            $worst = $counts['non_compliant'] > 0 ? 'non_compliant' : ($counts['unknown'] > 0 ? 'unknown' : ($counts['at_risk'] > 0 ? 'at_risk' : 'compliant'));
            $out[] = ['legal_entity_id' => (string) $e->id, 'legal_entity_name' => (string) $e->legal_name, 'status' => $items === [] ? 'unknown' : $worst,
                'counts' => $counts, 'evaluated_at' => collect($items)->max('last_checked_at'), 'obligations' => $items];
        }

        return $out;
    }

    /**
     * CUM-3 · Calendario: vencimientos de obligaciones y de evidencias, revisiones programadas y requerimientos.
     *
     * @return list<array{date: string, kind: string, title: string, legal_entity_id: string, subject_id: string, status: string|null}>
     */
    public function calendar(string $userId, string $from, string $to): array
    {
        $entities = $this->access->entities($userId, 'compliance.obligations.view') ?: ['00000000-0000-0000-0000-000000000000'];
        $items = [];
        foreach (DB::table('compliance_obligations')->whereIn('legal_entity_id', $entities)->whereNull('deleted_at')->get() as $o) {
            foreach (['due_on' => 'obligation_due', 'next_review_on' => 'obligation_review'] as $col => $kind) {
                if ($o->{$col} !== null && (string) $o->{$col} >= $from && (string) $o->{$col} <= $to) {
                    $items[] = ['date' => (string) $o->{$col}, 'kind' => $kind, 'title' => (string) $o->name, 'legal_entity_id' => (string) $o->legal_entity_id, 'subject_id' => (string) $o->id, 'status' => (string) $o->status];
                }
            }
        }
        foreach (DB::table('compliance_evidences as v')->join('compliance_obligations as o', 'o.id', '=', 'v.compliance_obligation_id')->whereIn('o.legal_entity_id', $entities)
            ->whereNull('o.deleted_at')->whereBetween('v.valid_until', [$from, $to])->get(['v.valid_until', 'o.name', 'o.legal_entity_id', 'o.id', 'o.status']) as $v) {
            $items[] = ['date' => (string) $v->valid_until, 'kind' => 'evidence_expires', 'title' => (string) $v->name, 'legal_entity_id' => (string) $v->legal_entity_id, 'subject_id' => (string) $v->id, 'status' => (string) $v->status];
        }
        if ($this->access->has($userId, 'compliance.notices.view')) {
            foreach (DB::table('mailbox_notices')->whereIn('legal_entity_id', $entities)->whereNotIn('status', ['archived'])->whereBetween('due_on', [$from, $to])->get() as $n) {
                $items[] = ['date' => (string) $n->due_on, 'kind' => 'notice_due', 'title' => (string) ($n->subject ?? $n->notice_reference), 'legal_entity_id' => (string) $n->legal_entity_id, 'subject_id' => (string) $n->id, 'status' => (string) $n->status];
            }
        }
        usort($items, fn (array $a, array $b): int => [$a['date'], $a['title']] <=> [$b['date'], $b['title']]);

        return $items;
    }

    /**
     * CUM-5 · Indicadores calculados (agregados): dotación, cuota de discapacidad y mujeres en edad fértil por sede.
     *
     * @return list<array<string, mixed>>
     */
    public function indicators(string $userId, ?string $entityId): array
    {
        $entities = $this->access->entities($userId, 'compliance.obligations.view') ?: ['00000000-0000-0000-0000-000000000000'];
        $q = DB::table('compliance_indicators as i')->leftJoin('sites as s', 's.id', '=', 'i.site_id')->whereIn('i.legal_entity_id', $entities);
        if ($entityId !== null) {
            $q->where('i.legal_entity_id', $entityId);
        }

        return array_values($q->orderByDesc('i.period_code')->orderBy('i.indicator_code')->get(['i.*', 's.name as site_name'])
            ->map(fn (\stdClass $i): array => ['legal_entity_id' => (string) $i->legal_entity_id, 'site_id' => $i->site_id, 'site_name' => $i->site_name,
                'indicator_code' => (string) $i->indicator_code, 'period_code' => (string) $i->period_code, 'value' => (string) $i->value,
                'threshold' => $i->threshold === null ? null : (string) $i->threshold, 'explanation' => json_decode((string) $i->explanation, true), 'computed_at' => (string) $i->computed_at])->all());
    }

    /**
     * CUM-4 · Trabajadores sin cobertura de Vida Ley o, si son de puestos o sedes de riesgo, sin SCTR.
     *
     * @return array{life: list<array<string, string>>, sctr_health: list<array<string, string>>, sctr_pension: list<array<string, string>>, expiring_policies: list<array<string, string>>}
     */
    public function insuranceGaps(string $userId, string $entityId): array
    {
        if (! $this->access->reachesEntity($userId, 'compliance.obligations.view', $entityId)) {
            throw ComplianceAccess::notFound();
        }
        $today = LocalDate::string();
        $notice = (int) (app(ParameterResolver::class)->value('cumplimiento.aviso_vencimiento_dias', $entityId) ?? 15);

        return [
            'life' => $this->evaluator->uncovered($entityId, ['life'], $today, false),
            'sctr_health' => $this->evaluator->uncovered($entityId, ['risk_health'], $today, true),
            'sctr_pension' => $this->evaluator->uncovered($entityId, ['risk_pension'], $today, true),
            'expiring_policies' => array_values(DB::table('insurance_policies')->where('legal_entity_id', $entityId)->whereNull('deleted_at')->where('status', 'active')
                ->whereIn('kind', ['life', 'risk_health', 'risk_pension'])->whereNotNull('ends_on')
                ->where('ends_on', '<=', CarbonImmutable::parse($today)->addDays($notice)->toDateString())->orderBy('ends_on')
                ->get(['id', 'kind', 'insurer', 'policy_number', 'ends_on'])->map(fn (\stdClass $p): array => ['id' => (string) $p->id, 'kind' => (string) $p->kind, 'insurer' => (string) $p->insurer,
                    'policy_number' => (string) $p->policy_number, 'ends_on' => (string) $p->ends_on])->all()),
        ];
    }

    private function find(string $userId, string $id, string $permission): \stdClass
    {
        $o = $this->base()->where('o.id', $id)->first();
        if ($o === null || ! $this->access->reachesEntity($userId, $permission, (string) $o->legal_entity_id)) {
            throw ComplianceAccess::notFound();
        }

        return $o;
    }

    private function base(): Builder
    {
        return DB::table('compliance_obligations as o')->join('legal_entities as le', 'le.id', '=', 'o.legal_entity_id')
            ->leftJoin('compliance_obligation_templates as t', 't.code', '=', 'o.template_code')->leftJoin('users as u', 'u.id', '=', 'o.responsible_user_id')
            ->whereNull('o.deleted_at')->select(['o.*', 'le.legal_name', 't.legal_basis', 't.frequency', 't.evidence_hint', 'u.display_name as responsible_name']);
    }

    /** @return array<string, mixed> */
    private function present(\stdClass $o): array
    {
        return ['id' => (string) $o->id, 'legal_entity_id' => (string) $o->legal_entity_id, 'legal_entity_name' => (string) $o->legal_name, 'site_id' => $o->site_id,
            'template_code' => $o->template_code, 'obligation_key' => (string) $o->obligation_key, 'name' => (string) $o->name, 'legal_basis' => $o->legal_basis,
            'frequency' => $o->frequency, 'evidence_hint' => $o->evidence_hint, 'applies' => $o->applies === null ? null : (bool) $o->applies,
            'applicability_explanation' => $o->applicability_explanation, 'status' => (string) $o->status, 'status_explanation' => $o->status_explanation,
            'evaluation_data' => json_decode((string) ($o->evaluation_data ?? '{}'), true) ?: new \stdClass, 'missing_data' => json_decode((string) ($o->missing_data ?? '[]'), true) ?: [],
            'responsible_user_id' => $o->responsible_user_id, 'responsible_name' => $o->responsible_name, 'due_on' => $o->due_on, 'next_review_on' => $o->next_review_on,
            'notes' => $o->notes, 'last_checked_at' => $o->last_checked_at === null ? null : (string) $o->last_checked_at,
            'status_changed_at' => $o->status_changed_at === null ? null : (string) $o->status_changed_at];
    }
}
