<?php

namespace App\Modules\Recruiting\Application;

use App\Shared\Audit\AuditLogger;
use App\Shared\Exceptions\AyniException;
use App\Shared\Tenancy\TenancyScope;
use App\Shared\Time\LocalDate;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * ATS-7 · Grupos de la base de talento (manuales). Solo admiten candidatos que aceptaron quedarse en la base y siguen
 * dentro de su plazo de conservación (RN-ATS-04). Eliminar un grupo lo manda a la papelera; los candidatos no se tocan.
 */
final class TalentPools
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * @return list<array<string, mixed>>
     */
    public function list(): array
    {
        return array_values(DB::table('talent_pools')->whereNull('deleted_at')->orderBy('name')->get()->map(fn ($p) => $this->present($p))->all());
    }

    /**
     * @return array<string, mixed>
     */
    public function show(string $id): array
    {
        return $this->present($this->find($id), true);
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function create(array $input, ?string $userId): array
    {
        $data = $this->validated($input, true);

        return DB::transaction(function () use ($data, $input, $userId): array {
            $id = (string) DB::table('talent_pools')->insertGetId(['tenant_id' => TenancyScope::requireTenant(), 'is_dynamic' => false] + $data);
            if (is_array($input['candidate_ids'] ?? null)) {
                $this->addMembers($id, $input['candidate_ids'], $userId);
            }
            $this->audit->record('talent_pool.created', 'talent_pool', $id, null, $data);

            return $this->show($id);
        });
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function update(string $id, array $input, ?string $userId): array
    {
        $p = $this->find($id);
        $data = $this->validated($input, false);
        if ($data !== []) {
            DB::table('talent_pools')->where('id', $id)->update($data);
            $this->audit->record('talent_pool.updated', 'talent_pool', $id, array_intersect_key((array) $p, $data), $data);
        }

        return $this->show($id);
    }

    public function delete(string $id): void
    {
        $this->find($id);
        DB::table('talent_pools')->where('id', $id)->update(['deleted_at' => now()]);
        $this->audit->record('talent_pool.deleted', 'talent_pool', $id, null, null);
    }

    /**
     * @param  array<int, mixed>  $candidateIds
     * @return array<string, mixed>
     */
    public function addMembers(string $id, array $candidateIds, ?string $userId): array
    {
        $this->find($id);
        $ids = array_values(array_unique(array_filter($candidateIds, fn ($v) => is_string($v) && preg_match('/^[0-9a-f-]{36}$/i', $v) === 1)));
        if ($ids === [] || count($ids) > 200) {
            throw ValidationException::withMessages(['candidate_ids' => [(string) trans('validation.array', ['attribute' => 'candidate_ids'])]]);
        }
        $eligible = DB::table('candidates')->whereIn('id', $ids)->whereNull('deleted_at')->whereNull('anonymized_at')->where('talent_pool_opt_in', true)
            ->where(fn ($w) => $w->whereNull('retention_until')->orWhere('retention_until', '>=', LocalDate::string()))->pluck('id')->map(fn ($v) => (string) $v)->all();
        if (count($eligible) !== count($ids)) {
            // Quien no aceptó la base de talento o venció su plazo no se agrega.
            throw new AyniException('candidate_not_in_talent_base', 422, (string) trans('recruiting.talent.not_eligible'), [], ['candidate_ids' => array_values(array_diff($ids, $eligible))]);
        }
        foreach ($eligible as $candidateId) {
            DB::table('talent_pool_members')->insertOrIgnore(['tenant_id' => TenancyScope::requireTenant(), 'talent_pool_id' => $id,
                'candidate_id' => $candidateId, 'added_by_user_id' => $userId]);
        }

        return $this->show($id);
    }

    /**
     * @return array<string, mixed>
     */
    public function removeMember(string $id, string $candidateId): array
    {
        $this->find($id);
        DB::table('talent_pool_members')->where('talent_pool_id', $id)->where('candidate_id', $candidateId)->delete();

        return $this->show($id);
    }

    /**
     * @return array<string, mixed>
     */
    private function present(\stdClass $p, bool $withMembers = false): array
    {
        $members = DB::table('talent_pool_members AS m')->join('candidates AS c', 'c.id', '=', 'm.candidate_id')->where('m.talent_pool_id', $p->id)
            ->whereNull('c.deleted_at')->whereNull('c.anonymized_at');
        $out = ['id' => (string) $p->id, 'name' => (string) $p->name, 'description' => $p->description, 'members' => (clone $members)->count(),
            'created_at' => $p->created_at === null ? null : CarbonImmutable::parse((string) $p->created_at)->toIso8601String(),
            'updated_at' => $p->updated_at === null ? null : CarbonImmutable::parse((string) $p->updated_at)->toIso8601String()];
        $out['candidate_ids'] = $withMembers ? array_values($members->pluck('c.id')->map(fn ($v) => (string) $v)->all()) : [];

        return $out;
    }

    private function find(string $id): \stdClass
    {
        $p = preg_match('/^[0-9a-f-]{36}$/i', $id) === 1 ? DB::table('talent_pools')->where('id', $id)->whereNull('deleted_at')->first() : null;
        if ($p === null) {
            throw new AyniException('not_found', 404, (string) trans('errors.not_found'));
        }

        return $p;
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function validated(array $input, bool $creating): array
    {
        $out = [];
        if ($creating || array_key_exists('name', $input)) {
            $name = is_string($input['name'] ?? null) ? trim((string) $input['name']) : '';
            if ($name === '' || mb_strlen($name) > 120) {
                throw ValidationException::withMessages(['name' => [(string) trans('validation.required', ['attribute' => 'name'])]]);
            }
            $out['name'] = $name;
        }
        if (array_key_exists('description', $input)) {
            $d = $input['description'];
            if ($d !== null && (! is_string($d) || mb_strlen($d) > 1000)) {
                throw ValidationException::withMessages(['description' => [(string) trans('validation.string', ['attribute' => 'description'])]]);
            }
            $out['description'] = $d;
        }

        return $out;
    }
}
