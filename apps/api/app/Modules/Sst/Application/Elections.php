<?php

namespace App\Modules\Sst\Application;

use App\Modules\Sst\Domain\ElectionStateMachine as M;
use App\Shared\Audit\AuditLogger;
use App\Shared\Compliance\ComplianceLedger;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\OutboxService;
use App\Shared\Tenancy\TenancyScope;
use App\Shared\Time\LocalDate;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * SST-10 · Proceso electoral de los representantes de los trabajadores ante el comité o supervisor (ME-46).
 *
 * - RN-SST-13 · El plazo de cada etapa sale de parámetros legales con vigencia y queda en el plan del proceso.
 * - RN-SST-14 · Voto secreto: el padrón guarda quién votó (solo la fecha) y el candidato su contador; nada los une.
 * - RN-SST-15 · Un integrante de la junta electoral no puede ser candidato (409).
 * - Cada etapa deja un asiento en el libro inalterable (cadena sst_election:{id}).
 * - RN-SST-20 · La instalación se hace dentro de sst_instalacion_dias_habiles; tarde, queda marcada.
 */
final class Elections
{
    public const BOARD_ROLES = ['board_president', 'board_secretary', 'board_member'];

    private M $machine;

    public function __construct(
        private readonly SstSupport $support,
        private readonly AuditLogger $audit,
        private readonly OutboxService $outbox,
        private readonly ComplianceLedger $ledger,
        private readonly Committees $committees,
    ) {
        $this->machine = new M;
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return list<array<string, mixed>>
     */
    public function list(array $filters): array
    {
        $q = DB::table('sst_committee_elections');
        foreach (['legal_entity_id', 'site_id', 'status', 'body_kind'] as $f) {
            if (isset($filters[$f])) {
                $q->where($f, $filters[$f]);
            }
        }

        return array_values($q->orderByDesc('created_at')->get()->map(fn (\stdClass $e): array => $this->present($e, false, null))->all());
    }

    /**
     * @return array<string, mixed>
     */
    public function show(string $id, ?string $userId = null): array
    {
        return $this->present($this->find($id), true, $userId);
    }

    /**
     * Planifica el proceso: dotación, tamaño del órgano y plazos de las etapas (RN-SST-13).
     *
     * @param  array<string, mixed>  $in
     * @return array<string, mixed>
     */
    public function create(array $in, string $userId): array
    {
        $entity = (string) SstSupport::ref('legal_entities', $in['legal_entity_id'] ?? null, 'legal_entity_id', true);
        $site = SstSupport::ref('sites', $in['site_id'] ?? null, 'site_id');
        $kind = (string) SstSupport::enum($in, 'body_kind', Committees::KINDS, true);
        $outgoing = SstSupport::ref('sst_committees', $in['outgoing_committee_id'] ?? null, 'outgoing_committee_id');
        $date = (string) SstSupport::date($in['election_date'] ?? null, 'election_date', true);
        if ($date <= LocalDate::string()) {
            throw SstSupport::invalid('election_date', (string) trans('sst.elections.date_past'));
        }
        if ($kind === 'supervisor') {
            $total = 1;
            $seats = 1;
        } else {
            $total = (int) SstSupport::int($in, 'total_members', 2, 100, true);
            $min = $this->support->legalInt('sst_comite_miembros_min');
            $max = $this->support->legalInt('sst_comite_miembros_max');
            if ($total % 2 !== 0 || ($min !== null && $total < $min) || ($max !== null && $total > $max)) {
                throw SstSupport::invalid('total_members', (string) trans('sst.committees.size', ['min' => $min ?? '-', 'max' => $max ?? '-']));
            }
            $seats = intdiv($total, 2);
        }
        if (DB::table('sst_committee_elections')->where('legal_entity_id', $entity)->whereNotIn('status', ['installed', 'annulled'])
            ->when($site === null, fn ($q) => $q->whereNull('site_id'), fn ($q) => $q->where('site_id', $site))->exists()) {
            throw SstSupport::conflict('already_exists', (string) trans('sst.elections.open_exists'));
        }
        $row = ['legal_entity_id' => $entity, 'site_id' => $site, 'body_kind' => $kind, 'outgoing_committee_id' => $outgoing,
            'headcount_at_start' => SstSupport::headcount($entity, $site), 'total_members' => $total, 'worker_seats' => $seats,
            'convened_by' => SstSupport::enum($in, 'convened_by', ['majority_union', 'employer']), 'voting_mode' => SstSupport::enum($in, 'voting_mode', ['in_person', 'electronic'], false, 'in_person'),
            'election_date' => $date, 'stage_deadlines' => json_encode($this->plan($entity, $site, $date))];

        return DB::transaction(function () use ($row, $userId): array {
            $id = (string) DB::table('sst_committee_elections')->insertGetId(['tenant_id' => TenancyScope::requireTenant(), 'status' => 'planned'] + $row);
            $this->audit->record('sst_election.planned', 'sst_election', $id, null, ['body_kind' => $row['body_kind'], 'election_date' => $row['election_date']]);
            $this->stamp($id, 'planned', ['election_date' => $row['election_date'], 'headcount' => $row['headcount_at_start'], 'worker_seats' => $row['worker_seats']], $userId);

            return $this->show($id);
        });
    }

    /**
     * Avanza una etapa simple (comunicar, convocar, abrir inscripción, publicar candidatos, proclamar).
     *
     * @param  array<string, mixed>  $in
     * @return array<string, mixed>
     */
    public function advance(string $id, string $action, array $in, string $userId): array
    {
        $e = $this->find($id);
        $to = $this->machine->getNextState((string) $e->status, $action);
        $row = ['status' => $to];
        $extra = [];
        if ($action === M::CALL) {
            $row['convened_by'] = SstSupport::enum($in, 'convened_by', ['majority_union', 'employer'], $e->convened_by === null, $e->convened_by);
            $row['call_published_on'] = LocalDate::string();
        }
        if ($action === M::OPEN_NOMINATIONS) {
            $days = $this->support->legalInt('sst_eleccion_nominacion_dias_habiles');
            $row['nominations_close_on'] = SstSupport::date($in['nominations_close_on'] ?? null, 'nominations_close_on')
                ?? ($days === null ? null : $this->support->addWorkingDays((string) $e->legal_entity_id, $e->site_id === null ? null : (string) $e->site_id, LocalDate::string(), $days));
        }
        if ($action === M::PUBLISH_CANDIDATES) {
            $eligible = DB::table('sst_election_participants')->where('sst_committee_election_id', $id)->where('role', 'candidate')->whereIn('candidacy_status', ['registered', 'eligible'])->count();
            if ($eligible < (int) $e->worker_seats) {
                throw SstSupport::conflict('not_enough_candidates', (string) trans('sst.elections.not_enough_candidates', ['seats' => (int) $e->worker_seats]));
            }
            DB::table('sst_election_participants')->where('sst_committee_election_id', $id)->where('role', 'candidate')->where('candidacy_status', 'registered')->update(['candidacy_status' => 'eligible']);
            $row['candidates_published_on'] = LocalDate::string();
            $extra['candidates'] = $eligible;
        }
        if ($action === M::PROCLAIM) {
            $extra['elected'] = DB::table('sst_election_participants')->where('sst_committee_election_id', $id)->whereIn('result', ['elected_member', 'elected_alternate'])
                ->orderBy('employment_id')->get(['employment_id', 'result'])->map(fn ($p) => ['employment_id' => (string) $p->employment_id, 'result' => (string) $p->result])->all();
        }

        return $this->transition($e, $action, $row, $extra, $userId);
    }

    /**
     * Conforma la junta electoral.
     *
     * @param  array<string, mixed>  $in
     * @return array<string, mixed>
     */
    public function formBoard(string $id, array $in, string $userId): array
    {
        $e = $this->find($id);
        $to = $this->machine->getNextState((string) $e->status, M::FORM_BOARD);
        $board = $in['board'] ?? null;
        if (! is_array($board) || count($board) < 1 || ! array_is_list($board)) {
            throw SstSupport::invalid('board', (string) trans('sst.elections.board_required'));
        }
        $rows = [];
        foreach ($board as $n => $b) {
            if (! is_array($b)) {
                throw SstSupport::invalid("board.{$n}", (string) trans('sst.elections.board_required'));
            }
            $emp = (string) SstSupport::ref('employments', $b['employment_id'] ?? null, "board.{$n}.employment_id", true);
            $rows[$emp] = (string) SstSupport::enum($b, 'role', self::BOARD_ROLES, false, 'board_member');
        }

        return DB::transaction(function () use ($e, $rows, $to, $userId): array {
            foreach ($rows as $emp => $role) {
                DB::table('sst_election_participants')->insert(['tenant_id' => TenancyScope::requireTenant(), 'sst_committee_election_id' => $e->id, 'employment_id' => $emp, 'role' => $role]);
            }

            return $this->transition($e, M::FORM_BOARD, ['status' => $to], ['board' => array_keys($rows)], $userId, false);
        });
    }

    /**
     * Inscribe un candidato. RN-SST-15 · quien integra la junta no puede postular (409).
     *
     * @param  array<string, mixed>  $in
     * @return array<string, mixed>
     */
    public function registerCandidate(string $id, array $in): array
    {
        $e = $this->find($id);
        if ((string) $e->status !== 'nominations') {
            throw SstSupport::conflict('invalid_transition', (string) trans('sst.elections.not_in_nominations'));
        }
        $emp = (string) SstSupport::ref('employments', $in['employment_id'] ?? null, 'employment_id', true);
        $existing = DB::table('sst_election_participants')->where('sst_committee_election_id', $id)->where('employment_id', $emp)->first();
        if ($existing !== null) {
            throw SstSupport::conflict(in_array($existing->role, self::BOARD_ROLES, true) ? 'board_member_candidate' : 'already_exists',
                (string) trans(in_array($existing->role, self::BOARD_ROLES, true) ? 'sst.elections.board_member_candidate' : 'sst.elections.already_candidate'));
        }
        if (DB::table('employments')->where('id', $emp)->value('legal_entity_id') !== $e->legal_entity_id) {
            throw SstSupport::invalid('employment_id', (string) trans('sst.elections.other_entity'));
        }
        DB::transaction(function () use ($e, $emp): void {
            DB::table('sst_election_participants')->insert(['tenant_id' => TenancyScope::requireTenant(), 'sst_committee_election_id' => $e->id, 'employment_id' => $emp,
                'role' => 'candidate', 'candidacy_status' => 'registered', 'votes' => 0]);
            $this->audit->record('sst_election.candidate_registered', 'sst_election', (string) $e->id, null, ['employment_id' => $emp]);
        });

        return $this->show($id);
    }

    /**
     * Abre la votación y arma el padrón con los trabajadores vigentes.
     *
     * @return array<string, mixed>
     */
    public function openVoting(string $id, string $userId): array
    {
        $e = $this->find($id);
        $to = $this->machine->getNextState((string) $e->status, M::OPEN_VOTING);

        return DB::transaction(function () use ($e, $to, $userId): array {
            $day = LocalDate::string();
            $q = DB::table('employments as x')->where('x.legal_entity_id', $e->legal_entity_id)->whereNull('x.deleted_at')->whereIn('x.status', ['active', 'suspended', 'terminating'])
                ->where('x.hire_date', '<=', $day);
            if ($e->site_id !== null) {
                $q->whereExists(fn ($s) => $s->from('employment_assignments as a')->whereColumn('a.employment_id', 'x.id')->where('a.site_id', $e->site_id)
                    ->whereNull('a.deleted_at')->where('a.valid_from', '<=', $day)->where(fn ($w) => $w->whereNull('a.valid_to')->orWhere('a.valid_to', '>=', $day)));
            }
            $voters = 0;
            foreach ($q->pluck('x.id') as $emp) {
                DB::table('sst_election_voters')->insertOrIgnore(['tenant_id' => TenancyScope::requireTenant(), 'sst_committee_election_id' => $e->id, 'employment_id' => $emp]);
                $voters++;
            }

            return $this->transition($e, M::OPEN_VOTING, ['status' => $to], ['voters' => $voters], $userId, false);
        });
    }

    /**
     * RN-SST-14 · Voto secreto: marca al votante en el padrón (solo la fecha) y suma uno al candidato, en la misma
     * transacción y sin guardar el vínculo entre ambos. La auditoría registra que se votó, no por quién.
     *
     * @param  array<string, mixed>  $in
     * @return array<string, mixed>
     */
    public function vote(string $id, array $in, string $userId): array
    {
        $e = $this->find($id);
        if ((string) $e->status !== 'voting') {
            throw SstSupport::conflict('invalid_transition', (string) trans('sst.elections.not_voting'));
        }
        $employment = SstSupport::employmentOfUser($userId);
        $voter = $employment === null ? null : DB::table('sst_election_voters')->where('sst_committee_election_id', $id)->where('employment_id', $employment)->first();
        if ($voter === null) {
            throw SstSupport::conflict('not_in_roll', (string) trans('sst.elections.not_in_roll'));
        }
        if ($voter->voted_on !== null) {
            throw SstSupport::conflict('already_voted', (string) trans('sst.elections.already_voted'));
        }
        $candidate = $in['candidate_id'] ?? null;
        if (! SstSupport::isUuid($candidate) || ! DB::table('sst_election_participants')->where('id', $candidate)->where('sst_committee_election_id', $id)
            ->where('role', 'candidate')->where('candidacy_status', 'eligible')->exists()) {
            throw SstSupport::invalid('candidate_id', (string) trans('sst.validation.reference', ['field' => 'candidate_id']));
        }
        DB::transaction(function () use ($id, $voter, $candidate): void {
            $updated = DB::table('sst_election_voters')->where('id', $voter->id)->whereNull('voted_on')->update(['voted_on' => LocalDate::string()]);
            if ($updated !== 1) {
                throw SstSupport::conflict('already_voted', (string) trans('sst.elections.already_voted'));
            }
            DB::table('sst_election_participants')->where('id', $candidate)->increment('votes');
            $this->audit->record('sst_election.vote_cast', 'sst_election', $id, null, ['voted' => true]);
        });

        return ['election_id' => $id, 'voted' => true];
    }

    /**
     * Escrutinio: ordena por votos; los primeros ocupan los cargos titulares y los siguientes las suplencias.
     *
     * @return array<string, mixed>
     */
    public function count(string $id, string $userId): array
    {
        $e = $this->find($id);
        $to = $this->machine->getNextState((string) $e->status, M::COUNT);
        $seats = (int) $e->worker_seats;

        return DB::transaction(function () use ($e, $to, $seats, $userId): array {
            $candidates = DB::table('sst_election_participants')->where('sst_committee_election_id', $e->id)->where('role', 'candidate')->where('candidacy_status', 'eligible')
                ->orderByDesc('votes')->orderBy('created_at')->get();
            $tally = [];
            foreach ($candidates as $n => $c) {
                $result = $n < $seats ? 'elected_member' : ($n < $seats * 2 ? 'elected_alternate' : 'not_elected');
                DB::table('sst_election_participants')->where('id', $c->id)->update(['result' => $result]);
                $tally[] = ['employment_id' => (string) $c->employment_id, 'votes' => (int) $c->votes, 'result' => $result];
            }
            $cast = DB::table('sst_election_voters')->where('sst_committee_election_id', $e->id)->whereNotNull('voted_on')->count();

            return $this->transition($e, M::COUNT, ['status' => $to, 'votes_cast' => $cast],
                ['votes_cast' => $cast, 'roll' => DB::table('sst_election_voters')->where('sst_committee_election_id', $e->id)->count(), 'tally' => $tally], $userId, false);
        });
    }

    /**
     * Instala el órgano: crea el comité (o supervisor) con los elegidos y los representantes del empleador.
     *
     * @param  array<string, mixed>  $in
     * @return array<string, mixed>
     */
    public function install(string $id, array $in, string $userId): array
    {
        $e = $this->find($id);
        $to = $this->machine->getNextState((string) $e->status, M::INSTALL);
        $members = [];
        foreach (DB::table('sst_election_participants')->where('sst_committee_election_id', $id)->whereIn('result', ['elected_member', 'elected_alternate'])->get() as $p) {
            $members[] = ['employment_id' => (string) $p->employment_id, 'represents' => 'workers',
                'role' => $p->result === 'elected_alternate' ? 'alternate' : ((string) $e->body_kind === 'supervisor' ? 'supervisor' : 'member'), 'starts_on' => LocalDate::string()];
        }
        if ((string) $e->body_kind !== 'supervisor') {
            $employer = $in['employer_members'] ?? null;
            if (! is_array($employer) || count($employer) !== (int) $e->worker_seats || ! array_is_list($employer)) {
                throw SstSupport::invalid('employer_members', (string) trans('sst.elections.employer_members', ['seats' => (int) $e->worker_seats]));
            }
            foreach ($employer as $n => $m) {
                $emp = is_array($m) ? SstSupport::ref('employments', $m['employment_id'] ?? null, "employer_members.{$n}.employment_id", true) : null;
                if ($emp === null || in_array($emp, array_column($members, 'employment_id'), true)) {
                    throw SstSupport::invalid("employer_members.{$n}.employment_id", (string) trans('sst.committees.member_exists'));
                }
                $members[] = ['employment_id' => $emp, 'represents' => 'employer', 'role' => SstSupport::enum($m, 'role', ['president', 'secretary', 'member'], false, 'member'),
                    'starts_on' => LocalDate::string()];
            }
        }
        $proclaimed = $this->stageDate($id, 'proclaimed');
        $days = $this->support->legalInt('sst_instalacion_dias_habiles');
        $limit = $proclaimed === null || $days === null ? null : $this->support->addWorkingDays((string) $e->legal_entity_id, $e->site_id === null ? null : (string) $e->site_id, $proclaimed, $days);
        $late = $limit !== null && LocalDate::string() > $limit;

        return DB::transaction(function () use ($e, $to, $members, $limit, $late, $userId): array {
            $committee = $this->committees->install((string) $e->legal_entity_id, $e->site_id === null ? null : (string) $e->site_id, (string) $e->body_kind,
                LocalDate::string(), $members, $e->outgoing_committee_id === null ? null : (string) $e->outgoing_committee_id);
            $this->outbox->record(DomainEventTypes::SST_COMMITTEE_INSTALLED, 'sst_committee', $committee, ['committee_id' => $committee, 'election_id' => (string) $e->id,
                'legal_entity_id' => (string) $e->legal_entity_id]);

            return $this->transition($e, M::INSTALL, ['status' => $to, 'resulting_committee_id' => $committee, 'installed_on' => LocalDate::string()],
                ['committee_id' => $committee, 'install_limit' => $limit, 'late' => $late], $userId, false);
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function annul(string $id, ?string $reason, string $userId): array
    {
        $e = $this->find($id);
        $to = $this->machine->getNextState((string) $e->status, M::ANNUL);
        if ($reason === null) {
            throw SstSupport::invalid('reason', (string) trans('sst.validation.reason_required'));
        }

        return $this->transition($e, M::ANNUL, ['status' => $to, 'annul_reason' => $reason], ['reason' => $reason], $userId);
    }

    /**
     * Elección abierta a la votación de un colaborador (portal): candidatos elegibles y si ya votó.
     *
     * @return list<array<string, mixed>>
     */
    public function mine(string $userId): array
    {
        $employment = SstSupport::employmentOfUser($userId);
        if ($employment === null) {
            return [];
        }
        $out = [];
        $rows = DB::table('sst_committee_elections as e')->join('sst_election_voters as v', 'v.sst_committee_election_id', '=', 'e.id')
            ->where('v.employment_id', $employment)->whereIn('e.status', ['candidates_published', 'voting', 'counted', 'proclaimed'])->get(['e.*', 'v.voted_on']);
        foreach ($rows as $e) {
            $out[] = $this->present($e, true, $userId) + ['has_voted' => $e->voted_on !== null];
        }

        return $out;
    }

    /**
     * @return array<string, mixed>
     */
    public function present(\stdClass $e, bool $detail, ?string $userId): array
    {
        $counted = in_array((string) $e->status, ['counted', 'proclaimed', 'installed'], true);
        $out = [
            'id' => (string) $e->id, 'legal_entity_id' => (string) $e->legal_entity_id, 'site_id' => $e->site_id === null ? null : (string) $e->site_id,
            'body_kind' => (string) $e->body_kind, 'headcount_at_start' => (int) $e->headcount_at_start, 'total_members' => (int) $e->total_members,
            'worker_seats' => (int) $e->worker_seats, 'convened_by' => $e->convened_by, 'voting_mode' => $e->voting_mode,
            'election_date' => $e->election_date === null ? null : substr((string) $e->election_date, 0, 10),
            'nominations_close_on' => $e->nominations_close_on === null ? null : substr((string) $e->nominations_close_on, 0, 10),
            'stage_deadlines' => $e->stage_deadlines === null ? (object) [] : json_decode((string) $e->stage_deadlines, true),
            'outgoing_committee_id' => $e->outgoing_committee_id === null ? null : (string) $e->outgoing_committee_id,
            'resulting_committee_id' => $e->resulting_committee_id === null ? null : (string) $e->resulting_committee_id,
            'votes_cast' => $e->votes_cast === null ? null : (int) $e->votes_cast, 'installed_on' => $e->installed_on === null ? null : substr((string) $e->installed_on, 0, 10),
            'annul_reason' => $e->annul_reason, 'status' => (string) $e->status, 'allowed_actions' => $this->machine->allowedActions((string) $e->status),
            'created_at' => $e->created_at, 'updated_at' => $e->updated_at,
        ];
        if ($detail) {
            $out['board'] = array_values(DB::table('sst_election_participants')->where('sst_committee_election_id', $e->id)->whereIn('role', self::BOARD_ROLES)->get()
                ->map(fn ($p) => ['id' => (string) $p->id, 'employment_id' => (string) $p->employment_id, 'person_name' => SstSupport::personName((string) $p->employment_id), 'role' => (string) $p->role])->all());
            $out['candidates'] = array_values(DB::table('sst_election_participants')->where('sst_committee_election_id', $e->id)->where('role', 'candidate')->orderBy('created_at')->get()
                ->map(fn ($p) => ['id' => (string) $p->id, 'employment_id' => (string) $p->employment_id, 'person_name' => SstSupport::personName((string) $p->employment_id),
                    'candidacy_status' => $p->candidacy_status, 'votes' => $counted ? (int) $p->votes : null, 'result' => $counted ? $p->result : null])->all());
            $out['roll_size'] = DB::table('sst_election_voters')->where('sst_committee_election_id', $e->id)->count();
            $out['ledger'] = array_map(fn (array $l): array => ['seq' => $l['seq'], 'entry_type' => $l['entry_type'], 'entry_hash' => $l['entry_hash'], 'occurred_at' => $l['occurred_at']],
                $this->ledger->entriesFor('sst_election', (string) $e->id));
        }

        return $out;
    }

    public function find(string $id): \stdClass
    {
        $e = SstSupport::isUuid($id) ? DB::table('sst_committee_elections')->where('id', $id)->first() : null;
        if ($e === null) {
            throw SstSupport::notFound();
        }

        return $e;
    }

    /**
     * RN-SST-13 · Plan de plazos con los parámetros legales vigentes (con su marca de «por validar»).
     *
     * @return array<string, mixed>
     */
    private function plan(string $entity, ?string $site, string $electionDate): array
    {
        $out = [];
        foreach (['sst_eleccion_aviso_dias' => 'days', 'sst_eleccion_convocatoria_sindicato_dias' => 'days', 'sst_eleccion_nominacion_dias_habiles' => 'working_days',
            'sst_eleccion_tachas_horas' => 'hours', 'sst_eleccion_personeros_dias_habiles' => 'working_days', 'sst_instalacion_dias_habiles' => 'working_days'] as $code => $unit) {
            $p = $this->support->legal($code);
            $out[$code] = ['value' => $p['value'] ?? null, 'unit' => $unit, 'pending_validation' => $p === null ? true : (bool) $p['pending_validation']];
        }
        $notice = $out['sst_eleccion_aviso_dias']['value'];
        $out['communicate_by'] = is_numeric($notice) ? CarbonImmutable::parse($electionDate)->subDays((int) $notice)->toDateString() : null;
        $union = $out['sst_eleccion_convocatoria_sindicato_dias']['value'];
        $out['union_call_by'] = $out['communicate_by'] !== null && is_numeric($union) ? CarbonImmutable::parse($out['communicate_by'])->addDays((int) $union)->toDateString() : null;
        $out['election_date'] = $electionDate;

        return $out;
    }

    /**
     * Cambia de etapa: estado, auditoría, asiento en el libro y evento.
     *
     * @param  array<string, mixed>  $row
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function transition(\stdClass $e, string $action, array $row, array $extra, string $userId, bool $ownTransaction = true): array
    {
        $run = function () use ($e, $action, $row, $extra, $userId): array {
            DB::table('sst_committee_elections')->where('id', $e->id)->update($row);
            $this->audit->record('sst_election.'.$action, 'sst_election', (string) $e->id, ['status' => $e->status], ['status' => $row['status']] + array_intersect_key($extra, ['reason' => 1]),
                is_string($extra['reason'] ?? null) ? $extra['reason'] : null);
            $this->stamp((string) $e->id, (string) $row['status'], $extra, $userId);
            $this->outbox->record(DomainEventTypes::SST_ELECTION_STAGE_CHANGED, 'sst_election', (string) $e->id, ['election_id' => (string) $e->id, 'stage' => (string) $row['status'], 'action' => $action]);

            return $this->show((string) $e->id);
        };

        return $ownTransaction ? DB::transaction($run) : $run();
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function stamp(string $id, string $stage, array $payload, string $userId): void
    {
        $retain = $this->support->legalInt('sst_conservacion_otros_anios');
        $this->ledger->append('sst_election:'.$id, 'sst.election.'.$stage, 'sst_election', $id, ['election_id' => $id, 'stage' => $stage, 'at' => now()->toIso8601String()] + $payload,
            $userId, $retain === null ? null : LocalDate::today()->addYears($retain)->toDateString());
    }

    private function stageDate(string $id, string $stage): ?string
    {
        foreach ($this->ledger->entriesFor('sst_election', $id) as $l) {
            if ($l['entry_type'] === 'sst.election.'.$stage) {
                return substr((string) $l['occurred_at'], 0, 10);
            }
        }

        return null;
    }
}
