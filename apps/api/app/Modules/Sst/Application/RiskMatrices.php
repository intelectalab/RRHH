<?php

namespace App\Modules\Sst\Application;

use App\Modules\Sst\Domain\RiskMatrixStateMachine as M;
use App\Shared\Audit\AuditLogger;
use App\Shared\Tenancy\TenancyScope;
use App\Shared\Time\LocalDate;
use Illuminate\Support\Facades\DB;

/**
 * SST-2 · Matriz IPERC (identificación de peligros, evaluación de riesgos y controles) por empresa, sede o unidad, con
 * filas por actividad y puesto, nivel de riesgo calculado con la metodología configurada y versiones.
 *
 * - El índice es probabilidad × severidad y el nivel sale de sst.iperc_niveles («tope:nivel»); los máximos de cada
 *   índice son parámetros (regla 4). La metodología usada queda guardada en la versión aprobada.
 * - Solo se edita el borrador. Aprobar una versión reemplaza a la aprobada anterior, que se conserva (regla 2).
 * - Cada fila puede indicar el EPP requerido, que alimenta la matriz de EPP por puesto (ACT-4).
 */
final class RiskMatrices
{
    public const LEVELS = ['trivial', 'tolerable', 'moderate', 'important', 'intolerable'];

    private M $machine;

    public function __construct(private readonly SstSupport $support, private readonly AuditLogger $audit)
    {
        $this->machine = new M;
    }

    /**
     * @param  array<string, string>  $filters
     * @return list<array<string, mixed>>
     */
    public function list(array $filters): array
    {
        $q = DB::table('risk_matrices')->whereNull('deleted_at');
        foreach (['legal_entity_id', 'site_id', 'org_unit_id', 'status'] as $f) {
            if (isset($filters[$f])) {
                $q->where($f, $filters[$f]);
            }
        }
        if (! isset($filters['status']) && ($filters['include_superseded'] ?? null) !== 'true') {
            $q->where('status', '!=', 'superseded');
        }

        return array_values($q->orderBy('title')->orderByDesc('version')->get()->map(fn (\stdClass $m): array => $this->present($m, false))->all());
    }

    /**
     * @return array<string, mixed>
     */
    public function show(string $id): array
    {
        return $this->present($this->find($id), true);
    }

    /**
     * Versiones de la misma matriz (la actual y las anteriores).
     *
     * @return list<array<string, mixed>>
     */
    public function versions(string $id): array
    {
        $m = $this->find($id);
        $chain = [];
        $cur = $m;
        while ($cur !== null) {
            $chain[] = $this->present($cur, false);
            $cur = $cur->replaces_matrix_id === null ? null : DB::table('risk_matrices')->where('id', $cur->replaces_matrix_id)->first();
        }
        $next = DB::table('risk_matrices')->where('replaces_matrix_id', $m->id)->whereNull('deleted_at')->first();
        while ($next !== null) {
            array_unshift($chain, $this->present($next, false));
            $next = DB::table('risk_matrices')->where('replaces_matrix_id', $next->id)->whereNull('deleted_at')->first();
        }

        return $chain;
    }

    /**
     * @param  array<string, mixed>  $in
     * @return array<string, mixed>
     */
    public function create(array $in, string $userId): array
    {
        $row = [
            'legal_entity_id' => (string) SstSupport::ref('legal_entities', $in['legal_entity_id'] ?? null, 'legal_entity_id', true),
            'site_id' => SstSupport::ref('sites', $in['site_id'] ?? null, 'site_id'),
            'org_unit_id' => SstSupport::ref('org_units', $in['org_unit_id'] ?? null, 'org_unit_id'),
            'title' => (string) SstSupport::text($in, 'title', true, 300),
        ];
        $items = $this->items($in['items'] ?? [], (string) $row['legal_entity_id']);

        return DB::transaction(function () use ($row, $items): array {
            $id = (string) DB::table('risk_matrices')->insertGetId(['tenant_id' => TenancyScope::requireTenant(), 'version' => 1, 'status' => 'draft'] + $row);
            $this->writeItems($id, $items);
            $this->audit->record('risk_matrix.created', 'risk_matrix', $id, null, $row + ['items' => count($items)]);

            return $this->show($id);
        });
    }

    /**
     * Edita el borrador (título y filas).
     *
     * @param  array<string, mixed>  $in
     * @return array<string, mixed>
     */
    public function update(string $id, array $in): array
    {
        $m = $this->find($id);
        $this->machine->getNextState((string) $m->status, M::UPDATE);
        $row = [];
        if (array_key_exists('title', $in)) {
            $row['title'] = SstSupport::text($in, 'title', true, 300);
        }
        $items = array_key_exists('items', $in) ? $this->items($in['items'], (string) $m->legal_entity_id) : null;

        return DB::transaction(function () use ($id, $m, $row, $items): array {
            if ($row !== []) {
                DB::table('risk_matrices')->where('id', $id)->update($row);
            }
            if ($items !== null) {
                DB::table('risk_matrix_items')->where('risk_matrix_id', $id)->delete();
                $this->writeItems($id, $items);
            }
            $this->audit->record('risk_matrix.updated', 'risk_matrix', $id, ['title' => $m->title], $row + ['items' => $items === null ? null : count($items)]);

            return $this->show($id);
        });
    }

    /**
     * Aprueba el borrador y reemplaza la versión aprobada anterior (que se conserva).
     *
     * @return array<string, mixed>
     */
    public function approve(string $id, string $userId): array
    {
        $m = $this->find($id);
        $to = $this->machine->getNextState((string) $m->status, M::APPROVE);
        if (! DB::table('risk_matrix_items')->where('risk_matrix_id', $id)->exists()) {
            throw SstSupport::invalid('items', (string) trans('sst.iperc.items_required'));
        }

        return DB::transaction(function () use ($id, $m, $to, $userId): array {
            if ($m->replaces_matrix_id !== null) {
                $prev = DB::table('risk_matrices')->where('id', $m->replaces_matrix_id)->first();
                if ($prev !== null && (string) $prev->status === 'approved') {
                    $this->machine->getNextState('approved', M::SUPERSEDE);
                    DB::table('risk_matrices')->where('id', $prev->id)->update(['status' => 'superseded', 'superseded_at' => now()]);
                    $this->audit->record('risk_matrix.superseded', 'risk_matrix', (string) $prev->id, ['status' => 'approved'], ['status' => 'superseded', 'by' => $id]);
                }
            }
            DB::table('risk_matrices')->where('id', $id)->update(['status' => $to, 'approved_on' => LocalDate::string(), 'approved_by_user_id' => $userId,
                'methodology_snapshot' => json_encode($this->methodology((string) $m->legal_entity_id))]);
            $this->audit->record('risk_matrix.approved', 'risk_matrix', $id, ['status' => $m->status], ['status' => $to, 'version' => (int) $m->version]);

            return $this->show($id);
        });
    }

    /**
     * Crea la versión siguiente (borrador) copiando las filas de una aprobada.
     *
     * @return array<string, mixed>
     */
    public function newVersion(string $id, string $userId): array
    {
        $m = $this->find($id);
        if ((string) $m->status !== 'approved') {
            throw SstSupport::conflict('invalid_transition', (string) trans('sst.iperc.only_approved_versions'));
        }
        if (DB::table('risk_matrices')->where('replaces_matrix_id', $id)->whereNull('deleted_at')->exists()) {
            throw SstSupport::conflict('version_exists', (string) trans('sst.iperc.version_exists'));
        }

        return DB::transaction(function () use ($m, $id): array {
            $new = (string) DB::table('risk_matrices')->insertGetId(['tenant_id' => TenancyScope::requireTenant(), 'legal_entity_id' => $m->legal_entity_id,
                'site_id' => $m->site_id, 'org_unit_id' => $m->org_unit_id, 'title' => $m->title, 'version' => ((int) $m->version) + 1,
                'status' => 'draft', 'replaces_matrix_id' => $id]);
            foreach (DB::table('risk_matrix_items')->where('risk_matrix_id', $id)->get() as $it) {
                $copy = (array) $it;
                unset($copy['id'], $copy['created_at'], $copy['updated_at'], $copy['lock_version']);
                $copy['risk_matrix_id'] = $new;
                DB::table('risk_matrix_items')->insert($copy);
            }
            $this->audit->record('risk_matrix.version_created', 'risk_matrix', $new, null, ['replaces' => $id, 'version' => ((int) $m->version) + 1]);

            return $this->show($new);
        });
    }

    /**
     * Metodología vigente: máximos de los índices y niveles por tope.
     *
     * @return array{probability_max: int, severity_max: int, levels: list<array{max: int, level: string}>}
     */
    public function methodology(?string $legalEntityId = null): array
    {
        $levels = [];
        foreach ((array) ($this->support->param('sst.iperc_niveles', $legalEntityId) ?? []) as $pair) {
            if (is_string($pair) && preg_match('/^(\d+):(\w+)$/', $pair, $m) === 1 && in_array($m[2], self::LEVELS, true)) {
                $levels[] = ['max' => (int) $m[1], 'level' => $m[2]];
            }
        }
        usort($levels, fn ($a, $b) => $a['max'] <=> $b['max']);

        return ['probability_max' => (int) ($this->support->param('sst.iperc_probabilidad_max', $legalEntityId) ?? 12),
            'severity_max' => (int) ($this->support->param('sst.iperc_severidad_max', $legalEntityId) ?? 3), 'levels' => $levels];
    }

    /**
     * Nivel de riesgo para un índice con la metodología dada (null si el índice supera todos los topes).
     *
     * @param  array{probability_max: int, severity_max: int, levels: list<array{max: int, level: string}>}  $methodology
     */
    public static function level(int $index, array $methodology): ?string
    {
        foreach ($methodology['levels'] as $l) {
            if ($index <= $l['max']) {
                return $l['level'];
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    public function present(\stdClass $m, bool $detail): array
    {
        $out = [
            'id' => (string) $m->id, 'legal_entity_id' => (string) $m->legal_entity_id, 'site_id' => $m->site_id === null ? null : (string) $m->site_id,
            'site_name' => $m->site_id === null ? null : DB::table('sites')->where('id', $m->site_id)->value('name'),
            'org_unit_id' => $m->org_unit_id === null ? null : (string) $m->org_unit_id, 'title' => (string) $m->title, 'version' => (int) $m->version,
            'replaces_matrix_id' => $m->replaces_matrix_id === null ? null : (string) $m->replaces_matrix_id,
            'approved_on' => $m->approved_on === null ? null : substr((string) $m->approved_on, 0, 10),
            'approved_by_user_id' => $m->approved_by_user_id === null ? null : (string) $m->approved_by_user_id,
            'superseded_at' => $m->superseded_at, 'status' => (string) $m->status,
            'items_count' => DB::table('risk_matrix_items')->where('risk_matrix_id', $m->id)->count(),
            'allowed_actions' => array_values(array_diff($this->machine->allowedActions((string) $m->status), [M::UPDATE, M::SUPERSEDE])),
            'created_at' => $m->created_at, 'updated_at' => $m->updated_at,
        ];
        if ($detail) {
            $out['methodology'] = $m->methodology_snapshot !== null ? json_decode((string) $m->methodology_snapshot, true) : $this->methodology((string) $m->legal_entity_id);
            $out['items'] = array_values(DB::table('risk_matrix_items')->where('risk_matrix_id', $m->id)->orderBy('created_at')->get()->map(fn (\stdClass $i): array => [
                'id' => (string) $i->id, 'job_profile_id' => $i->job_profile_id === null ? null : (string) $i->job_profile_id,
                'job_profile_name' => $i->job_profile_id === null ? null : DB::table('job_profiles')->where('id', $i->job_profile_id)->value('name'),
                'site_id' => $i->site_id === null ? null : (string) $i->site_id, 'activity' => (string) $i->activity, 'hazard' => (string) $i->hazard,
                'risk' => (string) $i->risk, 'probability' => $i->probability === null ? null : (int) $i->probability,
                'severity' => $i->severity === null ? null : (int) $i->severity, 'risk_index' => $i->risk_index === null ? null : (int) $i->risk_index,
                'risk_level' => $i->risk_level, 'existing_controls' => $i->existing_controls, 'proposed_controls' => $i->proposed_controls,
                'residual_level' => $i->residual_level, 'required_ppe' => $i->required_ppe,
                'responsible_user_id' => $i->responsible_user_id === null ? null : (string) $i->responsible_user_id,
            ])->all());
        }

        return $out;
    }

    public function find(string $id): \stdClass
    {
        $m = SstSupport::isUuid($id) ? DB::table('risk_matrices')->where('id', $id)->whereNull('deleted_at')->first() : null;
        if ($m === null) {
            throw SstSupport::notFound();
        }

        return $m;
    }

    /**
     * Valida las filas y calcula índice y nivel con la metodología vigente.
     *
     * @return list<array<string, mixed>>
     */
    private function items(mixed $items, string $legalEntityId): array
    {
        if (! is_array($items) || ! array_is_list($items)) {
            throw SstSupport::invalid('items', (string) trans('sst.iperc.items_invalid'));
        }
        $method = $this->methodology($legalEntityId);
        $out = [];
        foreach ($items as $n => $it) {
            if (! is_array($it)) {
                throw SstSupport::invalid("items.{$n}", (string) trans('sst.iperc.items_invalid'));
            }
            $p = (int) SstSupport::int($it, 'probability', 1, $method['probability_max'], true);
            $s = (int) SstSupport::int($it, 'severity', 1, $method['severity_max'], true);
            $index = $p * $s;
            $level = self::level($index, $method);
            if ($level === null) {
                throw SstSupport::invalid("items.{$n}.probability", (string) trans('sst.iperc.methodology_incomplete'));
            }
            $out[] = [
                'job_profile_id' => SstSupport::ref('job_profiles', $it['job_profile_id'] ?? null, "items.{$n}.job_profile_id"),
                'site_id' => SstSupport::ref('sites', $it['site_id'] ?? null, "items.{$n}.site_id"),
                'activity' => (string) SstSupport::text($it, 'activity', true), 'hazard' => (string) SstSupport::text($it, 'hazard', true),
                'risk' => (string) SstSupport::text($it, 'risk', true), 'probability' => $p, 'severity' => $s, 'risk_index' => $index, 'risk_level' => $level,
                'existing_controls' => SstSupport::text($it, 'existing_controls'), 'proposed_controls' => SstSupport::text($it, 'proposed_controls'),
                'residual_level' => SstSupport::enum($it, 'residual_level', self::LEVELS), 'required_ppe' => SstSupport::text($it, 'required_ppe', false, 1000),
                'responsible_user_id' => SstSupport::userRef($it['responsible_user_id'] ?? null, "items.{$n}.responsible_user_id"),
            ];
        }

        return $out;
    }

    /**
     * @param  list<array<string, mixed>>  $items
     */
    private function writeItems(string $id, array $items): void
    {
        foreach ($items as $it) {
            DB::table('risk_matrix_items')->insert(['tenant_id' => TenancyScope::requireTenant(), 'risk_matrix_id' => $id] + $it);
        }
    }
}
