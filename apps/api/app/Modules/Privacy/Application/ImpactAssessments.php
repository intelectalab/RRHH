<?php

namespace App\Modules\Privacy\Application;

use App\Modules\Privacy\Application\PrivacyAccess as Access;
use App\Modules\Privacy\Application\Support as S;
use App\Modules\Privacy\Domain\ImpactAssessmentStateMachine as Machine;
use App\Shared\Audit\AuditLogger;
use App\Shared\Tenancy\TenancyScope;
use App\Shared\Time\LocalDate;
use Illuminate\Support\Facades\DB;

/**
 * PRI-5 · Evaluaciones de impacto en la protección de datos: versionadas y con responsable. La marcación facial y la
 * detección de vida solo se activan con una evaluación biométrica aprobada (ASI-3 consulta el estado «approved»);
 * aprobar una versión nueva deja desactualizada la anterior, sin que haya un momento sin evaluación aprobada.
 */
final class ImpactAssessments
{
    public const KINDS = ['biometric', 'ai_profiling', 'large_scale', 'sensitive_data', 'cross_border', 'other'];

    public function __construct(private readonly AuditLogger $audit, private readonly Machine $machine) {}

    /**
     * @param  array<string, string>  $filters
     * @return list<array<string, mixed>>
     */
    public function list(array $filters): array
    {
        $q = DB::table('impact_assessments')->whereNull('deleted_at');
        foreach (['status', 'processing_kind', 'legal_entity_id'] as $f) {
            if (($filters[$f] ?? '') !== '') {
                $q->where($f, $filters[$f]);
            }
        }
        if (($filters['current'] ?? '') === 'true') {
            $q->where('status', '<>', 'outdated');
        }

        return array_values($q->orderBy('title')->orderByDesc('version')->get()->map(fn (\stdClass $a): array => $this->present($a, false))->all());
    }

    /** @return array<string, mixed> */
    public function show(string $id): array
    {
        return $this->present($this->find($id), true);
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function create(string $userId, array $input): array
    {
        $values = $this->values($input, $userId);
        $id = DB::transaction(function () use ($values): string {
            $id = (string) DB::table('impact_assessments')->insertGetId(['tenant_id' => TenancyScope::requireTenant(), 'status' => 'draft', 'version' => 1] + $values);
            $this->audit->record('privacy.impact_assessment_created', 'ImpactAssessment', $id, null, $values);

            return $id;
        });

        return $this->show($id);
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function update(string $id, array $input): array
    {
        $a = $this->find($id);
        $this->machine->getNextState((string) $a->status, Machine::UPDATE);
        $merged = array_merge(['legal_entity_id' => $a->legal_entity_id, 'title' => $a->title, 'processing_kind' => $a->processing_kind,
            'description' => $a->description, 'risks' => $a->risks === null ? null : json_decode((string) $a->risks, true),
            'mitigations' => $a->mitigations === null ? null : json_decode((string) $a->mitigations, true), 'conclusion' => $a->conclusion,
            'next_review_on' => S::date($a->next_review_on), 'related_feature' => $a->related_feature, 'owner_user_id' => $a->owner_user_id,
            'document_id' => $a->document_id], $input);
        $values = $this->values($merged, null);
        DB::transaction(function () use ($id, $a, $values): void {
            DB::table('impact_assessments')->where('id', $id)->update($values);
            $this->audit->record('privacy.impact_assessment_updated', 'ImpactAssessment', $id, ['title' => $a->title], $values);
        });

        return $this->show($id);
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function act(string $userId, string $id, string $action, array $input): array
    {
        $a = $this->find($id);
        $next = $this->machine->getNextState((string) $a->status, $action);
        $values = ['status' => $next];
        if ($action === Machine::SUBMIT) {
            if ($a->owner_user_id === null || $a->conclusion === null || $a->risks === null) {
                throw Access::invalid('owner_user_id', (string) trans('privacy.errors.assessment_incomplete'));
            }
            $values['submitted_at'] = now();
        } elseif ($action === Machine::APPROVE) {
            $values += ['approved_by_user_id' => $userId, 'approved_on' => LocalDate::string(), 'rejection_reason' => null];
        } elseif ($action === Machine::REJECT) {
            $values['rejection_reason'] = S::text($input, 'reason', true, 2000);
        }
        DB::transaction(function () use ($id, $a, $values, $action): void {
            DB::table('impact_assessments')->where('id', $id)->update($values);
            if ($action === Machine::APPROVE && $a->previous_assessment_id !== null) {
                $this->outdatePrevious((string) $a->previous_assessment_id);
            }
            $this->audit->record('privacy.impact_assessment_'.$action, 'ImpactAssessment', $id, ['status' => $a->status], $values);
        });

        return $this->show($id);
    }

    /** @return array<string, mixed> */
    public function newVersion(string $userId, string $id): array
    {
        $a = $this->find($id);
        $this->machine->getNextState((string) $a->status, Machine::NEW_VERSION);
        if (DB::table('impact_assessments')->whereNull('deleted_at')->where('previous_assessment_id', $id)->exists()) {
            throw Access::conflict('version_exists', (string) trans('privacy.errors.assessment_version_exists'));
        }
        $newId = DB::transaction(function () use ($a, $userId): string {
            $copy = ['tenant_id' => TenancyScope::requireTenant(), 'legal_entity_id' => $a->legal_entity_id, 'title' => $a->title,
                'processing_kind' => $a->processing_kind, 'description' => $a->description, 'risks' => $a->risks, 'mitigations' => $a->mitigations,
                'conclusion' => $a->conclusion, 'next_review_on' => $a->next_review_on, 'related_feature' => $a->related_feature,
                'document_id' => $a->document_id, 'owner_user_id' => $a->owner_user_id ?? $userId, 'status' => 'draft',
                'version' => (int) $a->version + 1, 'previous_assessment_id' => $a->id];
            $newId = (string) DB::table('impact_assessments')->insertGetId($copy);
            $this->audit->record('privacy.impact_assessment_versioned', 'ImpactAssessment', $newId, null, ['previous_assessment_id' => $a->id, 'version' => $copy['version']]);

            return $newId;
        });

        return $this->show($newId);
    }

    /** Desactualiza las versiones anteriores aprobadas de la cadena (una rechazada en medio no corta la cadena). */
    private function outdatePrevious(string $previousId): void
    {
        $cursor = $previousId;
        for ($i = 0; $cursor !== null && $i < 50; $i++) {
            $p = DB::table('impact_assessments')->where('id', $cursor)->first();
            if ($p === null) {
                break;
            }
            if ($this->machine->can((string) $p->status, Machine::OUTDATE)) {
                DB::table('impact_assessments')->where('id', $cursor)->update(['status' => 'outdated']);
                $this->audit->record('privacy.impact_assessment_outdated', 'ImpactAssessment', (string) $cursor, ['status' => $p->status], ['status' => 'outdated']);
            }
            $cursor = $p->previous_assessment_id === null ? null : (string) $p->previous_assessment_id;
        }
    }

    private function find(string $id): \stdClass
    {
        $a = DB::table('impact_assessments')->where('id', $id)->whereNull('deleted_at')->first();
        if ($a === null) {
            throw Access::notFound();
        }

        return $a;
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function values(array $input, ?string $defaultOwner): array
    {
        $entity = S::uuid($input, 'legal_entity_id');
        if ($entity !== null && ! DB::table('legal_entities')->where('id', $entity)->whereNull('deleted_at')->exists()) {
            throw Access::invalid('legal_entity_id', (string) trans('privacy.errors.legal_entity'));
        }
        $owner = S::uuid($input, 'owner_user_id') ?? $defaultOwner;
        if ($owner !== null && ! DB::table('users')->where('id', $owner)->whereNull('deleted_at')->exists()) {
            throw Access::invalid('owner_user_id', (string) trans('privacy.errors.user'));
        }
        $doc = S::uuid($input, 'document_id');
        if ($doc !== null && ! DB::table('documents')->where('id', $doc)->whereNull('deleted_at')->exists()) {
            throw Access::invalid('document_id', (string) trans('privacy.errors.document'));
        }

        return ['legal_entity_id' => $entity, 'title' => (string) S::text($input, 'title', true, 200),
            'processing_kind' => (string) S::choice($input, 'processing_kind', self::KINDS, true), 'description' => S::text($input, 'description', false, 10000),
            'risks' => $this->jsonList($input, 'risks'), 'mitigations' => $this->jsonList($input, 'mitigations'),
            'conclusion' => S::text($input, 'conclusion', false, 5000), 'next_review_on' => S::dateInput($input, 'next_review_on'),
            'related_feature' => S::text($input, 'related_feature', false, 100), 'owner_user_id' => $owner, 'document_id' => $doc];
    }

    /** @param  array<string, mixed>  $input */
    private function jsonList(array $input, string $key): ?string
    {
        $v = $input[$key] ?? null;
        if ($v === null) {
            return null;
        }
        if (! is_array($v) || ! array_is_list($v)) {
            throw Access::invalid($key, (string) trans('privacy.errors.invalid', ['field' => $key]));
        }
        foreach ($v as $item) {
            if (! is_array($item) && ! is_string($item)) {
                throw Access::invalid($key, (string) trans('privacy.errors.invalid', ['field' => $key]));
            }
        }

        return json_encode($v, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }

    /** @return array<string, mixed> */
    private function present(\stdClass $a, bool $full): array
    {
        $out = ['id' => (string) $a->id, 'legal_entity_id' => $a->legal_entity_id === null ? null : (string) $a->legal_entity_id, 'title' => $a->title,
            'processing_kind' => $a->processing_kind, 'version' => (int) $a->version,
            'previous_assessment_id' => $a->previous_assessment_id === null ? null : (string) $a->previous_assessment_id,
            'owner_user_id' => $a->owner_user_id === null ? null : (string) $a->owner_user_id, 'status' => $a->status,
            'submitted_at' => S::iso($a->submitted_at), 'approved_by_user_id' => $a->approved_by_user_id === null ? null : (string) $a->approved_by_user_id,
            'approved_on' => S::date($a->approved_on), 'next_review_on' => S::date($a->next_review_on), 'rejection_reason' => $a->rejection_reason,
            'related_feature' => $a->related_feature,
            'allowed_actions' => array_values(array_map(fn (string $x): string => str_replace('_', '-', $x),
                array_diff($this->machine->allowedActions((string) $a->status), [Machine::UPDATE, Machine::OUTDATE]))),
            'created_at' => S::iso($a->created_at), 'updated_at' => S::iso($a->updated_at)];
        if ($full) {
            $out += ['description' => $a->description, 'risks' => $a->risks === null ? null : json_decode((string) $a->risks, true),
                'mitigations' => $a->mitigations === null ? null : json_decode((string) $a->mitigations, true), 'conclusion' => $a->conclusion,
                'document_id' => $a->document_id === null ? null : (string) $a->document_id,
                'versions' => $this->chain($a)];
        }

        return $out;
    }

    /** @return list<array{id: string, version: int, status: string}> */
    private function chain(\stdClass $a): array
    {
        $out = [];
        $cursor = $a;
        for ($i = 0; $cursor !== null && $i < 50; $i++) {
            $out[] = ['id' => (string) $cursor->id, 'version' => (int) $cursor->version, 'status' => (string) $cursor->status];
            $cursor = $cursor->previous_assessment_id === null ? null : DB::table('impact_assessments')->where('id', $cursor->previous_assessment_id)->first();
        }
        $next = DB::table('impact_assessments')->whereNull('deleted_at')->where('previous_assessment_id', $a->id)->first();
        if ($next !== null) {
            array_unshift($out, ['id' => (string) $next->id, 'version' => (int) $next->version, 'status' => (string) $next->status]);
        }

        return $out;
    }
}
