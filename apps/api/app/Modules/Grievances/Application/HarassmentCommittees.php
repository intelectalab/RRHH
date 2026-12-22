<?php

namespace App\Modules\Grievances\Application;

use App\Shared\Audit\AuditLogger;
use App\Shared\LegalParameters\LegalParameters;
use App\Shared\Permissions\ModuleGate;
use App\Shared\Settings\ParameterResolver;
use App\Shared\Setup\CountryPackData;
use App\Shared\Tenancy\TenancyScope;
use App\Shared\Time\LocalDate;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * DEN-7 · Comité de intervención o delegado y capacitación de prevención.
 *
 * - RN-DEN-08: con la dotación del centro de trabajo en o sobre `hostigamiento_comite_minimo_trabajadores` corresponde
 *   comité (representantes del empleador —uno de Recursos Humanos— y de los trabajadores en el número de los
 *   parámetros, con paridad de género); por debajo, un delegado. Todo número sale de parámetros legales con vigencia.
 * - La conformación no se sobrescribe: el miembro que sale queda con su fecha de término y el que entra, con la de inicio.
 * - RN-DEN-17: capacitación al ingreso y periódica, leída de los cursos marcados «hostigamiento» del módulo de aprendizaje.
 */
final class HarassmentCommittees
{
    public function __construct(
        private readonly LegalParameters $legal,
        private readonly ParameterResolver $parameters,
        private readonly AuditLogger $audit,
        private readonly ModuleGate $modules,
    ) {}

    /**
     * @param  array<string, string>  $filters
     * @return list<array<string, mixed>>
     */
    public function list(array $filters): array
    {
        $q = DB::table('harassment_committees')->whereNull('deleted_at');
        foreach (['legal_entity_id', 'status', 'kind'] as $f) {
            if (isset($filters[$f])) {
                $q->where($f, $filters[$f]);
            }
        }

        return array_values($q->orderByDesc('term_start')->get()->map(fn (stdClass $c): array => $this->present($c))->all());
    }

    /**
     * @return array<string, mixed>
     */
    public function show(string $id): array
    {
        return $this->present($this->find($id));
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function create(array $input): array
    {
        $values = $this->validated($input, null);
        $members = $this->members($input['members'] ?? []);
        $id = (string) DB::transaction(function () use ($values, $members): string {
            $id = (string) DB::table('harassment_committees')->insertGetId($values + ['tenant_id' => TenancyScope::requireTenant()]);
            $this->syncMembers($id, $members, (string) $values['term_start']);
            $this->audit->record('harassment_committee.created', 'harassment_committee', $id, null, $values + ['members' => count($members)]);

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
        $c = $this->find($id);
        $values = $this->validated($input, $c);
        $members = array_key_exists('members', $input) ? $this->members($input['members']) : null;
        DB::transaction(function () use ($c, $values, $members): void {
            if ($values !== []) {
                DB::table('harassment_committees')->where('id', $c->id)->update($values + ['lock_version' => DB::raw('lock_version + 1'), 'updated_at' => now()]);
            }
            if ($members !== null) {
                $this->syncMembers((string) $c->id, $members, LocalDate::string());
            }
            $this->audit->record('harassment_committee.updated', 'harassment_committee', (string) $c->id, ['status' => $c->status, 'term_end' => $c->term_end], $values + ($members === null ? [] : ['members' => count($members)]));
        });

        return $this->show($id);
    }

    /**
     * RN-DEN-08 · Por empresa y centro de trabajo: dotación, qué corresponde según el parámetro vigente y si el órgano
     * vigente lo cumple.
     *
     * @return list<array<string, mixed>>
     */
    public function requirement(?string $legalEntityId): array
    {
        $today = LocalDate::string();
        $entities = DB::table('legal_entities')->whereNull('deleted_at')->when($legalEntityId !== null, fn ($q) => $q->where('id', $legalEntityId))->orderBy('legal_name')->get(['id', 'legal_name', 'country_code']);
        $out = [];
        foreach ($entities as $e) {
            $threshold = $this->legal->at((string) $e->country_code, 'hostigamiento_comite_minimo_trabajadores', $today);
            $min = $threshold !== null && is_numeric($threshold['value']) ? (int) $threshold['value'] : null;
            $sites = DB::table('employments as em')
                ->join('employment_assignments as a', fn ($j) => $j->on('a.employment_id', '=', 'em.id')->where('a.valid_from', '<=', $today)->where(fn ($w) => $w->whereNull('a.valid_to')->orWhere('a.valid_to', '>=', $today)))
                ->leftJoin('sites as s', 's.id', '=', 'a.site_id')
                ->where('em.legal_entity_id', $e->id)->whereIn('em.status', ['active', 'on_leave', 'terminating'])->whereNull('em.deleted_at')
                ->groupBy('a.site_id', 's.name')->selectRaw('a.site_id, s.name, count(distinct em.id) as headcount')->get();
            $active = DB::table('harassment_committees')->where('legal_entity_id', $e->id)->where('status', 'active')->whereNull('deleted_at')
                ->where('term_start', '<=', $today)->where(fn ($q) => $q->whereNull('term_end')->orWhere('term_end', '>=', $today))->get();
            $rows = [];
            foreach ($sites as $s) {
                $required = $min === null ? null : ((int) $s->headcount >= $min ? 'committee' : 'delegate');
                $body = $active->first(fn (stdClass $c): bool => $c->site_id === $s->site_id) ?? $active->first(fn (stdClass $c): bool => $c->site_id === null);
                $issues = $body === null ? ['missing'] : $this->issues($body, $required);
                $rows[] = ['site_id' => $s->site_id, 'site_name' => $s->name, 'headcount' => (int) $s->headcount, 'required_kind' => $required,
                    'committee_id' => $body?->id, 'current_kind' => $body?->kind, 'compliant' => $required !== null && $issues === [], 'issues' => $issues];
            }
            $out[] = ['legal_entity_id' => (string) $e->id, 'legal_entity_name' => (string) $e->legal_name, 'threshold' => $min,
                'threshold_pending_validation' => $threshold === null || $threshold['pending_validation'], 'sites' => $rows];
        }

        return $out;
    }

    /**
     * DEN-7 · RN-DEN-17 · Quién no tiene al día la capacitación de prevención: nunca la completó pasado el plazo de
     * ingreso, o la última venció. Sin el módulo de aprendizaje, no hay registro y se indica.
     *
     * @return array<string, mixed>
     */
    public function training(?string $legalEntityId): array
    {
        $today = CarbonImmutable::parse(LocalDate::string());
        $learning = $this->modules->isEnabled('learning');
        $courses = DB::table('courses')->where('compliance_tag', 'harassment')->whereNull('deleted_at')->pluck('id')->values()->all();
        $committee = DB::table('harassment_committee_members as m')->join('harassment_committees as c', 'c.id', '=', 'm.harassment_committee_id')
            ->where('c.status', 'active')->whereNull('c.deleted_at')->whereNull('m.ends_on')->pluck('m.employment_id')->map(fn ($v) => (string) $v)->values()->all();
        $employments = DB::table('employments as e')->join('people as p', 'p.id', '=', 'e.person_id')
            ->whereIn('e.status', ['active', 'on_leave'])->whereNull('e.deleted_at')->when($legalEntityId !== null, fn ($q) => $q->where('e.legal_entity_id', $legalEntityId))
            ->orderBy('p.paternal_surname')->get(['e.id', 'e.legal_entity_id', 'e.hire_date', 'p.first_names', 'p.paternal_surname']);
        $rows = [];
        foreach ($employments as $e) {
            $months = $this->parameters->value('hostigamiento.capacitacion_vigencia_meses', (string) $e->legal_entity_id);
            $window = $this->parameters->value('hostigamiento.capacitacion_ingreso_dias', (string) $e->legal_entity_id);
            $last = $courses === [] ? null : DB::table('enrollments')->where('employment_id', $e->id)->whereIn('course_id', $courses)->where('status', 'completed')->max('completed_at');
            $lastOn = $last === null ? null : CarbonImmutable::parse((string) $last)->toDateString();
            $status = 'up_to_date';
            $dueOn = null;
            if ($lastOn === null) {
                $dueOn = CarbonImmutable::parse((string) $e->hire_date)->addDays(is_numeric($window) ? (int) $window : 0)->toDateString();
                $status = $dueOn >= $today->toDateString() ? 'pending_onboarding' : 'missing';
            } elseif (is_numeric($months)) {
                $dueOn = CarbonImmutable::parse($lastOn)->addMonths((int) $months)->toDateString();
                $status = $dueOn < $today->toDateString() ? 'expired' : 'up_to_date';
            }
            if ($status !== 'up_to_date') {
                $rows[] = ['employment_id' => (string) $e->id, 'name' => trim($e->first_names.' '.$e->paternal_surname), 'hire_date' => (string) $e->hire_date,
                    'last_completed_on' => $lastOn, 'due_on' => $dueOn, 'status' => $status, 'committee_member' => in_array((string) $e->id, $committee, true)];
            }
        }

        return ['learning_enabled' => $learning, 'courses' => count($courses), 'not_up_to_date' => $rows, 'total_employees' => $employments->count()];
    }

    // ------------------------------------------------------------------ Apoyo

    /**
     * @return array<string, mixed>
     */
    private function present(stdClass $c): array
    {
        $today = LocalDate::string();
        $threshold = $this->legal->at(CountryPackData::tenantCountry(), 'hostigamiento_comite_minimo_trabajadores', $today);
        $members = DB::table('harassment_committee_members as m')->join('employments as e', 'e.id', '=', 'm.employment_id')->join('people as p', 'p.id', '=', 'e.person_id')
            ->where('m.harassment_committee_id', $c->id)->orderBy('m.is_alternate')->orderBy('m.represents')
            ->get(['m.id', 'm.employment_id', 'm.represents', 'm.is_alternate', 'm.is_hr_representative', 'm.starts_on', 'm.ends_on', 'p.first_names', 'p.paternal_surname'])
            ->map(fn (stdClass $m): array => ['id' => (string) $m->id, 'employment_id' => (string) $m->employment_id, 'name' => trim($m->first_names.' '.$m->paternal_surname),
                'represents' => (string) $m->represents, 'is_alternate' => (bool) $m->is_alternate, 'is_hr_representative' => (bool) $m->is_hr_representative,
                'starts_on' => $m->starts_on, 'ends_on' => $m->ends_on, 'active' => $m->ends_on === null || (string) $m->ends_on >= $today])->values()->all();

        return ['id' => (string) $c->id, 'legal_entity_id' => (string) $c->legal_entity_id,
            'legal_entity_name' => (string) DB::table('legal_entities')->where('id', $c->legal_entity_id)->value('legal_name'),
            'site_id' => $c->site_id, 'kind' => (string) $c->kind, 'members' => $members, 'term_start' => (string) $c->term_start, 'term_end' => $c->term_end,
            'status' => (string) $c->status, 'composition_issues' => $this->issues($c, null), 'threshold' => $threshold['value'] ?? null,
            'created_at' => (string) $c->created_at, 'updated_at' => (string) $c->updated_at];
    }

    /**
     * RN-DEN-08 · Problemas de conformación del órgano vigente frente a lo que corresponde.
     *
     * @return list<string>
     */
    private function issues(stdClass $c, ?string $required): array
    {
        $today = LocalDate::string();
        $issues = [];
        if ($required !== null && $c->kind !== $required) {
            $issues[] = 'kind_mismatch';
        }
        $m = DB::table('harassment_committee_members as m')->join('employments as e', 'e.id', '=', 'm.employment_id')->join('people as p', 'p.id', '=', 'e.person_id')
            ->where('m.harassment_committee_id', $c->id)->where('m.is_alternate', false)->where(fn ($q) => $q->whereNull('m.ends_on')->orWhere('m.ends_on', '>=', $today))
            ->get(['m.represents', 'm.is_hr_representative', 'p.sex']);
        if ($c->kind === 'delegate') {
            return $m->isEmpty() ? [...$issues, 'no_delegate'] : $issues;
        }
        $employer = $this->legal->at(CountryPackData::tenantCountry(), 'hostigamiento_comite_representantes_empleador', $today);
        $workers = $this->legal->at(CountryPackData::tenantCountry(), 'hostigamiento_comite_representantes_trabajadores', $today);
        if ($employer !== null && is_numeric($employer['value']) && $m->where('represents', 'employer')->count() < (int) $employer['value']) {
            $issues[] = 'employer_members';
        }
        if ($workers !== null && is_numeric($workers['value']) && $m->where('represents', 'workers')->count() < (int) $workers['value']) {
            $issues[] = 'worker_members';
        }
        if (! $m->contains(fn (stdClass $x): bool => $x->represents === 'employer' && (bool) $x->is_hr_representative)) {
            $issues[] = 'hr_representative';
        }
        $women = $m->where('sex', 'female')->count();
        $men = $m->where('sex', 'male')->count();
        if ($m->count() > 0 && $women !== $men) {
            $issues[] = 'gender_parity';
        }

        return $issues;
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function validated(array $input, ?stdClass $current): array
    {
        $out = [];
        if ($current === null || array_key_exists('legal_entity_id', $input)) {
            $e = Errors::uuid($input['legal_entity_id'] ?? null);
            if ($e === null || ! DB::table('legal_entities')->where('id', $e)->whereNull('deleted_at')->exists()) {
                throw Errors::invalid('legal_entity_id', 'grievances.errors.legal_entity', 'exists');
            }
            $out['legal_entity_id'] = $e;
        }
        if (array_key_exists('site_id', $input)) {
            $s = $input['site_id'] === null ? null : Errors::uuid($input['site_id']);
            if ($input['site_id'] !== null && ($s === null || ! DB::table('sites')->where('id', $s)->exists())) {
                throw Errors::invalid('site_id', 'grievances.committees.site', 'exists');
            }
            $out['site_id'] = $s;
        }
        if ($current === null || array_key_exists('kind', $input)) {
            if (! in_array($input['kind'] ?? null, ['committee', 'delegate'], true)) {
                throw Errors::invalid('kind', 'grievances.committees.kind', 'in');
            }
            $out['kind'] = $input['kind'];
        }
        if ($current === null || array_key_exists('term_start', $input)) {
            $d = Errors::date($input['term_start'] ?? null);
            if ($d === null) {
                throw Errors::invalid('term_start', 'grievances.committees.term', 'date');
            }
            $out['term_start'] = $d;
        }
        if (array_key_exists('term_end', $input)) {
            $d = $input['term_end'] === null ? null : Errors::date($input['term_end']);
            $start = $out['term_start'] ?? $current?->term_start;
            if ($input['term_end'] !== null && ($d === null || $d < (string) $start)) {
                throw Errors::invalid('term_end', 'grievances.committees.term', 'after');
            }
            $out['term_end'] = $d;
        }
        if (array_key_exists('status', $input)) {
            if (! in_array($input['status'], ['active', 'inactive'], true)) {
                throw Errors::invalid('status', 'grievances.committees.status', 'in');
            }
            $out['status'] = $input['status'];
        }

        return $out;
    }

    /**
     * @return list<array{employment_id: string, represents: string, is_alternate: bool, is_hr_representative: bool}>
     */
    private function members(mixed $raw): array
    {
        if (! is_array($raw)) {
            throw Errors::invalid('members', 'grievances.committees.members', 'array');
        }
        $out = [];
        foreach ($raw as $m) {
            $e = is_array($m) ? Errors::uuid($m['employment_id'] ?? null) : null;
            $rep = is_array($m) ? ($m['represents'] ?? null) : null;
            if ($e === null || ! in_array($rep, ['employer', 'workers'], true) || ! DB::table('employments')->where('id', $e)->exists()) {
                throw Errors::invalid('members', 'grievances.committees.members', 'member');
            }
            $out[$e] = ['employment_id' => $e, 'represents' => (string) $rep, 'is_alternate' => (bool) ($m['is_alternate'] ?? false),
                'is_hr_representative' => $rep === 'employer' && (bool) ($m['is_hr_representative'] ?? false)];
        }

        return array_values($out);
    }

    /**
     * Rige con fechas: el que sale queda con fecha de término; el que entra, con fecha de inicio.
     *
     * @param  list<array{employment_id: string, represents: string, is_alternate: bool, is_hr_representative: bool}>  $members
     */
    private function syncMembers(string $committeeId, array $members, string $from): void
    {
        $current = DB::table('harassment_committee_members')->where('harassment_committee_id', $committeeId)->whereNull('ends_on')->get()->keyBy('employment_id');
        $keep = [];
        foreach ($members as $m) {
            $row = $current->get($m['employment_id']);
            if ($row !== null && $row->represents === $m['represents'] && (bool) $row->is_alternate === $m['is_alternate'] && (bool) $row->is_hr_representative === $m['is_hr_representative']) {
                $keep[] = (string) $row->id;

                continue;
            }
            if ($row !== null) {
                DB::table('harassment_committee_members')->where('id', $row->id)->update(['ends_on' => CarbonImmutable::parse($from)->subDay()->max(CarbonImmutable::parse((string) ($row->starts_on ?? $from)))->toDateString(), 'updated_at' => now()]);
            }
            DB::table('harassment_committee_members')->insert(['tenant_id' => TenancyScope::requireTenant(), 'harassment_committee_id' => $committeeId] + $m + ['starts_on' => $from]);
        }
        foreach ($current as $row) {
            if (! in_array((string) $row->id, $keep, true) && ! in_array((string) $row->employment_id, array_column($members, 'employment_id'), true)) {
                DB::table('harassment_committee_members')->where('id', $row->id)->update(['ends_on' => CarbonImmutable::parse($from)->subDay()->max(CarbonImmutable::parse((string) ($row->starts_on ?? $from)))->toDateString(), 'updated_at' => now()]);
            }
        }
    }

    private function find(string $id): stdClass
    {
        $c = DB::table('harassment_committees')->where('id', Errors::uuid($id) ?? '')->whereNull('deleted_at')->first();
        if ($c === null) {
            throw Errors::notFound();
        }

        return $c;
    }
}
