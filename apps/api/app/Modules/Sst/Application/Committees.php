<?php

namespace App\Modules\Sst\Application;

use App\Shared\Audit\AuditLogger;
use App\Shared\Tenancy\TenancyScope;
use App\Shared\Time\LocalDate;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * SST-7 · Comité o supervisor de SST con sus miembros, mandato y vacancias.
 *
 * - RN-SST-07 · Corresponde comité cuando la dotación es mayor o igual al parámetro vigente
 *   (sst_comite_minimo_trabajadores); si no, supervisor. La respuesta explica el cálculo.
 * - El comité es paritario (igual número de representantes del empleador y de los trabajadores) y su tamaño está
 *   entre los parámetros sst_comite_miembros_min y _max; el mandato, entre sst_mandato_min_anios y _max.
 * - Las vacancias se declaran con motivo; las propuestas por inasistencias (RN-SST-19) llegan desde las sesiones.
 */
final class Committees
{
    public const KINDS = ['committee', 'subcommittee', 'supervisor'];

    public const ROLES = ['president', 'secretary', 'member', 'alternate', 'supervisor'];

    public function __construct(private readonly SstSupport $support, private readonly AuditLogger $audit) {}

    /**
     * RN-SST-07 · ¿Comité o supervisor? Con la dotación vigente y el parámetro a la fecha.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function requirement(array $filters): array
    {
        $entity = (string) SstSupport::ref('legal_entities', $filters['legal_entity_id'] ?? null, 'legal_entity_id', true);
        $asOf = SstSupport::date($filters['as_of'] ?? null, 'as_of') ?? LocalDate::string();
        $headcount = SstSupport::headcount($entity, null, $asOf);
        $param = $this->support->legal('sst_comite_minimo_trabajadores', $asOf);
        $threshold = $param === null || ! is_numeric($param['value']) ? null : (int) $param['value'];
        $requires = $threshold === null ? null : ($headcount >= $threshold ? 'committee' : 'supervisor');
        $current = DB::table('sst_committees')->where('legal_entity_id', $entity)->whereNull('deleted_at')->where('status', 'active')->whereNull('site_id')->first();

        return [
            'legal_entity_id' => $entity, 'as_of' => $asOf, 'headcount' => $headcount, 'threshold' => $threshold, 'requires' => $requires,
            'pending_validation' => $param === null ? true : (bool) $param['pending_validation'], 'legal_source' => $param['legal_source'] ?? null,
            'members_min' => $this->support->legalInt('sst_comite_miembros_min', $asOf), 'members_max' => $this->support->legalInt('sst_comite_miembros_max', $asOf),
            'current_committee_id' => $current === null ? null : (string) $current->id, 'current_kind' => $current?->kind,
            'matches_current' => $current === null || $requires === null ? null : ($requires === 'committee' ? in_array($current->kind, ['committee', 'subcommittee'], true) : $current->kind === 'supervisor'),
            'explanation' => $threshold === null ? (string) trans('sst.committees.no_parameter')
                : (string) trans($requires === 'committee' ? 'sst.committees.requires_committee' : 'sst.committees.requires_supervisor', ['headcount' => $headcount, 'threshold' => $threshold]),
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return list<array<string, mixed>>
     */
    public function list(array $filters): array
    {
        $q = DB::table('sst_committees')->whereNull('deleted_at');
        foreach (['legal_entity_id', 'site_id', 'kind', 'status'] as $f) {
            if (isset($filters[$f])) {
                $q->where($f, $filters[$f]);
            }
        }

        return array_values($q->orderByDesc('term_start')->get()->map(fn (\stdClass $c): array => $this->present($c, false))->all());
    }

    /**
     * @return array<string, mixed>
     */
    public function show(string $id): array
    {
        return $this->present($this->find($id), true);
    }

    /**
     * Registra un comité o supervisor ya constituido (p. ej. elegido antes de usar el sistema) con sus miembros.
     *
     * @param  array<string, mixed>  $in
     * @return array<string, mixed>
     */
    public function create(array $in, string $userId): array
    {
        $entity = (string) SstSupport::ref('legal_entities', $in['legal_entity_id'] ?? null, 'legal_entity_id', true);
        $kind = (string) SstSupport::enum($in, 'kind', self::KINDS, true);
        $start = (string) SstSupport::date($in['term_start'] ?? null, 'term_start', true);
        $end = $this->termEnd($start, SstSupport::date($in['term_end'] ?? null, 'term_end'));
        $members = $this->members($in['members'] ?? null, $kind, $start);
        $site = SstSupport::ref('sites', $in['site_id'] ?? null, 'site_id');
        if (DB::table('sst_committees')->where('legal_entity_id', $entity)->whereNull('deleted_at')->where('status', 'active')
            ->when($site === null, fn ($q) => $q->whereNull('site_id'), fn ($q) => $q->where('site_id', $site))->exists()) {
            throw SstSupport::conflict('already_exists', (string) trans('sst.committees.active_exists'));
        }

        return DB::transaction(function () use ($entity, $kind, $start, $end, $members, $site): array {
            $id = (string) DB::table('sst_committees')->insertGetId(['tenant_id' => TenancyScope::requireTenant(), 'legal_entity_id' => $entity, 'kind' => $kind,
                'term_start' => $start, 'term_end' => $end, 'site_id' => $site, 'status' => 'active']);
            $this->writeMembers($id, $members);
            $this->audit->record('sst_committee.created', 'sst_committee', $id, null, ['kind' => $kind, 'term_start' => $start, 'term_end' => $end, 'members' => count($members)]);

            return $this->show($id);
        });
    }

    /**
     * @param  array<string, mixed>  $in
     * @return array<string, mixed>
     */
    public function update(string $id, array $in): array
    {
        $c = $this->find($id);
        if ((string) $c->status === 'expired') {
            throw SstSupport::conflict('invalid_transition', (string) trans('sst.committees.expired'));
        }
        $row = [];
        if (array_key_exists('term_end', $in)) {
            $row['term_end'] = $this->termEnd(substr((string) $c->term_start, 0, 10), SstSupport::date($in['term_end'], 'term_end', true));
        }
        if ($row !== []) {
            DB::transaction(function () use ($id, $c, $row): void {
                DB::table('sst_committees')->where('id', $id)->update($row);
                $this->audit->record('sst_committee.updated', 'sst_committee', $id, ['term_end' => $c->term_end], $row);
            });
        }

        return $this->show($id);
    }

    /**
     * Agrega un miembro (p. ej. el suplente que cubre una vacante).
     *
     * @param  array<string, mixed>  $in
     * @return array<string, mixed>
     */
    public function addMember(string $id, array $in): array
    {
        $c = $this->find($id);
        if ((string) $c->status !== 'active') {
            throw SstSupport::conflict('invalid_transition', (string) trans('sst.committees.expired'));
        }
        $m = $this->members([$in], (string) $c->kind, LocalDate::string(), false)[0];
        if (DB::table('sst_committee_members')->where('sst_committee_id', $id)->where('employment_id', $m['employment_id'])
            ->where(fn ($w) => $w->whereNull('ends_on')->orWhere('ends_on', '>=', LocalDate::string()))->exists()) {
            throw SstSupport::conflict('already_exists', (string) trans('sst.committees.member_exists'));
        }
        DB::transaction(function () use ($id, $m): void {
            $this->writeMembers($id, [$m]);
            $this->audit->record('sst_committee.member_added', 'sst_committee', $id, null, $m);
        });

        return $this->show($id);
    }

    /**
     * Declara la vacancia de un miembro con su motivo: deja de ser miembro desde la fecha indicada.
     *
     * @param  array<string, mixed>  $in
     * @return array<string, mixed>
     */
    public function declareVacancy(string $memberId, array $in): array
    {
        $m = SstSupport::isUuid($memberId) ? DB::table('sst_committee_members')->where('id', $memberId)->first() : null;
        if ($m === null) {
            throw SstSupport::notFound();
        }
        if ($m->ends_on !== null && substr((string) $m->ends_on, 0, 10) < LocalDate::string()) {
            throw SstSupport::conflict('invalid_transition', (string) trans('sst.committees.member_ended'));
        }
        $reason = (string) SstSupport::text($in, 'reason', true, 1000);
        $on = SstSupport::date($in['ends_on'] ?? null, 'ends_on') ?? LocalDate::string();
        DB::transaction(function () use ($m, $reason, $on): void {
            DB::table('sst_committee_members')->where('id', $m->id)->update(['ends_on' => $on, 'vacancy_reason' => $reason]);
            $this->audit->record('sst_committee.vacancy_declared', 'sst_committee', (string) $m->sst_committee_id, ['member_id' => (string) $m->id], ['ends_on' => $on], $reason);
        });

        return $this->show((string) $m->sst_committee_id);
    }

    /**
     * Miembros vigentes de un comité.
     *
     * @return list<\stdClass>
     */
    public static function activeMembers(string $committeeId, ?string $on = null): array
    {
        $day = $on ?? LocalDate::string();

        return array_values(DB::table('sst_committee_members')->where('sst_committee_id', $committeeId)
            ->where(fn ($w) => $w->whereNull('starts_on')->orWhere('starts_on', '<=', $day))
            ->where(fn ($w) => $w->whereNull('ends_on')->orWhere('ends_on', '>=', $day))->orderBy('created_at')->get()->all());
    }

    /**
     * Crea el órgano elegido (lo usa la instalación del proceso electoral, SST-10).
     *
     * @param  list<array<string, mixed>>  $members
     */
    public function install(string $entity, ?string $site, string $kind, string $start, array $members, ?string $outgoing): string
    {
        $end = $this->termEnd($start, null);
        if ($outgoing !== null) {
            DB::table('sst_committees')->where('id', $outgoing)->update(['status' => 'expired', 'term_end' => CarbonImmutable::parse($start)->subDay()->toDateString()]);
            DB::table('sst_committee_members')->where('sst_committee_id', $outgoing)->whereNull('ends_on')->update(['ends_on' => CarbonImmutable::parse($start)->subDay()->toDateString()]);
        }
        $id = (string) DB::table('sst_committees')->insertGetId(['tenant_id' => TenancyScope::requireTenant(), 'legal_entity_id' => $entity, 'kind' => $kind,
            'term_start' => $start, 'term_end' => $end, 'site_id' => $site, 'status' => 'active']);
        $this->writeMembers($id, $members);
        $this->audit->record('sst_committee.installed', 'sst_committee', $id, null, ['kind' => $kind, 'term_start' => $start, 'term_end' => $end, 'members' => count($members)]);

        return $id;
    }

    /**
     * @return array<string, mixed>
     */
    public function present(\stdClass $c, bool $detail): array
    {
        $members = self::activeMembers((string) $c->id);
        $employer = count(array_filter($members, fn ($m) => $m->represents === 'employer' && $m->role !== 'alternate'));
        $workers = count(array_filter($members, fn ($m) => $m->represents === 'workers' && $m->role !== 'alternate'));
        $termEnd = $c->term_end === null ? null : substr((string) $c->term_end, 0, 10);
        $out = [
            'id' => (string) $c->id, 'legal_entity_id' => (string) $c->legal_entity_id, 'site_id' => $c->site_id === null ? null : (string) $c->site_id,
            'kind' => (string) $c->kind, 'term_start' => substr((string) $c->term_start, 0, 10), 'term_end' => $termEnd,
            'term_expired' => $termEnd !== null && $termEnd < LocalDate::string(), 'status' => (string) $c->status,
            'members_count' => $employer + $workers, 'employer_members' => $employer, 'worker_members' => $workers,
            'parity_ok' => (string) $c->kind === 'supervisor' ? $workers === 1 : $employer === $workers && $employer > 0,
            'vacancies_proposed' => count(array_filter($members, fn ($m) => $m->vacancy_proposed_at !== null)),
            'created_at' => $c->created_at, 'updated_at' => $c->updated_at,
        ];
        if ($detail) {
            $out['members'] = array_map(fn (\stdClass $m): array => ['id' => (string) $m->id, 'employment_id' => (string) $m->employment_id,
                'person_name' => SstSupport::personName((string) $m->employment_id), 'represents' => (string) $m->represents, 'role' => (string) $m->role,
                'starts_on' => $m->starts_on === null ? null : substr((string) $m->starts_on, 0, 10), 'ends_on' => $m->ends_on === null ? null : substr((string) $m->ends_on, 0, 10),
                'vacancy_proposed_at' => $m->vacancy_proposed_at, 'vacancy_reason' => $m->vacancy_reason], $members);
        }

        return $out;
    }

    public function find(string $id): \stdClass
    {
        $c = SstSupport::isUuid($id) ? DB::table('sst_committees')->where('id', $id)->whereNull('deleted_at')->first() : null;
        if ($c === null) {
            throw SstSupport::notFound();
        }

        return $c;
    }

    /** Fin del mandato: el indicado (entre el mínimo y el máximo legal) o el máximo legal desde el inicio. */
    private function termEnd(string $start, ?string $end): ?string
    {
        $min = $this->support->legalInt('sst_mandato_min_anios', $start);
        $max = $this->support->legalInt('sst_mandato_max_anios', $start);
        if ($end === null) {
            return $max === null ? null : CarbonImmutable::parse($start)->addYears($max)->subDay()->toDateString();
        }
        if ($end <= $start || ($max !== null && $end > CarbonImmutable::parse($start)->addYears($max)->toDateString())
            || ($min !== null && $end < CarbonImmutable::parse($start)->addYears($min)->subDay()->toDateString())) {
            throw SstSupport::invalid('term_end', (string) trans('sst.committees.term_range', ['min' => $min ?? '-', 'max' => $max ?? '-']));
        }

        return $end;
    }

    /**
     * Valida los miembros: paridad y tamaño (comité) o un supervisor elegido por los trabajadores.
     *
     * @return list<array<string, mixed>>
     */
    private function members(mixed $members, string $kind, string $start, bool $checkComposition = true): array
    {
        if (! is_array($members) || $members === [] || ! array_is_list($members)) {
            throw SstSupport::invalid('members', (string) trans('sst.committees.members_required'));
        }
        $out = [];
        $seen = [];
        foreach ($members as $n => $m) {
            if (! is_array($m)) {
                throw SstSupport::invalid("members.{$n}", (string) trans('sst.committees.members_required'));
            }
            $emp = (string) SstSupport::ref('employments', $m['employment_id'] ?? null, "members.{$n}.employment_id", true);
            if (isset($seen[$emp])) {
                throw SstSupport::invalid("members.{$n}.employment_id", (string) trans('sst.committees.member_exists'));
            }
            $seen[$emp] = true;
            $out[] = ['employment_id' => $emp, 'represents' => SstSupport::enum($m, 'represents', ['employer', 'workers'], true),
                'role' => SstSupport::enum($m, 'role', self::ROLES, false, $kind === 'supervisor' ? 'supervisor' : 'member'), 'starts_on' => $start];
        }
        if (! $checkComposition) {
            return $out;
        }
        $titular = array_filter($out, fn ($m) => $m['role'] !== 'alternate');
        if ($kind === 'supervisor') {
            if (count($titular) !== 1 || array_values($titular)[0]['represents'] !== 'workers') {
                throw SstSupport::invalid('members', (string) trans('sst.committees.supervisor_one'));
            }

            return $out;
        }
        $employer = count(array_filter($titular, fn ($m) => $m['represents'] === 'employer'));
        $workers = count($titular) - $employer;
        if ($employer !== $workers) {
            throw SstSupport::invalid('members', (string) trans('sst.committees.parity', ['employer' => $employer, 'workers' => $workers]));
        }
        $min = $this->support->legalInt('sst_comite_miembros_min', $start);
        $max = $this->support->legalInt('sst_comite_miembros_max', $start);
        if (($min !== null && count($titular) < $min) || ($max !== null && count($titular) > $max)) {
            throw SstSupport::invalid('members', (string) trans('sst.committees.size', ['min' => $min ?? '-', 'max' => $max ?? '-']));
        }

        return $out;
    }

    /**
     * @param  list<array<string, mixed>>  $members
     */
    private function writeMembers(string $committeeId, array $members): void
    {
        foreach ($members as $m) {
            DB::table('sst_committee_members')->insert(['tenant_id' => TenancyScope::requireTenant(), 'sst_committee_id' => $committeeId] + $m);
        }
    }
}
