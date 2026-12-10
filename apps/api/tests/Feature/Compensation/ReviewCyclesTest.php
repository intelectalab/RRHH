<?php

/**
 * COM-4 · Campañas de revisión salarial · COM-5 · Control de presupuesto · COM-6 · Aplicación de aumentos aprobados.
 *
 * «Hoy» es el lunes 2 de marzo de 2026. RRHH abre la revisión 2026 con efecto el 1 de abril y S/ 300 de presupuesto
 * mensual para Operaciones. Marta (jefa) propone para Juan (S/ 2,500), Rosa (S/ 2,800) y Luis (S/ 3,000).
 * La aprobación final la dan dos administradores distintos (finanzas y dirección).
 */

use App\Shared\Tenancy\TenancyScope;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\AttendanceFixtures as F;
use Tests\Support\CompensationFixtures as C;
use Tests\Support\IdentityFixtures;

uses(DatabaseTransactions::class);

const RCY_TENANT = 'aaaaaaaa-0c04-4000-8000-00000000000a';
const RCY_OTHER = 'bbbbbbbb-0c04-4000-8000-00000000000b';

beforeEach(function (): void {
    if (DB::getDriverName() !== 'pgsql') {
        test()->markTestSkipped('Requiere PostgreSQL.');
    }
    $this->travelTo(CarbonImmutable::parse('2026-03-02 15:00:00'));
    $this->freezeSecond();
    TenancyScope::clear();
    F::tenant(RCY_TENANT, 'rcy-org');
    F::tenant(RCY_OTHER, 'rcy-otra');
    $this->org = F::organization(RCY_TENANT);
    $this->ref = C::seed(RCY_TENANT, $this->org);
    $this->rosa = C::employee(RCY_TENANT, $this->org['entity'], $this->org['bossEmployment'], 'Rosa', 'female', '2800.00');
    $this->luis = C::employee(RCY_TENANT, $this->org['entity'], $this->org['bossEmployment'], 'Luis', 'male', '3000.00');
    $this->hr = F::user(RCY_TENANT, 'rrhh');
    $this->finance = F::user(RCY_TENANT, 'admin_empresa');
    $this->director = F::user(RCY_TENANT, 'admin_empresa');
    $this->boss = F::user(RCY_TENANT, 'manager', $this->org['bossPerson']);
    $this->employee = F::user(RCY_TENANT, 'empleado', $this->org['person']);
    $this->stranger = F::user(RCY_OTHER, 'rrhh');

    $r = rcy($this->hr, 'POST', '/compensation-cycles', ['name' => 'Revisión salarial 2026', 'fiscal_year' => 2026, 'legal_entity_id' => $this->org['entity'],
        'effective_on' => '2026-04-01', 'proposals_due_on' => '2026-03-20']);
    $this->assertMatchesOpenApi($r, 'post', '/compensation-cycles', 201);
    $r->assertJsonPath('data.status', 'draft');
    $this->cycle = (string) $r->json('data.id');
});

afterEach(function (): void {
    TenancyScope::clear();
});

/**
 * @param  array<string, mixed>  $body
 */
function rcy($user, string $method, string $path, array $body = []): TestResponse
{
    return F::call($user, (string) $user->tenant_id, $method, $path, $body);
}

/** Lanza la campaña con presupuesto para Operaciones y devuelve las propuestas por relación laboral. */
function rcyLaunch(object $t): array
{
    $b = rcy($t->hr, 'PUT', "/compensation-cycles/{$t->cycle}/budgets", ['budgets' => [['org_unit_id' => $t->ref['unit'], 'budget' => ['amount' => '300', 'currency' => 'PEN']]]]);
    test()->assertMatchesOpenApi($b, 'put', '/compensation-cycles/{id}/budgets', 200);
    $l = rcy($t->hr, 'POST', "/compensation-cycles/{$t->cycle}/launch");
    test()->assertMatchesOpenApi($l, 'post', '/compensation-cycles/{id}/launch', 200);
    $l->assertJsonPath('data.status', 'open');

    return TenancyScope::runAs(RCY_TENANT, fn (): array => DB::table('compensation_review_proposals')->where('compensation_review_cycle_id', $t->cycle)->pluck('id', 'employment_id')->all());
}

it('recorre la campaña completa y aplica los aumentos cerrando la fila vigente (COM-4, COM-5, COM-6)', function (): void {
    $sin = rcy($this->hr, 'POST', "/compensation-cycles/{$this->cycle}/launch");
    $this->assertMatchesOpenApi($sin, 'post', '/compensation-cycles/{id}/launch', 422);
    $sin->assertJsonPath('error.meta.rule', 'budget_required');

    $p = rcyLaunch($this);
    expect($p)->toHaveCount(4);
    [$juan, $rosa, $luis, $marta] = [$p[$this->org['employment']], $p[$this->rosa], $p[$this->luis], $p[$this->org['bossEmployment']]];

    // La jefa ve a su equipo y no ve su propia propuesta.
    $team = rcy($this->boss, 'GET', "/compensation-cycles/{$this->cycle}/team");
    $this->assertMatchesOpenApi($team, 'get', '/compensation-cycles/{id}/team', 200);
    expect(collect($team->json('data.proposals'))->pluck('employment_id')->sort()->values()->all())
        ->toBe(collect([$this->org['employment'], $this->rosa, $this->luis])->sort()->values()->all());
    $list = rcy($this->boss, 'GET', '/compensation-proposals');
    $this->assertMatchesOpenApi($list, 'get', '/compensation-proposals', 200);
    expect($list->json('data'))->toHaveCount(3);
    rcy($this->boss, 'PATCH', "/compensation-proposals/{$marta}", ['increase_pct' => 10])->assertNotFound();

    // Juan: +10 % (S/ 250) dentro del presupuesto.
    $u = rcy($this->boss, 'PATCH', "/compensation-proposals/{$juan}", ['increase_pct' => 10, 'reason' => 'merit']);
    $this->assertMatchesOpenApi($u, 'patch', '/compensation-proposals/{id}', 200);
    $u->assertJsonPath('data.proposed.amount', '2750.00')->assertJsonPath('data.exceeds_budget', false);
    $s = rcy($this->boss, 'POST', "/compensation-proposals/{$juan}/submit");
    $this->assertMatchesOpenApi($s, 'post', '/compensation-proposals/{id}/submit', 200);
    $s->assertJsonPath('data.status', 'submitted');

    // Rosa: S/ 100 más supera el presupuesto de la unidad; se envía solo con justificación.
    rcy($this->boss, 'PATCH', "/compensation-proposals/{$rosa}", ['proposed' => ['amount' => '2900', 'currency' => 'PEN']])
        ->assertOk()->assertJsonPath('data.exceeds_budget', true);
    $noJust = rcy($this->boss, 'POST', "/compensation-proposals/{$rosa}/submit");
    $this->assertMatchesOpenApi($noJust, 'post', '/compensation-proposals/{id}/submit', 422);
    rcy($this->boss, 'PATCH', "/compensation-proposals/{$rosa}", ['justification' => 'Retención: oferta externa documentada'])->assertOk();
    rcy($this->boss, 'POST', "/compensation-proposals/{$rosa}/submit")->assertOk();
    rcy($this->boss, 'PATCH', "/compensation-proposals/{$juan}", ['increase_pct' => 12])->assertStatus(409);

    $status = rcy($this->hr, 'GET', "/compensation-cycles/{$this->cycle}/budget-status");
    $this->assertMatchesOpenApi($status, 'get', '/compensation-cycles/{id}/budget-status', 200);
    $status->assertJsonPath('data.total.exceeded', true)->assertJsonPath('data.units.0.proposals_over_budget', 2);

    // La jefa no aprueba campañas.
    rcy($this->boss, 'POST', "/compensation-cycles/{$this->cycle}/approve")->assertForbidden();

    $close = rcy($this->hr, 'POST', "/compensation-cycles/{$this->cycle}/close-proposals");
    $this->assertMatchesOpenApi($close, 'post', '/compensation-cycles/{id}/close-proposals', 200);
    $close->assertJsonPath('data.status', 'hr_review');
    expect(TenancyScope::runAs(RCY_TENANT, fn () => DB::table('compensation_review_proposals')->where('id', $luis)->value('status')))->toBe('rejected');

    // Transición inválida: aplicar antes de aprobar.
    $early = rcy($this->finance, 'POST', "/compensation-cycles/{$this->cycle}/apply");
    $this->assertMatchesOpenApi($early, 'post', '/compensation-cycles/{id}/apply', 409);
    $early->assertJsonPath('error.code', 'invalid_transition');

    // RRHH aprueba con observaciones y envía a finanzas.
    $a = rcy($this->hr, 'POST', "/compensation-proposals/{$juan}/approve");
    $this->assertMatchesOpenApi($a, 'post', '/compensation-proposals/{id}/approve', 200);
    rcy($this->hr, 'POST', "/compensation-proposals/{$rosa}/approve")->assertOk()->assertJsonPath('data.status', 'hr_approved');
    $fin = rcy($this->hr, 'POST', "/compensation-cycles/{$this->cycle}/send-to-finance", ['comment' => 'Excede S/ 50 por retención']);
    $this->assertMatchesOpenApi($fin, 'post', '/compensation-cycles/{id}/send-to-finance', 200);
    $fin->assertJsonPath('data.status', 'finance_review');

    // Dos aprobadores distintos.
    $f = rcy($this->finance, 'POST', "/compensation-cycles/{$this->cycle}/approve");
    $this->assertMatchesOpenApi($f, 'post', '/compensation-cycles/{id}/approve', 200);
    $f->assertJsonPath('data.status', 'executive_review');
    rcy($this->finance, 'POST', "/compensation-cycles/{$this->cycle}/approve")->assertStatus(422)->assertJsonPath('error.meta.rule', 'same_approver');
    rcy($this->director, 'POST', "/compensation-cycles/{$this->cycle}/approve")->assertOk()->assertJsonPath('data.status', 'approved');

    $ap = rcy($this->finance, 'POST', "/compensation-cycles/{$this->cycle}/apply");
    $this->assertMatchesOpenApi($ap, 'post', '/compensation-cycles/{id}/apply', 200);
    $ap->assertJsonPath('data.status', 'applied');

    // COM-6 · Se cierra la fila vigente y se inserta otra desde la fecha efectiva; el valor anterior no se toca.
    $rows = TenancyScope::runAs(RCY_TENANT, fn () => DB::table('employment_compensations')->where('employment_id', $this->org['employment'])->whereNull('deleted_at')->orderBy('valid_from')->get());
    expect($rows)->toHaveCount(2);
    expect((string) $rows[0]->base_salary)->toBe('2500.00');
    expect(substr((string) $rows[0]->valid_to, 0, 10))->toBe('2026-03-31');
    expect((string) $rows[1]->base_salary)->toBe('2750.00');
    expect(substr((string) $rows[1]->valid_from, 0, 10))->toBe('2026-04-01');
    expect($rows[1]->change_reason)->toBe('review_cycle');
    expect($rows[1]->compensation_review_proposal_id)->toBe($juan);
    expect(TenancyScope::runAs(RCY_TENANT, fn () => DB::table('employment_compensations')->where('employment_id', $this->luis)->whereNull('deleted_at')->count()))->toBe(1);
    expect(TenancyScope::runAs(RCY_TENANT, fn () => DB::table('outbox_events')->where('event_type', 'compensation_cycle.applied.v1')->count()))->toBe(1);

    $ev = rcy($this->hr, 'GET', "/compensation-proposals/{$juan}/events");
    $this->assertMatchesOpenApi($ev, 'get', '/compensation-proposals/{id}/events', 200);
    expect(collect($ev->json('data'))->pluck('action')->all())->toContain('submit', 'approve', 'apply');

    $again = rcy($this->finance, 'POST', "/compensation-cycles/{$this->cycle}/apply");
    $this->assertMatchesOpenApi($again, 'post', '/compensation-cycles/{id}/apply', 409);
});

it('rechaza propuestas por debajo del sueldo actual y devuelve la campaña a propuestas (COM-4)', function (): void {
    $p = rcyLaunch($this);
    $juan = $p[$this->org['employment']];
    $low = rcy($this->boss, 'PATCH', "/compensation-proposals/{$juan}", ['proposed' => ['amount' => '2000', 'currency' => 'PEN']]);
    $this->assertMatchesOpenApi($low, 'patch', '/compensation-proposals/{id}', 422);

    rcy($this->boss, 'PATCH', "/compensation-proposals/{$juan}", ['increase_pct' => 5])->assertOk();
    rcy($this->boss, 'POST', "/compensation-proposals/{$juan}/submit")->assertOk();
    rcy($this->hr, 'POST', "/compensation-cycles/{$this->cycle}/close-proposals")->assertOk();

    $r = rcy($this->hr, 'POST', "/compensation-proposals/{$juan}/reject", ['reason' => 'Sin evaluación de desempeño']);
    $this->assertMatchesOpenApi($r, 'post', '/compensation-proposals/{id}/reject', 200);
    $r->assertJsonPath('data.status', 'rejected');
    rcy($this->hr, 'POST', "/compensation-proposals/{$juan}/approve")->assertStatus(409);

    $c = rcy($this->hr, 'POST', "/compensation-proposals/{$juan}/comments", ['comment' => 'Revisar en junio']);
    $this->assertMatchesOpenApi($c, 'post', '/compensation-proposals/{id}/comments', 201);
});

it('cancela la campaña con motivo y no admite más transiciones (ME-29)', function (): void {
    $r = rcy($this->hr, 'POST', "/compensation-cycles/{$this->cycle}/cancel", ['reason' => 'Se posterga por presupuesto']);
    $this->assertMatchesOpenApi($r, 'post', '/compensation-cycles/{id}/cancel', 200);
    $r->assertJsonPath('data.status', 'cancelled');
    rcy($this->hr, 'POST', "/compensation-cycles/{$this->cycle}/launch")->assertStatus(409)->assertJsonPath('error.code', 'invalid_transition');
    rcy($this->hr, 'PATCH', "/compensation-cycles/{$this->cycle}", ['name' => 'Otra'])->assertStatus(409);
});

it('edita la campaña solo en borrador, ignora status y valida los datos (422)', function (): void {
    $u = rcy($this->hr, 'PATCH', "/compensation-cycles/{$this->cycle}", ['name' => 'Revisión 2026 (marzo)', 'status' => 'approved']);
    $this->assertMatchesOpenApi($u, 'patch', '/compensation-cycles/{id}', 200);
    $u->assertJsonPath('data.status', 'draft')->assertJsonPath('data.name', 'Revisión 2026 (marzo)');

    $bad = rcy($this->hr, 'POST', '/compensation-cycles', ['name' => 'X', 'fiscal_year' => 1900]);
    $this->assertMatchesOpenApi($bad, 'post', '/compensation-cycles', 422);

    $show = rcy($this->hr, 'GET', "/compensation-cycles/{$this->cycle}");
    $this->assertMatchesOpenApi($show, 'get', '/compensation-cycles/{id}', 200);
    $index = rcy($this->hr, 'GET', '/compensation-cycles');
    $this->assertMatchesOpenApi($index, 'get', '/compensation-cycles', 200);
});

it('exige permiso (403) y módulo contratado (403 module_not_enabled)', function (): void {
    $r = rcy($this->employee, 'GET', '/compensation-cycles');
    $this->assertMatchesOpenApi($r, 'get', '/compensation-cycles', 403);
    rcy($this->boss, 'POST', '/compensation-cycles', ['name' => 'X'])->assertForbidden();

    IdentityFixtures::disableModule(RCY_TENANT, 'compensation');
    $off = rcy($this->hr, 'GET', "/compensation-cycles/{$this->cycle}");
    $this->assertMatchesOpenApi($off, 'get', '/compensation-cycles/{id}', 403);
    $off->assertJsonPath('error.code', 'module_not_enabled');
});

it('aísla campañas y propuestas entre organizaciones (404)', function (): void {
    $p = rcyLaunch($this);
    $r = rcy($this->stranger, 'GET', "/compensation-cycles/{$this->cycle}");
    $this->assertMatchesOpenApi($r, 'get', '/compensation-cycles/{id}', 404);
    $proposal = $p[$this->org['employment']];
    $x = rcy($this->stranger, 'GET', "/compensation-proposals/{$proposal}");
    $this->assertMatchesOpenApi($x, 'get', '/compensation-proposals/{id}', 404);
    rcy($this->stranger, 'POST', "/compensation-cycles/{$this->cycle}/close-proposals")->assertNotFound();
});
