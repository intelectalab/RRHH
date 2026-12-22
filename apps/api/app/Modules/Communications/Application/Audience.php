<?php

namespace App\Modules\Communications\Application;

use App\Shared\Time\LocalDate;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * CIN-2 · Segmento de una publicación, resuelto siempre con los datos vigentes al consultar (RN-CIN-01, RN-CIN-03):
 * quien ingresa o se traslada después de publicar y cae en el segmento ve la publicación mientras siga vigente.
 *
 * Cada fila del segmento combina sus criterios con «y» (empresa, sede, unidad con o sin subunidades, puesto, equipo de
 * un jefe, persona); las filas se combinan con «o». «Todos» incluye a toda la organización. Solo cuentan relaciones
 * laborales vigentes (activas, suspendidas o en cese).
 */
final class Audience
{
    public const FIELDS = ['legal_entity_id', 'site_id', 'org_unit_id', 'job_profile_id', 'manager_employment_id', 'employment_id'];

    /**
     * Normaliza el segmento recibido: lista de filas con criterios válidos (uuid). Filas vacías se descartan.
     *
     * @return list<array<string, mixed>>
     */
    public function normalize(mixed $rows): array
    {
        if (! is_array($rows)) {
            return [];
        }
        $out = [];
        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }
            $clean = [];
            foreach (self::FIELDS as $f) {
                $v = $row[$f] ?? null;
                if (is_string($v) && Str::isUuid($v)) {
                    $clean[$f] = $v;
                }
            }
            if ($clean === []) {
                continue;
            }
            $clean['include_subunits'] = ! array_key_exists('include_subunits', $row) || filter_var($row['include_subunits'], FILTER_VALIDATE_BOOL);
            $out[] = $clean;
        }

        return $out;
    }

    /**
     * Relaciones laborales vigentes del segmento.
     *
     * @param  array<int, array<string, mixed>>  $rows
     */
    public function employments(bool $all, array $rows): Builder
    {
        $date = LocalDate::string();
        $q = DB::table('employments as e')
            ->leftJoin('employment_assignments as a', function ($j) use ($date): void {
                $j->on('a.employment_id', '=', 'e.id')->whereNull('a.deleted_at')->where('a.valid_from', '<=', $date)
                    ->where(fn ($w) => $w->whereNull('a.valid_to')->orWhere('a.valid_to', '>=', $date));
            })
            ->leftJoin('positions as p', 'p.id', '=', 'a.position_id')
            ->whereIn('e.status', ['active', 'suspended', 'terminating'])->whereNull('e.deleted_at');
        if ($all) {
            return $q;
        }
        if ($rows === []) {
            return $q->whereRaw('false');
        }

        return $q->where(function (Builder $or) use ($rows): void {
            foreach ($rows as $row) {
                $or->orWhere(function (Builder $w) use ($row): void {
                    if (isset($row['legal_entity_id'])) {
                        $w->where('e.legal_entity_id', $row['legal_entity_id']);
                    }
                    if (isset($row['site_id'])) {
                        $w->where('a.site_id', $row['site_id']);
                    }
                    if (isset($row['org_unit_id'])) {
                        ($row['include_subunits'] ?? true)
                            ? $w->whereIn('a.org_unit_id', $this->unitTree((string) $row['org_unit_id']))
                            : $w->where('a.org_unit_id', $row['org_unit_id']);
                    }
                    if (isset($row['job_profile_id'])) {
                        $w->where(fn ($j) => $j->where('a.job_profile_id', $row['job_profile_id'])->orWhere('p.job_profile_id', $row['job_profile_id']));
                    }
                    if (isset($row['manager_employment_id'])) {
                        $w->where('a.manager_employment_id', $row['manager_employment_id']);
                    }
                    if (isset($row['employment_id'])) {
                        $w->where('e.id', $row['employment_id']);
                    }
                });
            }
        });
    }

    /** Segmento guardado de una publicación. */
    public function forPost(\stdClass $post): Builder
    {
        $rows = DB::table('post_audiences')->where('post_id', $post->id)->get();
        $all = $rows->contains(fn ($r): bool => (bool) $r->include_all);
        $spec = $rows->map(fn ($r): array => array_filter([
            'legal_entity_id' => $r->legal_entity_id, 'site_id' => $r->site_id, 'org_unit_id' => $r->org_unit_id,
            'job_profile_id' => $r->job_profile_id, 'manager_employment_id' => $r->manager_employment_id, 'employment_id' => $r->employment_id,
        ], fn ($v) => $v !== null) + ['include_subunits' => (bool) $r->include_subunits])->filter(fn (array $r): bool => count($r) > 1)->values()->all();

        return $this->employments($all, $spec);
    }

    /**
     * Destinatarios del segmento: una fila por persona con usuario activo (relación laboral más antigua).
     *
     * @return list<array{user_id: string, employment_id: string}>
     */
    public function recipients(\stdClass $post): array
    {
        $rows = $this->forPost($post)->join('users as u', function ($j): void {
            $j->on('u.person_id', '=', 'e.person_id')->whereNull('u.deleted_at')->where('u.status', 'active');
        })->orderBy('e.hire_date')->get(['u.id as user_id', 'e.id as employment_id']);
        $out = [];
        foreach ($rows as $r) {
            $out[(string) $r->user_id] ??= ['user_id' => (string) $r->user_id, 'employment_id' => (string) $r->employment_id];
        }

        return array_values($out);
    }

    /**
     * Tamaño del segmento: personas distintas con relación laboral vigente.
     *
     * @param  array<int, array<string, mixed>>  $rows
     */
    public function size(bool $all, array $rows): int
    {
        return (int) $this->employments($all, $rows)->distinct()->count('e.person_id');
    }

    /** ¿La persona del usuario cae hoy en el segmento de la publicación? */
    public function includes(\stdClass $post, string $userId): bool
    {
        $person = DB::table('users')->where('id', $userId)->value('person_id');
        if ($person === null) {
            return false;
        }

        return $this->forPost($post)->where('e.person_id', $person)->exists();
    }

    /**
     * Publicaciones cuyo segmento incluye hoy a la persona (subconsulta de ids de posts).
     */
    public function visiblePostIds(string $userId): Builder
    {
        $person = DB::table('users')->where('id', $userId)->value('person_id');
        $mine = DB::table('employments as e')
            ->leftJoin('employment_assignments as a', function ($j): void {
                $date = LocalDate::string();
                $j->on('a.employment_id', '=', 'e.id')->whereNull('a.deleted_at')->where('a.valid_from', '<=', $date)
                    ->where(fn ($w) => $w->whereNull('a.valid_to')->orWhere('a.valid_to', '>=', $date));
            })
            ->leftJoin('positions as p', 'p.id', '=', 'a.position_id')
            ->where('e.person_id', $person ?? '00000000-0000-0000-0000-000000000000')
            ->whereIn('e.status', ['active', 'suspended', 'terminating'])->whereNull('e.deleted_at')
            ->get(['e.id', 'e.legal_entity_id', 'a.site_id', 'a.org_unit_id', 'a.job_profile_id', 'p.job_profile_id as position_profile', 'a.manager_employment_id']);

        $q = DB::table('post_audiences as pa')->select('pa.post_id')->where('pa.include_all', true);
        foreach ($mine as $m) {
            $units = $m->org_unit_id === null ? [] : $this->ancestors((string) $m->org_unit_id);
            $profiles = array_values(array_filter([$m->job_profile_id, $m->position_profile]));
            $q->orWhere(function (Builder $w) use ($m, $units, $profiles): void {
                $w->where('pa.include_all', false)
                    ->where(fn ($x) => $x->whereNull('pa.legal_entity_id')->orWhere('pa.legal_entity_id', $m->legal_entity_id))
                    ->where(fn ($x) => $x->whereNull('pa.site_id')->orWhere('pa.site_id', $m->site_id))
                    ->where(function ($x) use ($m, $units): void {
                        $x->whereNull('pa.org_unit_id')->orWhere('pa.org_unit_id', $m->org_unit_id);
                        if (count($units) > 1) {
                            $x->orWhere(fn ($y) => $y->where('pa.include_subunits', true)->whereIn('pa.org_unit_id', $units));
                        }
                    })
                    ->where(fn ($x) => $x->whereNull('pa.job_profile_id')->orWhereIn('pa.job_profile_id', $profiles === [] ? ['00000000-0000-0000-0000-000000000000'] : $profiles))
                    ->where(fn ($x) => $x->whereNull('pa.manager_employment_id')->orWhere('pa.manager_employment_id', $m->manager_employment_id))
                    ->where(fn ($x) => $x->whereNull('pa.employment_id')->orWhere('pa.employment_id', $m->id))
                    ->where(fn ($x) => $x->whereNotNull('pa.legal_entity_id')->orWhereNotNull('pa.site_id')->orWhereNotNull('pa.org_unit_id')
                        ->orWhereNotNull('pa.job_profile_id')->orWhereNotNull('pa.manager_employment_id')->orWhereNotNull('pa.employment_id'));
            });
        }

        return $q;
    }

    /**
     * Unidad con todas sus subunidades.
     *
     * @return list<string>
     */
    public function unitTree(string $unitId): array
    {
        if (! Str::isUuid($unitId)) {
            return [];
        }
        $rows = DB::select('WITH RECURSIVE t AS (SELECT id FROM org_units WHERE id = ?::uuid UNION SELECT u.id FROM org_units u JOIN t ON u.parent_id = t.id) SELECT id FROM t', [$unitId]);

        return array_values(array_map(fn ($r): string => (string) $r->id, $rows));
    }

    /**
     * La unidad y todas sus superiores.
     *
     * @return list<string>
     */
    private function ancestors(string $unitId): array
    {
        $rows = DB::select('WITH RECURSIVE t AS (SELECT id, parent_id FROM org_units WHERE id = ?::uuid UNION SELECT u.id, u.parent_id FROM org_units u JOIN t ON u.id = t.parent_id) SELECT id FROM t', [$unitId]);

        return array_values(array_map(fn ($r): string => (string) $r->id, $rows));
    }

    /**
     * Relaciones laborales vigentes de la persona del usuario (la más antigua primero).
     *
     * @return list<string>
     */
    public function ownEmployments(string $userId): array
    {
        $person = DB::table('users')->where('id', $userId)->value('person_id');
        if ($person === null) {
            return [];
        }

        return array_values(DB::table('employments')->where('person_id', $person)->whereIn('status', ['active', 'suspended', 'terminating'])
            ->whereNull('deleted_at')->orderBy('hire_date')->pluck('id')->map(fn ($id): string => (string) $id)->all());
    }
}
