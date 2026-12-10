<?php

namespace App\Modules\Recognitions\Application;

use App\Modules\Recognitions\Domain\RecognitionCatalogStateMachine as M;
use App\Shared\Audit\AuditLogger;
use App\Shared\Exceptions\AyniException;
use App\Shared\Tenancy\TenancyScope;
use Illuminate\Support\Facades\DB;

/**
 * REC-1 · Valores de la empresa e insignias. Cada organización define su propio conjunto; cada insignia pertenece a
 * un valor. Activar y desactivar son acciones que no borran el historial: los reconocimientos ya dados conservan su
 * valor e insignia.
 */
final class RecognitionCatalog
{
    private M $machine;

    public function __construct(private readonly AuditLogger $audit)
    {
        $this->machine = new M;
    }

    /**
     * @param  array<string, string>  $filters
     * @return list<array<string, mixed>>
     */
    public function values(array $filters): array
    {
        $q = DB::table('company_values')->whereNull('deleted_at');
        if (($filters['status'] ?? 'active') !== 'all') {
            $q->where('status', $filters['status'] ?? 'active');
        }
        if (isset($filters['q'])) {
            $q->where('name', 'ilike', '%'.$filters['q'].'%');
        }

        return array_values($q->orderBy('sort_order')->orderBy('name')->get()->map(fn (\stdClass $v): array => $this->presentValue($v))->all());
    }

    /**
     * @param  array<string, mixed>  $in
     * @return array<string, mixed>
     */
    public function saveValue(?string $id, array $in): array
    {
        $current = $id === null ? null : $this->find('company_values', $id);
        if ($current !== null) {
            $this->machine->getNextState((string) $current->status, M::UPDATE);
        }
        $row = [];
        if ($current === null || array_key_exists('name', $in)) {
            $row['name'] = $this->required($in['name'] ?? null, 'name');
        }
        foreach (['description', 'icon'] as $k) {
            if (array_key_exists($k, $in)) {
                $row[$k] = is_string($in[$k]) && trim($in[$k]) !== '' ? trim($in[$k]) : null;
            }
        }
        if (array_key_exists('sort_order', $in)) {
            if (! is_int($in['sort_order'])) {
                throw self::invalid('sort_order', (string) trans('recognitions.catalog.sort_order_invalid'));
            }
            $row['sort_order'] = $in['sort_order'];
        }
        if ($id === null) {
            $id = (string) DB::table('company_values')->insertGetId(['tenant_id' => TenancyScope::requireTenant(), 'status' => 'active'] + $row);
            $this->audit->record('company_value.created', 'company_value', $id, null, $row);
        } else {
            DB::table('company_values')->where('id', $id)->update($row);
            $this->audit->record('company_value.updated', 'company_value', $id, (array) $current, $row);
        }

        return $this->presentValue($this->find('company_values', $id));
    }

    /**
     * @return array<string, mixed>
     */
    public function transitionValue(string $id, string $action): array
    {
        $v = $this->find('company_values', $id);
        $to = $this->machine->getNextState((string) $v->status, $action);
        DB::table('company_values')->where('id', $id)->update(['status' => $to]);
        $this->audit->record('company_value.'.$action.'d', 'company_value', $id, ['status' => $v->status], ['status' => $to]);

        return $this->presentValue($this->find('company_values', $id));
    }

    /**
     * @param  array<string, string>  $filters
     * @return list<array<string, mixed>>
     */
    public function badges(array $filters): array
    {
        $q = DB::table('recognition_badges')->whereNull('deleted_at');
        if (($filters['status'] ?? 'active') !== 'all') {
            $q->where('status', $filters['status'] ?? 'active');
        }
        if (isset($filters['company_value_id'])) {
            $q->where('company_value_id', $filters['company_value_id']);
        }
        if (isset($filters['q'])) {
            $q->where('name', 'ilike', '%'.$filters['q'].'%');
        }

        return array_values($q->orderBy('name')->get()->map(fn (\stdClass $b): array => $this->presentBadge($b))->all());
    }

    /**
     * @param  array<string, mixed>  $in
     * @return array<string, mixed>
     */
    public function saveBadge(?string $id, array $in): array
    {
        $current = $id === null ? null : $this->find('recognition_badges', $id);
        if ($current !== null) {
            $this->machine->getNextState((string) $current->status, M::UPDATE);
        }
        $row = [];
        if ($current === null || array_key_exists('name', $in)) {
            $row['name'] = $this->required($in['name'] ?? null, 'name');
        }
        if ($current === null || array_key_exists('company_value_id', $in)) {
            $value = is_string($in['company_value_id'] ?? null) && preg_match('/^[0-9a-f-]{36}$/i', $in['company_value_id']) === 1
                ? DB::table('company_values')->where('id', $in['company_value_id'])->whereNull('deleted_at')->first() : null;
            if ($value === null || (string) $value->status !== 'active') {
                throw self::invalid('company_value_id', (string) trans('recognitions.catalog.value_required'));
            }
            $row['company_value_id'] = (string) $value->id;
        }
        foreach (['description', 'icon'] as $k) {
            if (array_key_exists($k, $in)) {
                $row[$k] = is_string($in[$k]) && trim($in[$k]) !== '' ? trim($in[$k]) : null;
            }
        }
        if ($id === null) {
            $id = (string) DB::table('recognition_badges')->insertGetId(['tenant_id' => TenancyScope::requireTenant(), 'status' => 'active'] + $row);
            $this->audit->record('recognition_badge.created', 'recognition_badge', $id, null, $row);
        } else {
            DB::table('recognition_badges')->where('id', $id)->update($row);
            $this->audit->record('recognition_badge.updated', 'recognition_badge', $id, (array) $current, $row);
        }

        return $this->presentBadge($this->find('recognition_badges', $id));
    }

    /**
     * @return array<string, mixed>
     */
    public function transitionBadge(string $id, string $action): array
    {
        $b = $this->find('recognition_badges', $id);
        $to = $this->machine->getNextState((string) $b->status, $action);
        DB::table('recognition_badges')->where('id', $id)->update(['status' => $to]);
        $this->audit->record('recognition_badge.'.$action.'d', 'recognition_badge', $id, ['status' => $b->status], ['status' => $to]);

        return $this->presentBadge($this->find('recognition_badges', $id));
    }

    /**
     * @return array<string, mixed>
     */
    public function presentValue(\stdClass $v): array
    {
        $badges = DB::table('recognition_badges')->where('company_value_id', $v->id)->whereNull('deleted_at')->orderBy('name')->get();

        return [
            'id' => (string) $v->id, 'name' => (string) $v->name, 'description' => $v->description, 'icon' => $v->icon, 'sort_order' => (int) $v->sort_order,
            'status' => (string) $v->status,
            'badges' => array_values($badges->map(fn (\stdClass $b): array => ['id' => (string) $b->id, 'name' => (string) $b->name, 'icon' => $b->icon, 'status' => (string) $b->status])->all()),
            'recognitions_count' => DB::table('recognitions')->where('company_value_id', $v->id)->whereNull('deleted_at')->count(),
            'allowed_actions' => array_values(array_diff($this->machine->allowedActions((string) $v->status), [M::UPDATE])),
            'created_at' => $v->created_at, 'updated_at' => $v->updated_at,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function presentBadge(\stdClass $b): array
    {
        return [
            'id' => (string) $b->id, 'name' => (string) $b->name, 'description' => $b->description, 'icon' => $b->icon,
            'company_value_id' => (string) $b->company_value_id, 'company_value_name' => DB::table('company_values')->where('id', $b->company_value_id)->value('name'),
            'status' => (string) $b->status,
            'allowed_actions' => array_values(array_diff($this->machine->allowedActions((string) $b->status), [M::UPDATE])),
            'created_at' => $b->created_at, 'updated_at' => $b->updated_at,
        ];
    }

    private function find(string $table, string $id): \stdClass
    {
        $row = preg_match('/^[0-9a-f-]{36}$/i', $id) === 1 ? DB::table($table)->where('id', $id)->whereNull('deleted_at')->first() : null;
        if ($row === null) {
            throw new AyniException('not_found', 404, (string) trans('errors.not_found'));
        }

        return $row;
    }

    private function required(mixed $v, string $field): string
    {
        if (! is_string($v) || trim($v) === '') {
            throw self::invalid($field, (string) trans('recognitions.catalog.name_required'));
        }

        return trim($v);
    }

    public static function invalid(string $field, string $message): AyniException
    {
        return new AyniException('validation_failed', 422, $message, [['field' => $field, 'rule' => 'invalid', 'message' => $message]]);
    }
}
