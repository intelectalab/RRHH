<?php

/**
 * SST-7 · SST-10 · SST-11 · Comité o supervisor, proceso electoral y sesiones con libro de actas.
 *
 * «Hoy» es el viernes 11 de diciembre de 2026. La empresa tiene a Marta (jefa) y Juan; se suman colaboradores
 * para llegar a los umbrales. Rosa (SST) conduce los procesos.
 */

use App\Modules\Sst\Application\Meetings;
use App\Shared\Compliance\ComplianceLedger;
use App\Shared\LegalParameters\LegalParameters;
use App\Shared\Tenancy\TenancyScope;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\AttendanceFixtures as F;
use Tests\Support\IdentityFixtures;

uses(DatabaseTransactions::class);

const SSC_TENANT = 'aaaaaaaa-5573-4000-8000-00000000000a';
const SSC_OTHER = 'bbbbbbbb-5573-4000-8000-00000000000b';

beforeEach(function (): void {
    if (DB::getDriverName() !== 'pgsql') {
        test()->markTestSkipped('Requiere PostgreSQL.');
    }
    $this->travelTo(CarbonImmutable::parse('2026-12-11 10:00:00'));
    $this->freezeSecond();
    TenancyScope::clear();
    app(LegalParameters::class)->sync('PE');
    F::tenant(SSC_TENANT, 'ssc-org');
    F::tenant(SSC_OTHER, 'ssc-otra');
    $this->org = F::organization(SSC_TENANT);
    $this->sst = F::user(SSC_TENANT, 'sst');
    $this->hr = F::user(SSC_TENANT, 'rrhh');
    $this->employee = F::user(SSC_TENANT, 'empleado', $this->org['person']);
    $this->outsider = F::user(SSC_OTHER, 'sst');
});

afterEach(function (): void {
    TenancyScope::clear();
});

/**
 * @param  array<string, mixed>  $body
 */
function ssc($user, string $method, string $path, array $body = []): TestResponse
{
    return F::call($user, (string) $user->tenant_id, $method, $path, $body);
}

/**
 * Agrega colaboradores vigentes a la empresa y devuelve sus relaciones laborales.
 *
 * @return list<string>
 */
function sscHire(object $t, int $n): array
{
    return TenancyScope::runAs(SSC_TENANT, function () use ($t, $n): array {
        $out = [];
        for ($i = 0; $i < $n; $i++) {
            $person = (string) DB::table('people')->insertGetId(['tenant_id' => SSC_TENANT, 'first_names' => 'Colaborador', 'paternal_surname' => 'N'.$i]);
            $emp = (string) DB::table('employments')->insertGetId(['tenant_id' => SSC_TENANT, 'person_id' => $person, 'legal_entity_id' => $t->org['entity'],
                'employee_code' => 'C'.Str::random(6), 'hire_date' => '2025-01-01', 'status' => 'active']);
            $out[] = $emp;
        }

        return $out;
    });
}

/** Usuario con rol de SST asociado a la persona de una relación laboral (para firmar actas). */
function sscSigner(string $employment)
{
    $person = TenancyScope::runAs(SSC_TENANT, fn () => (string) DB::table('employments')->where('id', $employment)->value('person_id'));

    return F::user(SSC_TENANT, 'sst', $person);
}

it('SST-7 · indica comité o supervisor con la dotación y el parámetro vigente (mayor o igual)', function (): void {
    $r = ssc($this->hr, 'GET', '/sst/committee-requirement?legal_entity_id='.$this->org['entity']);
    $this->assertMatchesOpenApi($r, 'GET', '/sst/committee-requirement', 200);
    expect($r->json('data.headcount'))->toBe(2)->and($r->json('data.threshold'))->toBe(20)->and($r->json('data.requires'))->toBe('supervisor');
    sscHire($this, 18);
    $r = ssc($this->hr, 'GET', '/sst/committee-requirement?legal_entity_id='.$this->org['entity']);
    expect($r->json('data.headcount'))->toBe(20)->and($r->json('data.requires'))->toBe('committee')->and($r->json('data.explanation'))->toContain('20');
    $bad = ssc($this->hr, 'GET', '/sst/committee-requirement');
    $this->assertMatchesOpenApi($bad, 'GET', '/sst/committee-requirement', 422);
});

it('SST-7 · registra un comité paritario con mandato legal y declara vacancias', function (): void {
    [$a, $b] = sscHire($this, 2);
    $members = [['employment_id' => $this->org['bossEmployment'], 'represents' => 'employer', 'role' => 'president'], ['employment_id' => $a, 'represents' => 'employer'],
        ['employment_id' => $this->org['employment'], 'represents' => 'workers', 'role' => 'secretary'], ['employment_id' => $b, 'represents' => 'workers']];
    $odd = ssc($this->sst, 'POST', '/sst/committees', ['legal_entity_id' => $this->org['entity'], 'kind' => 'committee', 'term_start' => '2026-12-01', 'members' => array_slice($members, 0, 3)]);
    $this->assertMatchesOpenApi($odd, 'POST', '/sst/committees', 422);
    $c = ssc($this->sst, 'POST', '/sst/committees', ['legal_entity_id' => $this->org['entity'], 'kind' => 'committee', 'term_start' => '2026-12-01', 'members' => $members]);
    $this->assertMatchesOpenApi($c, 'POST', '/sst/committees', 201);
    expect($c->json('data.parity_ok'))->toBeTrue()->and($c->json('data.term_end'))->toBe('2028-11-30');
    $id = $c->json('data.id');
    $long = ssc($this->sst, 'PATCH', "/sst/committees/{$id}", ['term_end' => '2030-01-01']);
    $this->assertMatchesOpenApi($long, 'PATCH', '/sst/committees/{id}', 422);

    $member = $c->json('data.members.3.id');
    $v = ssc($this->sst, 'POST', "/sst/committee-members/{$member}/declare-vacancy", ['reason' => 'Renuncia al cargo']);
    $this->assertMatchesOpenApi($v, 'POST', '/sst/committee-members/{id}/declare-vacancy', 200);
    $this->travelTo(CarbonImmutable::parse('2026-12-12 10:00:00'));
    expect(ssc($this->sst, 'GET', "/sst/committees/{$id}")->json('data.parity_ok'))->toBeFalse();
    expect(ssc($this->sst, 'POST', "/sst/committee-members/{$member}/declare-vacancy", ['reason' => 'x'])->status())->toBe(409);
    $add = ssc($this->sst, 'POST', "/sst/committees/{$id}/members", ['employment_id' => $b, 'represents' => 'workers', 'role' => 'member']);
    $this->assertMatchesOpenApi($add, 'POST', '/sst/committees/{id}/members', 200);
    expect($add->json('data.parity_ok'))->toBeTrue();

    expect(ssc($this->hr, 'POST', '/sst/committees', [])->status())->toBe(403);
    expect(ssc($this->outsider, 'GET', "/sst/committees/{$id}")->status())->toBe(404);
});

it('SST-10 · conduce la elección con voto secreto, junta sin candidatos, libro inalterable e instalación', function (): void {
    $staff = sscHire($this, 22);
    $e = ssc($this->sst, 'POST', '/sst/elections', ['legal_entity_id' => $this->org['entity'], 'body_kind' => 'committee', 'total_members' => 4, 'election_date' => '2027-02-15', 'voting_mode' => 'in_person']);
    $this->assertMatchesOpenApi($e, 'POST', '/sst/elections', 201);
    $id = $e->json('data.id');
    expect($e->json('data.worker_seats'))->toBe(2)->and($e->json('data.headcount_at_start'))->toBe(24)
        ->and($e->json('data.stage_deadlines.communicate_by'))->toBe('2026-12-17');
    $odd = ssc($this->sst, 'POST', '/sst/elections', ['legal_entity_id' => $this->org['entity'], 'body_kind' => 'committee', 'total_members' => 5, 'election_date' => '2027-02-15']);
    $this->assertMatchesOpenApi($odd, 'POST', '/sst/elections', 422);

    $early = ssc($this->sst, 'POST', "/sst/elections/{$id}/open-voting");
    $this->assertMatchesOpenApi($early, 'POST', '/sst/elections/{id}/open-voting', 409);
    $this->assertMatchesOpenApi(ssc($this->sst, 'POST', "/sst/elections/{$id}/communicate"), 'POST', '/sst/elections/{id}/communicate', 200);
    ssc($this->sst, 'POST', "/sst/elections/{$id}/call", ['convened_by' => 'employer'])->assertOk();
    ssc($this->sst, 'POST', "/sst/elections/{$id}/form-board", ['board' => [['employment_id' => $staff[0], 'role' => 'board_president'], ['employment_id' => $staff[1], 'role' => 'board_secretary']]])->assertOk();
    $n = ssc($this->sst, 'POST', "/sst/elections/{$id}/open-nominations");
    expect($n->json('data.nominations_close_on'))->not->toBeNull();

    // RN-SST-15 · Un integrante de la junta no puede postular.
    $boardCandidate = ssc($this->sst, 'POST', "/sst/elections/{$id}/candidates", ['employment_id' => $staff[0]]);
    $this->assertMatchesOpenApi($boardCandidate, 'POST', '/sst/elections/{id}/candidates', 409);
    expect($boardCandidate->json('error.code'))->toBe('board_member_candidate');
    foreach ([$staff[2], $staff[3], $staff[4], $staff[5], $this->org['bossEmployment']] as $cand) {
        $this->assertMatchesOpenApi(ssc($this->sst, 'POST', "/sst/elections/{$id}/candidates", ['employment_id' => $cand]), 'POST', '/sst/elections/{id}/candidates', 201);
    }
    ssc($this->sst, 'POST', "/sst/elections/{$id}/publish-candidates")->assertOk();
    $open = ssc($this->sst, 'POST', "/sst/elections/{$id}/open-voting");
    expect($open->json('data.roll_size'))->toBe(24);

    // RN-SST-14 · El colaborador vota una vez; el padrón no guarda por quién votó.
    $mine = ssc($this->employee, 'GET', '/me/sst-elections');
    $this->assertMatchesOpenApi($mine, 'GET', '/me/sst-elections', 200);
    $candidates = collect($mine->json('data.0.candidates'));
    $target = $candidates->firstWhere('employment_id', $staff[2])['id'];
    $vote = ssc($this->employee, 'POST', "/sst/elections/{$id}/votes", ['candidate_id' => $target]);
    $this->assertMatchesOpenApi($vote, 'POST', '/sst/elections/{id}/votes', 201);
    $twice = ssc($this->employee, 'POST', "/sst/elections/{$id}/votes", ['candidate_id' => $target]);
    $this->assertMatchesOpenApi($twice, 'POST', '/sst/elections/{id}/votes', 409);
    expect($twice->json('error.code'))->toBe('already_voted');
    $voters = [];
    foreach ([6, 7, 8, 9, 10, 11] as $k) {
        $voters[$k] = F::user(SSC_TENANT, 'empleado', TenancyScope::runAs(SSC_TENANT, fn () => (string) DB::table('employments')->where('id', $staff[$k])->value('person_id')));
    }
    $invalid = ssc($voters[6], 'POST', "/sst/elections/{$id}/votes", ['candidate_id' => (string) Str::uuid()]);
    $this->assertMatchesOpenApi($invalid, 'POST', '/sst/elections/{id}/votes', 422);
    foreach ([[6, $staff[2]], [7, $staff[3]], [8, $staff[3]], [9, $staff[4]], [10, $staff[2]], [11, $staff[5]]] as [$k, $cand]) {
        ssc($voters[$k], 'POST', "/sst/elections/{$id}/votes", ['candidate_id' => $candidates->firstWhere('employment_id', $cand)['id']])->assertCreated();
    }
    TenancyScope::runAs(SSC_TENANT, function () use ($id): void {
        expect(array_keys((array) DB::table('sst_election_voters')->where('sst_committee_election_id', $id)->first()))->not->toContain('sst_election_participant_id', 'candidate_id');
        expect(DB::table('audit_events')->where('entity_id', $id)->where('action', 'sst_election.vote_cast')->pluck('after_data')->implode(' '))->not->toContain('candidate');
    });

    $count = ssc($this->sst, 'POST', "/sst/elections/{$id}/count");
    $this->assertMatchesOpenApi($count, 'POST', '/sst/elections/{id}/count', 200);
    expect($count->json('data.votes_cast'))->toBe(7);
    $tally = collect($count->json('data.candidates'));
    expect($tally->firstWhere('employment_id', $staff[2])['result'])->toBe('elected_member')->and($tally->firstWhere('employment_id', $staff[2])['votes'])->toBe(3)
        ->and($tally->firstWhere('employment_id', $staff[3])['result'])->toBe('elected_member');
    ssc($this->sst, 'POST', "/sst/elections/{$id}/proclaim")->assertOk();
    $noEmployer = ssc($this->sst, 'POST', "/sst/elections/{$id}/install", ['employer_members' => [['employment_id' => $staff[12]]]]);
    $this->assertMatchesOpenApi($noEmployer, 'POST', '/sst/elections/{id}/install', 422);
    $inst = ssc($this->sst, 'POST', "/sst/elections/{$id}/install", ['employer_members' => [['employment_id' => $staff[12], 'role' => 'president'], ['employment_id' => $staff[13]]]]);
    $this->assertMatchesOpenApi($inst, 'POST', '/sst/elections/{id}/install', 200);
    $committee = ssc($this->sst, 'GET', '/sst/committees/'.$inst->json('data.resulting_committee_id'));
    expect($committee->json('data.parity_ok'))->toBeTrue()->and($committee->json('data.members_count'))->toBe(4);

    // Cada etapa dejó un asiento encadenado en el libro inalterable.
    $ledger = $inst->json('data.ledger');
    expect(count($ledger))->toBe(10)->and(TenancyScope::runAs(SSC_TENANT, fn () => app(ComplianceLedger::class)->verifyChain('sst_election:'.$id))['valid'])->toBeTrue();
    $annul = ssc($this->sst, 'POST', "/sst/elections/{$id}/annul", ['reason' => 'x']);
    $this->assertMatchesOpenApi($annul, 'POST', '/sst/elections/{id}/annul', 409);
    expect(ssc($this->hr, 'POST', "/sst/elections/{$id}/annul", ['reason' => 'x'])->status())->toBe(403);
    expect(ssc($this->outsider, 'GET', "/sst/elections/{$id}")->status())->toBe(404);
});

it('SST-11 · sesión con quórum, acta firmada por los asistentes en el libro y acuerdos como tareas', function (): void {
    [$a, $b] = sscHire($this, 2);
    $c = ssc($this->sst, 'POST', '/sst/committees', ['legal_entity_id' => $this->org['entity'], 'kind' => 'committee', 'term_start' => '2026-11-01', 'members' => [
        ['employment_id' => $this->org['bossEmployment'], 'represents' => 'employer', 'role' => 'president'], ['employment_id' => $a, 'represents' => 'employer'],
        ['employment_id' => $this->org['employment'], 'represents' => 'workers', 'role' => 'secretary'], ['employment_id' => $b, 'represents' => 'workers']]]);
    $members = collect($c->json('data.members'))->keyBy('employment_id');
    $m = ssc($this->sst, 'POST', '/sst/committee-meetings', ['sst_committee_id' => $c->json('data.id'), 'held_on' => '2026-12-11', 'agenda' => 'Revisión de accidentes']);
    $this->assertMatchesOpenApi($m, 'POST', '/sst/committee-meetings', 201);
    $id = $m->json('data.id');
    $early = ssc($this->sst, 'POST', "/sst/committee-meetings/{$id}/record-session", ['attendance' => []]);
    $this->assertMatchesOpenApi($early, 'POST', '/sst/committee-meetings/{id}/record-session', 409);
    $this->assertMatchesOpenApi(ssc($this->sst, 'POST', "/sst/committee-meetings/{$id}/call"), 'POST', '/sst/committee-meetings/{id}/call', 200);

    $att = fn (array $present) => array_values($members->map(fn ($x) => ['member_id' => $x['id'], 'attendance' => in_array($x['employment_id'], $present, true) ? 'present' : 'absent'])->all());
    $noQ = ssc($this->sst, 'POST', "/sst/committee-meetings/{$id}/record-session", ['attendance' => $att([$a])]);
    $this->assertMatchesOpenApi($noQ, 'POST', '/sst/committee-meetings/{id}/record-session', 409);
    expect($noQ->json('error.code'))->toBe('no_quorum');
    $held = ssc($this->sst, 'POST', "/sst/committee-meetings/{$id}/record-session", ['attendance' => $att([$this->org['bossEmployment'], $b, $a])]);
    $this->assertMatchesOpenApi($held, 'POST', '/sst/committee-meetings/{id}/record-session', 200);
    expect($held->json('data.quorum_required'))->toBe(3)->and($held->json('data.quorum_present'))->toBe(3);

    $draft = ssc($this->sst, 'POST', "/sst/committee-meetings/{$id}/draft-minutes", ['minutes_text' => 'Se revisaron los accidentes del mes.',
        'agreements' => [['description' => 'Comprar arneses', 'responsible_user_id' => $this->hr->id, 'due_on' => '2026-12-31']]]);
    $this->assertMatchesOpenApi($draft, 'POST', '/sst/committee-meetings/{id}/draft-minutes', 200);

    $outsiderSign = ssc($this->sst, 'POST', "/sst/committee-meetings/{$id}/sign-minutes");
    $this->assertMatchesOpenApi($outsiderSign, 'POST', '/sst/committee-meetings/{id}/sign-minutes', 409);
    expect($outsiderSign->json('error.code'))->toBe('not_attendee');
    foreach ([$this->org['bossEmployment'], $b, $a] as $emp) {
        $s = ssc(sscSigner($emp), 'POST', "/sst/committee-meetings/{$id}/sign-minutes");
        $this->assertMatchesOpenApi($s, 'POST', '/sst/committee-meetings/{id}/sign-minutes', 200);
    }
    expect($s->json('data.status'))->toBe('minutes_signed')->and($s->json('data.minutes_hash'))->toHaveLength(64)->and($s->json('data.minutes_ledger_entry_id'))->not->toBeNull();
    $task = $s->json('data.agreements.0.task_id');
    expect(TenancyScope::runAs(SSC_TENANT, fn () => DB::table('hr_tasks')->where('id', $task)->value('assignee_user_id')))->toBe($this->hr->id);
    // RN-SST-18 · El acta firmada no se edita.
    $edit = ssc($this->sst, 'POST', "/sst/committee-meetings/{$id}/draft-minutes", ['minutes_text' => 'Otro texto']);
    $this->assertMatchesOpenApi($edit, 'POST', '/sst/committee-meetings/{id}/draft-minutes', 409);
    TenancyScope::runAs(SSC_TENANT, function () use ($s): void {
        expect(fn () => DB::transaction(fn () => DB::table('compliance_ledger_entries')->where('id', $s->json('data.minutes_ledger_entry_id'))->update(['entry_type' => 'x'])))->toThrow(Exception::class);
    });

    // El colaborador que no integra el comité no ve sus sesiones; los de otra organización, tampoco.
    $other = F::user(SSC_TENANT, 'empleado');
    expect(ssc($other, 'GET', "/sst/committee-meetings/{$id}")->status())->toBe(404);
    expect(ssc($this->employee, 'GET', "/sst/committee-meetings/{$id}")->status())->toBe(200);
    expect(ssc($this->outsider, 'GET', "/sst/committee-meetings/{$id}")->status())->toBe(404);
    expect(ssc($this->hr, 'POST', "/sst/committee-meetings/{$id}/cancel", ['reason' => 'x'])->status())->toBe(403);
    IdentityFixtures::disableModule(SSC_TENANT, 'sst');
    expect(ssc($this->sst, 'GET', '/sst/committee-meetings')->json('error.code'))->toBe('module_not_enabled');
});

it('RN-SST-16 · RN-SST-17 · RN-SST-19 · sin quórum se reprograma; un mes sin sesión incumple; las inasistencias proponen vacancia', function (): void {
    [$a, $b] = sscHire($this, 2);
    $c = ssc($this->sst, 'POST', '/sst/committees', ['legal_entity_id' => $this->org['entity'], 'kind' => 'committee', 'term_start' => '2026-09-01', 'members' => [
        ['employment_id' => $this->org['bossEmployment'], 'represents' => 'employer'], ['employment_id' => $a, 'represents' => 'employer'],
        ['employment_id' => $this->org['employment'], 'represents' => 'workers'], ['employment_id' => $b, 'represents' => 'workers']]]);
    $members = collect($c->json('data.members'))->keyBy('employment_id');
    $absentB = fn () => array_values($members->map(fn ($x) => ['member_id' => $x['id'], 'attendance' => $x['employment_id'] === $b ? 'absent' : 'present'])->all());
    foreach (['2026-09-15', '2026-10-15'] as $day) {
        $id = ssc($this->sst, 'POST', '/sst/committee-meetings', ['sst_committee_id' => $c->json('data.id'), 'held_on' => $day])->json('data.id');
        ssc($this->sst, 'POST', "/sst/committee-meetings/{$id}/call")->assertOk();
        ssc($this->sst, 'POST', "/sst/committee-meetings/{$id}/record-session", ['attendance' => $absentB()])->assertOk();
    }
    $id = ssc($this->sst, 'POST', '/sst/committee-meetings', ['sst_committee_id' => $c->json('data.id'), 'held_on' => '2026-12-10'])->json('data.id');
    ssc($this->sst, 'POST', "/sst/committee-meetings/{$id}/call")->assertOk();
    $late = ssc($this->sst, 'POST', "/sst/committee-meetings/{$id}/record-no-quorum", ['attendance' => $absentB(), 'rescheduled_on' => '2026-12-30']);
    $this->assertMatchesOpenApi($late, 'POST', '/sst/committee-meetings/{id}/record-no-quorum', 422);
    $nq = ssc($this->sst, 'POST', "/sst/committee-meetings/{$id}/record-no-quorum", ['attendance' => $absentB()]);
    $this->assertMatchesOpenApi($nq, 'POST', '/sst/committee-meetings/{id}/record-no-quorum', 200);
    expect($nq->json('data.status'))->toBe('no_quorum');
    $new = ssc($this->sst, 'GET', '/sst/committee-meetings/'.$nq->json('data.rescheduled_meeting_id'));
    expect($new->json('data.held_on'))->toBe('2026-12-18')->and($new->json('data.rescheduled_from_meeting_id'))->toBe($id);

    // Tres inasistencias consecutivas (parámetro) proponen la vacancia de quien faltó.
    $committee = ssc($this->sst, 'GET', '/sst/committees/'.$c->json('data.id'));
    expect($committee->json('data.vacancies_proposed'))->toBe(1)
        ->and(collect($committee->json('data.members'))->firstWhere('employment_id', $b)['vacancy_reason'])->toContain('3');

    // Noviembre sin sesión ordinaria: la obligación queda incumplida con explicación; octubre, cumplida.
    TenancyScope::runAs(SSC_TENANT, function (): void {
        $r = app(Meetings::class)->monthlyCheck('2026-11');
        expect($r['non_compliant'])->toBe(1);
        $o = DB::table('compliance_obligations')->where('template_code', Meetings::OBLIGATION)->first();
        expect($o->status)->toBe('non_compliant')->and($o->applicability_explanation)->toContain('2026-11');
        app(Meetings::class)->monthlyCheck('2026-10');
        expect(DB::table('compliance_obligations')->where('id', $o->id)->value('status'))->toBe('compliant');
    });

    $cancel = ssc($this->sst, 'POST', '/sst/committee-meetings/'.$nq->json('data.rescheduled_meeting_id').'/cancel', ['reason' => 'Feriado']);
    $this->assertMatchesOpenApi($cancel, 'POST', '/sst/committee-meetings/{id}/cancel', 200);
});
