<?php

/**
 * NOM-11 · Obras de construcción civil (costo en UIT frente al umbral del régimen), categoría por obra con vigencia y
 * PLAME mensual de la planilla semanal. NOM-12 · Opción del trabajador agrario con vigencia y documento, y
 * convocatoria de temporada a los extrabajadores con derecho preferencial.
 */

use App\Modules\Identity\Infrastructure\Models\Role;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Payroll\Application\Declarations\DeclarationGenerators;
use App\Shared\LegalParameters\LegalParameters;
use App\Shared\Permissions\ModuleGate;
use App\Shared\Permissions\PermissionResolver;
use App\Shared\Tenancy\TenancyScope;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\IdentityFixtures;
use Tests\Support\PayrollFixtures;

uses(DatabaseTransactions::class);

const SRX_TENANT = 'aaaaaaaa-5e9f-4000-8000-00000000000a';
const SRX_OTHER = 'bbbbbbbb-5e9f-4000-8000-00000000000b';

beforeEach(function (): void {
    if (DB::getDriverName() !== 'pgsql') {
        test()->markTestSkipped('Requiere PostgreSQL.');
    }
    $this->travelTo(CarbonImmutable::parse('2026-11-20 10:00:00'));
    TenancyScope::clear();
    app(LegalParameters::class)->sync('PE');
    foreach ([SRX_TENANT => 'srx-org', SRX_OTHER => 'srx-otra'] as $id => $slug) {
        DB::table('tenants')->insertOrIgnore(['id' => $id, 'slug' => $slug, 'name' => 'Grupo '.$slug, 'status' => 'active', 'country_code' => 'PE', 'default_currency' => 'PEN']);
        DB::select('SELECT seed_tenant_defaults(?)', [$id]);
        TenancyScope::runAs($id, fn () => IdentityFixtures::enableAllModules());
    }
    $this->payroll = srxUser(SRX_TENANT, 'payroll');
    $this->employee = srxUser(SRX_TENANT, 'empleado');
    $this->other = srxUser(SRX_OTHER, 'admin_empresa');
    [$this->builder, $this->farm] = TenancyScope::runAs(SRX_TENANT, fn () => [PayrollFixtures::entity('pe_construccion'), PayrollFixtures::entity('pe_agrario')]);
});

afterEach(fn () => TenancyScope::clear());

function srxUser(string $tenant, string $role): User
{
    return TenancyScope::runAs($tenant, function () use ($role): User {
        $u = User::factory()->create();
        $u->roleAssignments()->create(['role_id' => Role::query()->where('system_role_code', $role)->value('id')]);

        return $u;
    });
}

/** @param array<string, mixed> $body */
function srxCall(User $user, string $method, string $path, array $body = []): TestResponse
{
    TenancyScope::clear();
    app('auth')->forgetGuards();
    app(PermissionResolver::class)->forget();
    app(ModuleGate::class)->forget();
    test()->flushHeaders();

    return test()->actingAs($user, 'ayni')
        ->withHeaders(['X-Tenant-Id' => $user->tenant_id, 'Idempotency-Key' => (string) Str::uuid(), 'Accept' => 'application/json'])
        ->json($method, '/api/v1'.$path, $body);
}

test('NOM-11 · la obra se evalúa en UIT: por encima del umbral aplica el régimen, por debajo queda en el general', function (): void {
    // UIT 2026: 5 500 · umbral 50 UIT = 275 000.
    $big = srxCall($this->payroll, 'POST', '/construction-works', ['legal_entity_id' => $this->builder, 'code' => 'OB-01', 'name' => 'Edificio',
        'budget' => ['amount' => '2750000.00', 'currency' => 'PEN'], 'starts_on' => '2026-02-01'])->assertCreated();
    $this->assertMatchesOpenApi($big, 'post', '/construction-works', 201);
    expect($big->json('data.budget_in_uit'))->toEqual(500)->and($big->json('data.special_regime_applies'))->toBeTrue()
        ->and($big->json('data.regime_applied'))->toBe('pe_construccion')->and($big->json('data.status'))->toBe('planned');

    $small = srxCall($this->payroll, 'POST', '/construction-works', ['legal_entity_id' => $this->builder, 'code' => 'OB-02', 'name' => 'Cerco',
        'budget' => ['amount' => '110000.00', 'currency' => 'PEN'], 'starts_on' => '2026-02-01'])->assertCreated();
    expect($small->json('data.budget_in_uit'))->toEqual(20)->and($small->json('data.special_regime_applies'))->toBeFalse()
        ->and($small->json('data.regime_applied'))->toBe('pe_general');

    // Al corregir el presupuesto se vuelve a evaluar; el estado y la evaluación no se editan (regla 3).
    $id = (string) $small->json('data.id');
    $upd = srxCall($this->payroll, 'PATCH', "/construction-works/{$id}", ['budget' => ['amount' => '330000.00', 'currency' => 'PEN']])->assertOk();
    $this->assertMatchesOpenApi($upd, 'patch', '/construction-works/{id}', 200);
    expect($upd->json('data.special_regime_applies'))->toBeTrue();
    $this->assertMatchesOpenApi(srxCall($this->payroll, 'PATCH', "/construction-works/{$id}", ['status' => 'finished'])->assertStatus(422), 'patch', '/construction-works/{id}', 422);

    $list = srxCall($this->payroll, 'GET', "/construction-works?filter[legal_entity_id]={$this->builder}")->assertOk();
    $this->assertMatchesOpenApi($list, 'get', '/construction-works', 200);
    expect($list->json('meta.total'))->toBe(2);
    $this->assertMatchesOpenApi(srxCall($this->payroll, 'GET', "/construction-works/{$id}")->assertOk(), 'get', '/construction-works/{id}', 200);

    // Duplicado, datos inválidos, sin permiso, otra organización y módulo apagado.
    $this->assertMatchesOpenApi(srxCall($this->payroll, 'POST', '/construction-works', ['legal_entity_id' => $this->builder, 'code' => 'OB-01', 'name' => 'Otra', 'starts_on' => '2026-02-01'])
        ->assertStatus(409), 'post', '/construction-works', 409);
    $this->assertMatchesOpenApi(srxCall($this->payroll, 'POST', '/construction-works', ['legal_entity_id' => $this->builder, 'code' => 'OB-03', 'name' => 'Mal', 'starts_on' => '2026-02-01', 'ends_on' => '2026-01-01'])
        ->assertStatus(422), 'post', '/construction-works', 422);
    srxCall($this->employee, 'GET', '/construction-works')->assertForbidden();
    srxCall($this->other, 'GET', "/construction-works/{$id}")->assertNotFound();
    expect(collect(srxCall($this->other, 'GET', '/construction-works')->assertOk()->json('data'))->pluck('id')->all())->not->toContain($id);
    IdentityFixtures::disableModule(SRX_TENANT, 'payroll');
    expect(srxCall($this->payroll, 'GET', '/construction-works')->assertForbidden()->json('error.code'))->toBe('module_not_enabled');
});

test('NOM-11 · la categoría tiene vigencia: asignar cierra la anterior, terminar la obra cierra las vigentes', function (): void {
    $work = (string) srxCall($this->payroll, 'POST', '/construction-works', ['legal_entity_id' => $this->builder, 'code' => 'OB-10', 'name' => 'Puente',
        'budget' => ['amount' => '2750000.00', 'currency' => 'PEN'], 'starts_on' => '2026-01-01'])->assertCreated()->json('data.id');
    $emp = TenancyScope::runAs(SRX_TENANT, fn () => PayrollFixtures::employment($this->builder, '2026-01-05', [['amount' => '69.75', 'valid_from' => '2026-01-05']]));

    $first = srxCall($this->payroll, 'POST', '/construction-assignments', ['employment_id' => $emp, 'construction_work_id' => $work, 'category' => 'oficial', 'valid_from' => '2026-01-05'])->assertCreated();
    $this->assertMatchesOpenApi($first, 'post', '/construction-assignments', 201);
    $second = srxCall($this->payroll, 'POST', '/construction-assignments', ['employment_id' => $emp, 'construction_work_id' => $work, 'category' => 'operario', 'specialty_code' => 'soldador', 'valid_from' => '2026-03-05'])->assertCreated();
    expect(srxCall($this->payroll, 'GET', '/construction-assignments/'.$first->json('data.id'))->assertOk()->json('data.valid_to'))->toBe('2026-03-04');
    $history = srxCall($this->payroll, 'GET', "/construction-assignments?filter[employment_id]={$emp}")->assertOk();
    $this->assertMatchesOpenApi($history, 'get', '/construction-assignments', 200);
    expect(collect($history->json('data'))->pluck('category')->all())->toBe(['oficial', 'operario']);
    expect(srxCall($this->payroll, 'GET', "/construction-assignments?filter[employment_id]={$emp}&as_of=2026-02-01")->json('data.0.category'))->toBe('oficial');

    // Una fecha anterior a la última asignación no la pisa; un peón no tiene especialidad; otra empresa no se asigna.
    $this->assertMatchesOpenApi(srxCall($this->payroll, 'POST', '/construction-assignments', ['employment_id' => $emp, 'construction_work_id' => $work, 'category' => 'peon', 'valid_from' => '2026-02-01'])
        ->assertStatus(409), 'post', '/construction-assignments', 409);
    $this->assertMatchesOpenApi(srxCall($this->payroll, 'POST', '/construction-assignments', ['employment_id' => $emp, 'construction_work_id' => $work, 'category' => 'peon', 'specialty_code' => 'x', 'valid_from' => '2026-04-01'])
        ->assertStatus(422), 'post', '/construction-assignments', 422);
    $farmer = TenancyScope::runAs(SRX_TENANT, fn () => PayrollFixtures::employment($this->farm, '2026-01-05', [['amount' => '1130', 'valid_from' => '2026-01-05']]));
    srxCall($this->payroll, 'POST', '/construction-assignments', ['employment_id' => $farmer, 'construction_work_id' => $work, 'category' => 'peon', 'valid_from' => '2026-04-01'])->assertStatus(422);

    // Cancelar (terminar) la asignación y luego intentar de nuevo: transición inválida.
    $sid = (string) $second->json('data.id');
    $cancel = srxCall($this->payroll, 'POST', "/construction-assignments/{$sid}/cancel", ['effective_on' => '2026-10-31', 'reason' => 'Fin de partida'])->assertOk();
    $this->assertMatchesOpenApi($cancel, 'post', '/construction-assignments/{id}/cancel', 200);
    expect($cancel->json('data.valid_to'))->toBe('2026-10-31');
    $this->assertMatchesOpenApi(srxCall($this->payroll, 'POST', "/construction-assignments/{$sid}/cancel", ['effective_on' => '2026-11-15'])->assertStatus(409), 'post', '/construction-assignments/{id}/cancel', 409);

    // Terminar la obra es una acción; una segunda vez no procede.
    $done = srxCall($this->payroll, 'POST', "/construction-works/{$work}/finish", ['effective_on' => '2026-11-30'])->assertOk();
    $this->assertMatchesOpenApi($done, 'post', '/construction-works/{id}/finish', 200);
    expect($done->json('data.status'))->toBe('finished')->and($done->json('data.ends_on'))->toBe('2026-11-30');
    $this->assertMatchesOpenApi(srxCall($this->payroll, 'POST', "/construction-works/{$work}/finish")->assertStatus(409), 'post', '/construction-works/{id}/finish', 409);
    expect(TenancyScope::runAs(SRX_TENANT, fn () => DB::table('audit_events')->where('action', 'construction_work.finished')->where('entity_id', $work)->exists()))->toBeTrue();

    srxCall($this->employee, 'POST', '/construction-assignments', ['employment_id' => $emp, 'construction_work_id' => $work, 'category' => 'peon', 'valid_from' => '2026-12-01'])->assertForbidden();
    srxCall($this->other, 'GET', '/construction-assignments/'.$first->json('data.id'))->assertNotFound();
});

test('NOM-11 · el PLAME mensual no se genera si falta cerrar alguna semana del mes tributario', function (): void {
    [$week1, $week2] = TenancyScope::runAs(SRX_TENANT, function (): array {
        $group = (string) DB::table('payroll_groups')->insertGetId(['tenant_id' => SRX_TENANT, 'code' => 'SEM', 'name' => 'Obreros', 'legal_entity_id' => $this->builder,
            'pay_frequency' => 'weekly', 'currency' => 'PEN']);
        $ids = [];
        foreach ([[10, '2026-03-02', '2026-03-08'], [11, '2026-03-09', '2026-03-15']] as [$n, $from, $to]) {
            $ids[] = (string) DB::table('payroll_periods')->insertGetId(['tenant_id' => SRX_TENANT, 'payroll_group_id' => $group, 'kind' => 'regular', 'period_year' => 2026,
                'period_number' => $n, 'starts_on' => $from, 'ends_on' => $to, 'statutory_period_code' => '202603']);
        }
        DB::table('payroll_periods')->where('id', $ids[0])->update(['status' => 'closed']);
        DB::table('payroll_runs')->insert(['tenant_id' => SRX_TENANT, 'payroll_period_id' => $ids[0], 'run_number' => 1, 'status' => 'closed']);

        return $ids;
    });
    $generators = app(DeclarationGenerators::class);
    $f = ['legal_entity_id' => $this->builder, 'kind' => 'plame', 'period_code' => '202603', 'payroll_period_id' => $week1];
    $out = TenancyScope::runAs(SRX_TENANT, fn () => $generators->build($f));
    expect(collect($out['errors'])->where('rule', 'weekly_period_not_closed')->pluck('ref')->all())->toBe(['2026-11'])->and($out['files'])->toBe([]);

    $weekly = TenancyScope::runAs(SRX_TENANT, function () use ($generators, $week2): ?array {
        DB::table('payroll_periods')->where('id', $week2)->update(['status' => 'closed']);
        DB::table('payroll_runs')->insert(['tenant_id' => SRX_TENANT, 'payroll_period_id' => $week2, 'run_number' => 1, 'status' => 'closed']);

        return $generators->weeklyRuns($week2);
    });
    expect($weekly['open'] ?? null)->toBe([])->and(count($weekly['runs'] ?? []))->toBe(2)
        ->and($weekly['from'] ?? null)->toBe('2026-03-01')->and($weekly['to'] ?? null)->toBe('2026-03-31');
});

test('NOM-12 · la opción del trabajador agrario se guarda con vigencia y documento, desde el periodo siguiente', function (): void {
    [$emp, $doc] = TenancyScope::runAs(SRX_TENANT, function (): array {
        $emp = PayrollFixtures::employment($this->farm, '2025-03-01', [['amount' => '1130', 'valid_from' => '2025-03-01']]);
        $person = (string) DB::table('employments')->where('id', $emp)->value('person_id');
        $category = (string) DB::table('document_categories')->insertGetId(['tenant_id' => SRX_TENANT, 'code' => 'eleccion_agraria', 'name' => 'Elección de beneficios agrarios']);
        $doc = (string) DB::table('documents')->insertGetId(['tenant_id' => SRX_TENANT, 'document_category_id' => $category, 'owner_person_id' => $person, 'employment_id' => $emp,
            'title' => 'Elección de beneficios']);

        return [$emp, $doc];
    });

    // Hoy es 20 de noviembre: rige desde el 1 de diciembre.
    $this->assertMatchesOpenApi(srxCall($this->payroll, 'POST', '/agrarian-benefit-options', ['employment_id' => $emp, 'benefit_payment' => 'semiannual', 'document_id' => $doc, 'valid_from' => '2026-11-01'])
        ->assertStatus(422), 'post', '/agrarian-benefit-options', 422);
    srxCall($this->payroll, 'POST', '/agrarian-benefit-options', ['employment_id' => $emp, 'benefit_payment' => 'semiannual', 'valid_from' => '2026-12-01'])->assertStatus(422);
    $ok = srxCall($this->payroll, 'POST', '/agrarian-benefit-options', ['employment_id' => $emp, 'benefit_payment' => 'semiannual', 'document_id' => $doc, 'valid_from' => '2026-12-01'])->assertCreated();
    $this->assertMatchesOpenApi($ok, 'post', '/agrarian-benefit-options', 201);
    $back = srxCall($this->payroll, 'POST', '/agrarian-benefit-options', ['employment_id' => $emp, 'benefit_payment' => 'prorated_daily', 'document_id' => $doc, 'valid_from' => '2027-02-01'])->assertCreated();
    $list = srxCall($this->payroll, 'GET', "/agrarian-benefit-options?filter[employment_id]={$emp}")->assertOk();
    $this->assertMatchesOpenApi($list, 'get', '/agrarian-benefit-options', 200);
    expect(collect($list->json('data'))->map(fn ($o) => [$o['benefit_payment'], $o['valid_from'], $o['valid_to']])->all())
        ->toBe([['semiannual', '2026-12-01', '2027-01-31'], ['prorated_daily', '2027-02-01', null]]);
    $this->assertMatchesOpenApi(srxCall($this->payroll, 'GET', '/agrarian-benefit-options/'.$back->json('data.id'))->assertOk(), 'get', '/agrarian-benefit-options/{id}', 200);
    $this->assertMatchesOpenApi(srxCall($this->payroll, 'POST', '/agrarian-benefit-options', ['employment_id' => $emp, 'benefit_payment' => 'semiannual', 'document_id' => $doc, 'valid_from' => '2027-01-01'])
        ->assertStatus(409), 'post', '/agrarian-benefit-options', 409);
    expect(TenancyScope::runAs(SRX_TENANT, fn () => DB::table('audit_events')->where('action', 'agrarian_benefit_option.chosen')->count()))->toBe(2);

    srxCall($this->employee, 'GET', '/agrarian-benefit-options')->assertForbidden();
    srxCall($this->other, 'GET', '/agrarian-benefit-options/'.$ok->json('data.id'))->assertNotFound();
});

test('NOM-12 · antes de la temporada se lista a los extrabajadores con derecho preferencial y se envía la convocatoria', function (): void {
    [$twice, $once] = TenancyScope::runAs(SRX_TENANT, function (): array {
        $mk = function (string $person, string $from, string $to): void {
            DB::table('employments')->insert(['tenant_id' => SRX_TENANT, 'person_id' => $person, 'legal_entity_id' => $this->farm, 'employee_code' => 'T'.random_int(100000, 999999),
                'hire_date' => $from, 'termination_date' => $to, 'status' => 'terminated']);
        };
        $twice = (string) DB::table('people')->insertGetId(['tenant_id' => SRX_TENANT, 'first_names' => 'Rosa', 'paternal_surname' => 'Quispe']);
        $once = (string) DB::table('people')->insertGetId(['tenant_id' => SRX_TENANT, 'first_names' => 'Luis', 'paternal_surname' => 'Huamán']);
        $mk($twice, '2024-01-10', '2024-04-30');
        $mk($twice, '2025-01-10', '2025-04-30');
        $mk($once, '2025-01-10', '2025-04-30');

        return [$twice, $once];
    });

    $list = srxCall($this->payroll, 'GET', "/legal-entities/{$this->farm}/agrarian-preferential-workers?season_starts_on=2027-01-15")->assertOk();
    $this->assertMatchesOpenApi($list, 'get', '/legal-entities/{id}/agrarian-preferential-workers', 200);
    expect(collect($list->json('data.workers'))->pluck('person_id')->all())->toBe([$twice])
        ->and($list->json('data.minimum_hires'))->toBe(2)->and($list->json('data.call_by'))->toBe('2026-12-31');
    $this->assertMatchesOpenApi(srxCall($this->payroll, 'GET', "/legal-entities/{$this->builder}/agrarian-preferential-workers?season_starts_on=2027-01-15")->assertStatus(422),
        'get', '/legal-entities/{id}/agrarian-preferential-workers', 422);

    $call = srxCall($this->payroll, 'POST', '/agrarian-season-calls', ['legal_entity_id' => $this->farm, 'season_name' => 'Arándano 2027', 'season_starts_on' => '2027-01-15'])->assertCreated();
    $this->assertMatchesOpenApi($call, 'post', '/agrarian-season-calls', 201);
    $id = (string) $call->json('data.id');
    expect($call->json('data.status'))->toBe('draft')->and(collect($call->json('data.invitees'))->pluck('person_id')->all())->toBe([$twice]);
    $this->assertMatchesOpenApi(srxCall($this->payroll, 'POST', "/agrarian-season-calls/{$id}/close")->assertStatus(409), 'post', '/agrarian-season-calls/{id}/close', 409);

    $sent = srxCall($this->payroll, 'POST', "/agrarian-season-calls/{$id}/send")->assertOk();
    $this->assertMatchesOpenApi($sent, 'post', '/agrarian-season-calls/{id}/send', 200);
    expect($sent->json('data.status'))->toBe('sent')->and($sent->json('data.invitees.0.notified_at'))->not->toBeNull()
        ->and(TenancyScope::runAs(SRX_TENANT, fn () => DB::table('outbox_events')->where('event_type', 'agrarian_season_call.sent.v1')->where('aggregate_id', $id)->count()))->toBe(1);
    $this->assertMatchesOpenApi(srxCall($this->payroll, 'POST', "/agrarian-season-calls/{$id}/send")->assertStatus(409), 'post', '/agrarian-season-calls/{id}/send', 409);
    $this->assertMatchesOpenApi(srxCall($this->payroll, 'POST', "/agrarian-season-calls/{$id}/close", ['reason' => 'Temporada cubierta'])->assertOk(), 'post', '/agrarian-season-calls/{id}/close', 200);
    $this->assertMatchesOpenApi(srxCall($this->payroll, 'GET', '/agrarian-season-calls')->assertOk(), 'get', '/agrarian-season-calls', 200);
    $this->assertMatchesOpenApi(srxCall($this->payroll, 'GET', "/agrarian-season-calls/{$id}")->assertOk(), 'get', '/agrarian-season-calls/{id}', 200);
    $this->assertMatchesOpenApi(srxCall($this->payroll, 'POST', '/agrarian-season-calls', ['legal_entity_id' => $this->farm, 'season_name' => 'X'])->assertStatus(422), 'post', '/agrarian-season-calls', 422);

    srxCall($this->employee, 'POST', '/agrarian-season-calls', ['legal_entity_id' => $this->farm, 'season_name' => 'Y', 'season_starts_on' => '2027-01-15'])->assertForbidden();
    srxCall($this->other, 'GET', "/agrarian-season-calls/{$id}")->assertNotFound();
    srxCall($this->other, 'GET', "/legal-entities/{$this->farm}/agrarian-preferential-workers?season_starts_on=2027-01-15")->assertNotFound();
    expect($once)->not->toBe($twice);
});
