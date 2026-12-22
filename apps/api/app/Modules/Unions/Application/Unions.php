<?php

namespace App\Modules\Unions\Application;

use App\Modules\Unions\Application\UnionAccess as Access;
use App\Shared\Audit\AuditLogger;
use App\Shared\Tenancy\TenancyScope;
use App\Shared\Time\LocalDate;
use Brick\Math\BigDecimal;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * SIN-1 · Sindicatos de una empresa: registro, cuota (fija o porcentaje) y archivo. Los sindicatos no son dato
 * sensible; quiénes están afiliados sí (UnionMemberships). La junta directiva son las afiliaciones marcadas como
 * representantes y solo se muestra con el permiso de afiliación.
 */
final class Unions
{
    public function __construct(private readonly Access $access, private readonly AuditLogger $audit) {}

    /**
     * @param  array<string, mixed>  $filters
     * @return list<array<string, mixed>>
     */
    public function list(string $userId, array $filters): array
    {
        $q = $this->base()->whereIn('n.legal_entity_id', $this->access->entities($userId, 'unions.unions.view') ?: ['00000000-0000-0000-0000-000000000000']);
        if (is_string($filters['legal_entity_id'] ?? null) && $filters['legal_entity_id'] !== '') {
            $q->where('n.legal_entity_id', $filters['legal_entity_id']);
        }
        if (is_string($filters['status'] ?? null) && $filters['status'] !== '') {
            $q->where('n.status', $filters['status']);
        }

        return array_values($q->orderBy('n.name')->get()->map(fn (\stdClass $n): array => $this->present($n, false, $userId))->all());
    }

    /** @return array<string, mixed> */
    public function show(string $userId, string $id): array
    {
        return $this->present($this->find($userId, $id, 'unions.unions.view'), true, $userId);
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function create(string $userId, array $input): array
    {
        $entity = is_string($input['legal_entity_id'] ?? null) ? $input['legal_entity_id'] : '';
        if ($entity === '' || ! DB::table('legal_entities')->where('id', $entity)->whereNull('deleted_at')->exists()) {
            throw Access::invalid('legal_entity_id', (string) trans('unions.errors.legal_entity'));
        }
        if (! $this->access->reachesEntity($userId, 'unions.unions.create', $entity)) {
            throw Access::notFound();
        }
        $values = $this->values($input, true);
        $id = DB::transaction(function () use ($entity, $values): string {
            $id = (string) DB::table('unions')->insertGetId(['tenant_id' => TenancyScope::requireTenant(), 'legal_entity_id' => $entity, 'status' => 'active'] + $values);
            $this->audit->record('unions.union_created', 'Union', $id, null, $values);

            return $id;
        });

        return $this->show($userId, $id);
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function update(string $userId, string $id, array $input): array
    {
        $n = $this->find($userId, $id, 'unions.unions.update');
        if ((string) $n->status !== 'active') {
            throw Access::conflict('invalid_transition', (string) trans('unions.errors.archived'));
        }
        $merged = array_merge(['name' => $n->name, 'registry_number' => $n->registry_number, 'kind' => $n->kind, 'dues_calculation' => $n->dues_calculation,
            'dues_amount' => $n->dues_amount, 'dues_percentage' => $n->dues_percentage, 'currency' => $n->currency, 'dues_concept_id' => $n->dues_concept_id], $input);
        $values = $this->values($merged, false);
        DB::transaction(function () use ($id, $values, $n): void {
            DB::table('unions')->where('id', $id)->update($values);
            $this->audit->record('unions.union_updated', 'Union', $id, array_intersect_key((array) $n, $values), $values);
        });

        return $this->show($userId, $id);
    }

    /** @return array<string, mixed> */
    public function archive(string $userId, string $id): array
    {
        $n = $this->find($userId, $id, 'unions.unions.archive');
        if ((string) $n->status !== 'active') {
            throw Access::conflict('invalid_transition', (string) trans('unions.errors.archived'));
        }
        $today = LocalDate::string();
        if (DB::table('union_memberships')->where('union_id', $id)->whereNull('deleted_at')->where(fn ($q) => $q->whereNull('valid_to')->orWhere('valid_to', '>=', $today))->exists()) {
            throw Access::conflict('union_has_members', (string) trans('unions.errors.has_members'));
        }
        DB::transaction(function () use ($id): void {
            DB::table('unions')->where('id', $id)->update(['status' => 'inactive']);
            $this->audit->record('unions.union_archived', 'Union', $id, ['status' => 'active'], ['status' => 'inactive']);
        });

        return $this->show($userId, $id);
    }

    /**
     * @param  array<string, mixed>  $in
     * @return array<string, mixed>
     */
    private function values(array $in, bool $creating): array
    {
        $name = is_string($in['name'] ?? null) ? trim($in['name']) : '';
        if ($name === '') {
            throw Access::invalid('name', (string) trans('unions.errors.name'));
        }
        $kind = $in['kind'] ?? 'company';
        if (! in_array($kind, ['company', 'industry', 'federation'], true)) {
            throw Access::invalid('kind', (string) trans('unions.errors.kind'));
        }
        $calc = $in['dues_calculation'] ?? 'fixed';
        if (! in_array($calc, ['fixed', 'percentage'], true)) {
            throw Access::invalid('dues_calculation', (string) trans('unions.errors.dues'));
        }
        $amount = $this->decimal($in['dues_amount'] ?? null, 'dues_amount');
        $pct = $this->decimal($in['dues_percentage'] ?? null, 'dues_percentage');
        if ($calc === 'percentage' && ($pct === null || BigDecimal::of($pct)->isGreaterThan(100))) {
            throw Access::invalid('dues_percentage', (string) trans('unions.errors.dues'));
        }
        $currency = $in['currency'] ?? null;
        if ($calc === 'fixed' && $amount !== null && (! is_string($currency) || preg_match('/^[A-Z]{3}$/', $currency) !== 1)) {
            throw Access::invalid('currency', (string) trans('unions.errors.currency'));
        }
        $concept = $in['dues_concept_id'] ?? null;
        if ($concept !== null && (! is_string($concept) || ! DB::table('payroll_concepts')->where('id', $concept)->whereNull('deleted_at')->exists())) {
            throw Access::invalid('dues_concept_id', (string) trans('unions.errors.concept'));
        }

        return ['name' => mb_substr($name, 0, 200), 'registry_number' => is_string($in['registry_number'] ?? null) ? mb_substr(trim($in['registry_number']), 0, 60) : null,
            'kind' => $kind, 'dues_calculation' => $calc, 'dues_amount' => $calc === 'fixed' ? $amount : null, 'dues_percentage' => $calc === 'percentage' ? $pct : null,
            'currency' => $calc === 'fixed' ? $currency : null, 'dues_concept_id' => $concept];
    }

    private function decimal(mixed $v, string $field): ?string
    {
        if ($v === null || $v === '') {
            return null;
        }
        if (is_array($v)) {
            $v = $v['amount'] ?? null;
        }
        if (! is_numeric($v) || (float) $v < 0) {
            throw Access::invalid($field, (string) trans('unions.errors.dues'));
        }

        return (string) BigDecimal::of((string) $v);
    }

    public function find(string $userId, string $id, string $permission): \stdClass
    {
        $n = $this->base()->where('n.id', $id)->first();
        if ($n === null || ! $this->access->reachesEntity($userId, $permission, (string) $n->legal_entity_id)) {
            throw Access::notFound();
        }

        return $n;
    }

    private function base(): Builder
    {
        return DB::table('unions as n')->join('legal_entities as le', 'le.id', '=', 'n.legal_entity_id')->whereNull('n.deleted_at')->select(['n.*', 'le.legal_name']);
    }

    /** @return array<string, mixed> */
    private function present(\stdClass $n, bool $detail, string $userId): array
    {
        $out = ['id' => (string) $n->id, 'legal_entity_id' => (string) $n->legal_entity_id, 'legal_entity_name' => (string) $n->legal_name, 'name' => (string) $n->name,
            'registry_number' => $n->registry_number, 'kind' => (string) $n->kind, 'dues_calculation' => (string) $n->dues_calculation,
            'dues_amount' => $n->dues_amount === null ? null : ['amount' => (string) $n->dues_amount, 'currency' => (string) $n->currency],
            'dues_percentage' => $n->dues_percentage === null ? null : (string) $n->dues_percentage, 'dues_concept_id' => $n->dues_concept_id, 'status' => (string) $n->status,
            'allowed_actions' => (string) $n->status === 'active' ? ['update', 'archive'] : []];
        if ($detail) {
            $out['agreements'] = DB::table('collective_agreements')->where('union_id', $n->id)->whereNull('deleted_at')->orderByDesc('valid_from')
                ->get(['id', 'title', 'status', 'valid_from', 'valid_to'])->map(fn (\stdClass $a): array => (array) $a)->all();
        }

        return $out;
    }
}
