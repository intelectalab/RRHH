<?php

/**
 * EST-1 · Consola del estudio: cartera solo con las organizaciones que lo autorizaron y cambio rápido de cliente.
 * EST-2 · Alta de clientes por el estudio y delegación otorgada y revocada por el administrador del cliente.
 * EST-3 · Procesos de planilla en lote con resultado separado por cliente.
 * EST-4 · Tablero de obligaciones de todos los clientes ordenado por vencimiento.
 * EST-5 · Portal de la empresa cliente: aprobación registrada antes del cierre.
 */

use App\Modules\Identity\Application\SessionManager;
use App\Modules\Identity\Infrastructure\Models\Role;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Organization\Infrastructure\Models\LegalEntity;
use App\Shared\Partners\ClientApprovalGate;
use App\Shared\Permissions\DataScope;
use App\Shared\Permissions\ModuleGate;
use App\Shared\Permissions\PermissionResolver;
use App\Shared\Settings\ParameterResolver;
use App\Shared\Tenancy\TenancyScope;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\IdentityFixtures;

uses(DatabaseTransactions::class);

const EST_FIRM = 'aaaaaaaa-0e57-4000-8000-0000000000e1';
const EST_CLI_A = 'bbbbbbbb-0e57-4000-8000-0000000000e2';
const EST_CLI_B = 'cccccccc-0e57-4000-8000-0000000000e3';
const EST_CLI_C = 'dddddddd-0e57-4000-8000-0000000000e4';
const EST_FIRM_TAX = '20555000111';

beforeEach(function (): void {
    if (DB::getDriverName() !== 'pgsql') {
        test()->markTestSkipped('Requiere PostgreSQL.');
    }
    $this->travelTo(CarbonImmutable::parse('2026-11-16 15:00:00', 'UTC'));
    $this->freezeSecond();
    TenancyScope::clear();
    foreach ([EST_FIRM => 'est-estudio', EST_CLI_A => 'est-cliente-a', EST_CLI_B => 'est-cliente-b', EST_CLI_C => 'est-cliente-c'] as $id => $slug) {
        DB::table('tenants')->insertOrIgnore(['id' => $id, 'slug' => $slug, 'name' => 'Org '.$slug, 'status' => 'active', 'country_code' => 'PE', 'default_currency' => 'PEN']);
        DB::select('SELECT seed_tenant_defaults(?)', [$id]);
        TenancyScope::runAs($id, fn () => IdentityFixtures::enableAllModules());
    }
    $this->entities = [];
    foreach ([EST_FIRM => EST_FIRM_TAX, EST_CLI_A => '20555000222', EST_CLI_B => '20555000333', EST_CLI_C => '20555000444'] as $id => $tax) {
        $this->entities[$id] = TenancyScope::runAs($id, fn () => LegalEntity::factory()->create(['legal_name' => 'Razón '.$tax, 'tax_id' => $tax])->id);
    }
    $this->firmAdmin = estUser(EST_FIRM, 'admin_empresa', 'Ana Contreras', 'ana@estudio.pe');
    $this->firmPayroll = estUser(EST_FIRM, 'payroll', 'Bruno Salas', 'bruno@estudio.pe');
    $this->firmEmployee = estUser(EST_FIRM, 'empleado', 'Carla Ruiz', 'carla@estudio.pe');
    $this->adminA = estUser(EST_CLI_A, 'admin_empresa', 'Diego Admin A', 'diego@cliente-a.pe');
    $this->adminB = estUser(EST_CLI_B, 'admin_empresa', 'Elena Admin B', 'elena@cliente-b.pe');
    $this->adminC = estUser(EST_CLI_C, 'admin_empresa', 'Fabio Admin C', 'fabio@cliente-c.pe');
    $this->payrollRole = fn (string $tenant): string => (string) TenancyScope::runAs($tenant, fn () => Role::query()->where('system_role_code', 'payroll')->value('id'));
    // La consola del estudio registra su ficha (RUC de su empresa principal) al abrirse.
    estCall($this->firmAdmin, 'get', '/partner/clients')->assertOk();
});

afterEach(fn () => TenancyScope::clear());

function estUser(string $tenant, string $role, string $name, string $email): User
{
    return TenancyScope::runAs($tenant, function () use ($role, $name, $email): User {
        $u = User::factory()->create(['display_name' => $name, 'email' => $email]);
        $u->roleAssignments()->create(['role_id' => Role::query()->where('system_role_code', $role)->value('id')]);

        return $u;
    });
}

/** @param array<string, mixed> $body */
function estCall(User $user, string $method, string $path, array $body = []): TestResponse
{
    TenancyScope::clear();
    app('auth')->forgetGuards();
    app(PermissionResolver::class)->forget();
    app(ModuleGate::class)->forget();
    app(DataScope::class)->forget();
    estForgetCookies();
    $response = test()->flushHeaders()->actingAs($user, 'ayni')->withHeaders(['X-Tenant-Id' => $user->tenant_id, 'Idempotency-Key' => (string) Str::uuid(), 'Accept' => 'application/json'])
        ->json(strtoupper($method), '/api/v1'.$path, $body);
    TenancyScope::clear();

    return $response;
}

function estGrant(object $ctx, User $admin, string $tenant, ?string $entity = null): TestResponse
{
    return estCall($admin, 'post', '/partner-access', ['firm_tax_id' => EST_FIRM_TAX, 'role_id' => ($ctx->payrollRole)($tenant), 'legal_entity_id' => $entity]);
}

/** Las cookies de una sesión del estudio no deben viajar en las llamadas de otros usuarios. */
function estForgetCookies(): void
{
    $reset = function (): void {
        $this->defaultCookies = [];
        $this->unencryptedCookies = [];
        $this->withCredentials = false;
    };
    Closure::bind($reset, test()->flushHeaders(), TestCase::class)();
}

function estEnterWith(string $tenant, string $entryUrl): TestResponse
{
    TenancyScope::clear();
    app('auth')->forgetGuards();
    estForgetCookies();
    $response = test()->flushHeaders()->withHeaders(['X-Tenant-Id' => $tenant, 'Idempotency-Key' => (string) Str::uuid()])
        ->postJson('/api/v1/auth/partner/enter', ['token' => Str::after($entryUrl, '#t=')]);
    TenancyScope::clear();

    return $response;
}

function estSession(string $tenant, string $sessionToken, string $method, string $path, array $body = []): TestResponse
{
    TenancyScope::clear();
    app('auth')->forgetGuards();
    app(ModuleGate::class)->forget();
    app(PermissionResolver::class)->forget();
    $response = test()->flushHeaders()->withCredentials()
        ->withUnencryptedCookie((string) config('identity.session_cookie'), $sessionToken)
        ->withHeaders(['X-Tenant-Id' => $tenant, 'Idempotency-Key' => (string) Str::uuid(), 'X-XSRF-TOKEN' => SessionManager::xsrfFor($sessionToken)])
        ->json($method, '/api/v1'.$path, $body);
    TenancyScope::clear();

    return $response;
}

function estGroup(string $tenant, string $entity, string $code): string
{
    return TenancyScope::runAs($tenant, fn (): string => (string) DB::table('payroll_groups')->insertGetId([
        'tenant_id' => $tenant, 'code' => $code, 'name' => 'Planilla '.$code, 'legal_entity_id' => $entity, 'pay_frequency' => 'monthly', 'currency' => 'PEN', 'status' => 'active',
    ]));
}

test('EST-1 · EST-2 · el estudio ve solo a quien lo autorizó, entra con la cuenta delegada y la revocación corta el acceso al instante', function (): void {
    // Sin autorización, ningún cliente aparece y la ficha de otra organización es 404.
    $empty = estCall($this->firmAdmin, 'get', '/partner/clients');
    $this->assertMatchesOpenApi($empty, 'get', '/partner/clients', 200);
    expect($empty->json('data'))->toBe([]);
    $this->assertMatchesOpenApi(estCall($this->firmAdmin, 'get', '/partner/clients/'.EST_CLI_A), 'get', '/partner/clients/{id}', 404);

    // El administrador del cliente A otorga el acceso con el rol de planilla (sin contratar el módulo del estudio).
    IdentityFixtures::disableModule(EST_CLI_A, 'partner');
    $granted = estGrant($this, $this->adminA, EST_CLI_A);
    $this->assertMatchesOpenApi($granted, 'post', '/partner-access', 201);
    expect($granted->json('data.firm_name'))->toBe('Razón '.EST_FIRM_TAX)
        ->and($granted->json('data.status'))->toBe('active');
    $grantId = (string) $granted->json('data.id');
    // Un segundo otorgamiento vigente al mismo estudio es conflicto; un RUC sin estudio es 422.
    $this->assertMatchesOpenApi(estGrant($this, $this->adminA, EST_CLI_A), 'post', '/partner-access', 409);
    $unknown = estCall($this->adminA, 'post', '/partner-access', ['firm_tax_id' => '20999888777', 'role_id' => ($this->payrollRole)(EST_CLI_A)]);
    $this->assertMatchesOpenApi($unknown, 'post', '/partner-access', 422);
    // El rol predefinido de cliente de estudio existe en la organización cliente (EST-5).
    expect(TenancyScope::runAs(EST_CLI_A, fn () => DB::table('roles')->where('code', 'estudio_cliente')->exists()))->toBeTrue();

    // La cartera muestra solo al cliente A, con estados y fechas (sin montos).
    $list = estCall($this->firmPayroll, 'get', '/partner/clients');
    $this->assertMatchesOpenApi($list, 'get', '/partner/clients', 200);
    expect(collect($list->json('data'))->pluck('tenant_id')->all())->toBe([EST_CLI_A])
        ->and($list->json('data.0.access'))->toBe('active')
        ->and($list->json('data.0.headcount'))->toBe(0)
        ->and($list->json('data.0'))->not->toHaveKey('total_cost');
    $this->assertMatchesOpenApi(estCall($this->firmAdmin, 'get', '/partner/clients/'.EST_CLI_B), 'get', '/partner/clients/{id}', 404);

    // Cambio rápido de cliente: enlace de un solo uso hacia el host del cliente.
    config(['tenancy.app_url' => 'https://{slug}gestiahr.test']);
    $enter = estCall($this->firmPayroll, 'post', '/partner/clients/'.EST_CLI_A.'/enter');
    $this->assertMatchesOpenApi($enter, 'post', '/partner/clients/{id}/enter', 200);
    expect($enter->json('data.entry_url'))->toStartWith('https://est-cliente-agestiahr.test/estudio/entrar#t=');
    $this->assertMatchesOpenApi(estCall($this->firmPayroll, 'post', '/partner/clients/'.EST_CLI_B.'/enter'), 'post', '/partner/clients/{id}/enter', 404);

    $session = estEnterWith(EST_CLI_A, (string) $enter->json('data.entry_url'));
    $this->assertMatchesOpenApi($session, 'post', '/auth/partner/enter', 200);
    $cookie = (string) $session->getCookie((string) config('identity.session_cookie'), false)?->getValue();
    // El enlace sirve una vez.
    $this->assertMatchesOpenApi(estEnterWith(EST_CLI_A, (string) $enter->json('data.entry_url')), 'post', '/auth/partner/enter', 422);

    // La persona del estudio opera con el rol delegado dentro del cliente A, y su auditoría queda marcada «partner».
    $delegate = TenancyScope::runAs(EST_CLI_A, fn () => DB::table('partner_delegated_users')->where('firm_user_id', $this->firmPayroll->id)->first());
    expect($delegate)->not->toBeNull()
        ->and($delegate->firm_user_name)->toBe('Bruno Salas');
    estSession(EST_CLI_A, $cookie, 'GET', '/payroll-groups')->assertOk();
    estSession(EST_CLI_A, $cookie, 'GET', '/partner-access')->assertStatus(403);
    $audit = TenancyScope::runAs(EST_CLI_A, fn () => DB::table('audit_events')->where('actor_user_id', $delegate->user_id)->pluck('actor_kind', 'action')->all());
    expect($audit['partner.session_started'] ?? null)->toBe('partner')
        ->and($audit['partner.entry_link_issued'] ?? null)->toBe('partner');

    // Aislamiento: el administrador de B no ve ni revoca la delegación de A.
    $this->assertMatchesOpenApi(estCall($this->adminB, 'get', '/partner-access'), 'get', '/partner-access', 200);
    expect(estCall($this->adminB, 'get', '/partner-access')->json('data'))->toBe([]);
    $this->assertMatchesOpenApi(estCall($this->adminB, 'post', "/partner-access/{$grantId}/revoke"), 'post', '/partner-access/{id}/revoke', 404);

    // Revocar: cuentas desactivadas, sesión cerrada, vínculo terminado con fecha; el estudio deja de entrar.
    $access = estCall($this->adminA, 'get', '/partner-access');
    expect($access->json('data.0.people.0.name'))->toBe('Bruno Salas')
        ->and($access->json('data.0.people.0.last_entry_at'))->not->toBeNull();
    $revoked = estCall($this->adminA, 'post', "/partner-access/{$grantId}/revoke");
    $this->assertMatchesOpenApi($revoked, 'post', '/partner-access/{id}/revoke', 200);
    expect($revoked->json('data.status'))->toBe('revoked');
    estSession(EST_CLI_A, $cookie, 'GET', '/payroll-groups')->assertStatus(401);
    expect(TenancyScope::runAs(EST_CLI_A, fn () => DB::table('users')->where('id', $delegate->user_id)->value('status')))->toBe('disabled');
    $after = estCall($this->firmAdmin, 'get', '/partner/clients');
    expect($after->json('data.0.status'))->toBe('revoked')
        ->and($after->json('data.0.ended_on'))->toBe('2026-11-16')
        ->and($after->json('data.0.access'))->toBe('revoked');
    $this->assertMatchesOpenApi(estCall($this->firmPayroll, 'post', '/partner/clients/'.EST_CLI_A.'/enter'), 'post', '/partner/clients/{id}/enter', 404);
    // Revocar dos veces es transición inválida.
    $this->assertMatchesOpenApi(estCall($this->adminA, 'post', "/partner-access/{$grantId}/revoke"), 'post', '/partner-access/{id}/revoke', 409);
    expect(estCall($this->adminA, 'post', "/partner-access/{$grantId}/revoke")->json('error.code'))->toBe('invalid_transition');
});

test('EST-1 · EST-2 · permisos, módulo contratado y límite de clientes del estudio (RN-EST-07)', function (): void {
    $this->assertMatchesOpenApi(estCall($this->firmEmployee, 'get', '/partner/clients'), 'get', '/partner/clients', 403);
    $this->assertMatchesOpenApi(estCall($this->firmPayroll, 'post', '/partner/clients', []), 'post', '/partner/clients', 403);
    $this->assertMatchesOpenApi(estCall($this->firmAdmin, 'post', '/partner/clients', ['slug' => 'X']), 'post', '/partner/clients', 422);
    $this->assertMatchesOpenApi(estCall($this->firmAdmin, 'post', '/partner/batch-runs', ['action' => 'nada']), 'post', '/partner/batch-runs', 422);

    // Límite del plan: con un solo cupo, el segundo cliente no puede vincular al estudio.
    TenancyScope::runAs(EST_FIRM, fn () => app(ParameterResolver::class)->set('estudio.max_clientes', 1, 'organization', null, null, 'Plan del estudio'));
    estCall($this->firmAdmin, 'get', '/partner/clients')->assertOk();
    estGrant($this, $this->adminA, EST_CLI_A)->assertCreated();
    $limit = estGrant($this, $this->adminB, EST_CLI_B);
    $this->assertMatchesOpenApi($limit, 'post', '/partner-access', 409);
    expect($limit->json('error.code'))->toBe('partner_client_limit');
    $create = estCall($this->firmAdmin, 'post', '/partner/clients', ['slug' => 'est-nuevo', 'name' => 'Nuevo', 'legal_name' => 'Nuevo S.A.C.',
        'tax_id' => '20555000999', 'admin_name' => 'Gina Nueva', 'admin_email' => 'gina@nuevo.pe']);
    $this->assertMatchesOpenApi($create, 'post', '/partner/clients', 409);

    // Sin el módulo «Estudio contable», la consola responde 403 module_not_enabled.
    IdentityFixtures::disableModule(EST_FIRM, 'partner');
    $off = estCall($this->firmAdmin, 'get', '/partner/clients');
    $this->assertMatchesOpenApi($off, 'get', '/partner/clients', 403);
    expect($off->json('error.code'))->toBe('module_not_enabled');
});

test('EST-2 · el estudio crea una organización cliente con las plantillas del país y la delegación registrada', function (): void {
    $create = estCall($this->firmAdmin, 'post', '/partner/clients', ['slug' => 'est-nuevo', 'name' => 'Panadería Nueva', 'legal_name' => 'Panadería Nueva S.A.C.',
        'tax_id' => '20555000999', 'admin_name' => 'Gina Nueva', 'admin_email' => 'gina@nuevo.pe']);
    $this->assertMatchesOpenApi($create, 'post', '/partner/clients', 201);
    $tenant = (string) $create->json('data.tenant_id');
    expect($create->json('data.created_by_firm'))->toBeTrue()
        ->and($create->json('data.status'))->toBe('active')
        ->and($create->json('data.access'))->toBe('active')
        ->and(DB::table('tenants')->where('id', $tenant)->value('is_partner_managed'))->toBeTrue();

    $inside = TenancyScope::runAs($tenant, fn (): array => [
        'grant_role' => DB::table('partner_access_grants as g')->join('roles as r', 'r.id', '=', 'g.role_id')->whereNull('g.revoked_at')->value('r.system_role_code'),
        'contract_types' => DB::table('contract_types')->count(),
        'pack' => DB::table('tenant_country_packs')->value('country_pack_code'),
        'admin' => DB::table('users')->where('display_name', 'Gina Nueva')->where('status', 'invited')->exists(),
    ]);
    expect($inside['grant_role'])->toBe('payroll')
        ->and($inside['contract_types'])->toBeGreaterThan(0)
        ->and($inside['pack'])->toBe('pe-base')
        ->and($inside['admin'])->toBeTrue();
    // El nuevo cliente sigue aislado: su administrador no ve la cartera del estudio ni otras organizaciones.
    expect(estCall($this->firmAdmin, 'get', '/partner/clients')->json('data.0.tenant_id'))->toBe($tenant);
});

test('EST-3 · EST-4 · lote por cliente sin que un fallo afecte a los demás, y tablero ordenado por vencimiento', function (): void {
    estGrant($this, $this->adminA, EST_CLI_A)->assertCreated();
    estGrant($this, $this->adminC, EST_CLI_C)->assertCreated();
    $groupA = estGroup(EST_CLI_A, $this->entities[EST_CLI_A], 'MENS-A');
    $groupC = estGroup(EST_CLI_C, $this->entities[EST_CLI_C], 'MENS-C');
    // En C el periodo anterior sigue abierto: abrir el siguiente falla solo para C.
    TenancyScope::runAs(EST_CLI_C, fn () => DB::table('payroll_periods')->insert(['tenant_id' => EST_CLI_C, 'payroll_group_id' => $groupC, 'kind' => 'regular',
        'period_year' => 2026, 'period_number' => 10, 'starts_on' => '2026-10-01', 'ends_on' => '2026-10-31', 'status' => 'open']));

    // B no es cliente del estudio: el lote se rechaza entero.
    $foreign = estCall($this->firmPayroll, 'post', '/partner/batch-runs', ['action' => 'open_period', 'month' => '2026-11', 'tenant_ids' => [EST_CLI_A, EST_CLI_B]]);
    $this->assertMatchesOpenApi($foreign, 'post', '/partner/batch-runs', 422);
    $this->assertMatchesOpenApi(estCall($this->firmEmployee, 'post', '/partner/batch-runs', ['action' => 'open_period', 'month' => '2026-11', 'tenant_ids' => [EST_CLI_A]]), 'post', '/partner/batch-runs', 403);

    $run = estCall($this->firmPayroll, 'post', '/partner/batch-runs', ['action' => 'open_period', 'month' => '2026-11', 'tenant_ids' => [EST_CLI_A, EST_CLI_C]]);
    $this->assertMatchesOpenApi($run, 'post', '/partner/batch-runs', 201);
    $results = collect($run->json('data.results'))->keyBy('tenant_id');
    expect($results[EST_CLI_A]['ok'])->toBeTrue()
        ->and($results[EST_CLI_A]['done'])->toBe(1)
        ->and($results[EST_CLI_C]['ok'])->toBeFalse()
        ->and($results[EST_CLI_C]['messages'])->not->toBe([])
        ->and($run->json('data.succeeded'))->toBe(1)
        ->and($run->json('data.failed'))->toBe(1);
    // El periodo se abrió dentro de A con la cuenta delegada, y la auditoría de A lo marca «partner».
    $opened = TenancyScope::runAs(EST_CLI_A, fn () => DB::table('payroll_periods')->where('payroll_group_id', $groupA)->where('period_number', 11)->first(['id', 'opened_by_user_id']));
    expect($opened)->not->toBeNull();
    $kind = TenancyScope::runAs(EST_CLI_A, fn () => DB::table('audit_events')->where('action', 'payroll_period.opened')->where('entity_id', $opened->id)->value('actor_kind'));
    expect($kind)->toBe('partner')
        ->and(TenancyScope::runAs(EST_CLI_A, fn () => DB::table('partner_delegated_users')->where('user_id', $opened->opened_by_user_id)->exists()))->toBeTrue();
    expect(TenancyScope::runAs(EST_CLI_C, fn () => DB::table('payroll_periods')->where('period_number', 11)->exists()))->toBeFalse();

    $history = estCall($this->firmAdmin, 'get', '/partner/batch-runs');
    $this->assertMatchesOpenApi($history, 'get', '/partner/batch-runs', 200);
    expect($history->json('data.0.action'))->toBe('open_period');
    $overview = estCall($this->firmAdmin, 'get', '/partner/payroll-overview');
    $this->assertMatchesOpenApi($overview, 'get', '/partner/payroll-overview', 200);
    $byTenant = collect($overview->json('data'))->keyBy('tenant_id');
    expect($byTenant[EST_CLI_A]['groups'][0]['period'])->toBe('2026-11')
        ->and($byTenant[EST_CLI_A]['groups'][0]['status'])->toBe('open')
        ->and($byTenant[EST_CLI_C]['groups'][0]['period'])->toBe('2026-10');

    // EST-4 · Vencimientos: una obligación de A y una declaración de C, la más próxima primero.
    TenancyScope::runAs(EST_CLI_A, fn () => DB::table('compliance_obligations')->insert(['tenant_id' => EST_CLI_A, 'legal_entity_id' => $this->entities[EST_CLI_A],
        'name' => 'Reglamento interno de SST', 'obligation_key' => 'sst_regulations', 'applies' => true, 'status' => 'at_risk', 'due_on' => '2026-12-10']));
    TenancyScope::runAs(EST_CLI_C, fn () => DB::table('statutory_filings')->insert(['tenant_id' => EST_CLI_C, 'legal_entity_id' => $this->entities[EST_CLI_C],
        'kind' => 'plame', 'period_code' => '202610', 'status' => 'generated', 'due_on' => '2026-11-20']));
    $board = estCall($this->firmPayroll, 'get', '/partner/obligations');
    $this->assertMatchesOpenApi($board, 'get', '/partner/obligations', 200);
    expect(collect($board->json('data'))->pluck('tenant_id')->all())->toBe([EST_CLI_C, EST_CLI_A])
        ->and($board->json('data.0.kind'))->toBe('filing')
        ->and($board->json('data.0.link'))->toContain('/nomina/declaraciones')
        ->and($board->json('data.1.link'))->toContain('/cumplimiento?obligacion=');
    expect(collect(estCall($this->firmPayroll, 'get', '/partner/obligations?tenant_id='.EST_CLI_A)->json('data'))->pluck('tenant_id')->unique()->all())->toBe([EST_CLI_A]);
    $clients = collect(estCall($this->firmPayroll, 'get', '/partner/clients')->json('data'))->keyBy('tenant_id');
    expect($clients[EST_CLI_C]['next_deadline'])->toBe('2026-11-20')
        ->and($clients[EST_CLI_A]['compliance'])->toBe('amber');
});

test('EST-5 · la empresa cliente aprueba la planilla y el cierre la exige', function (): void {
    estGrant($this, $this->adminA, EST_CLI_A)->assertCreated();
    $group = estGroup(EST_CLI_A, $this->entities[EST_CLI_A], 'MENS-A');
    $period = TenancyScope::runAs(EST_CLI_A, fn (): string => (string) DB::table('payroll_periods')->insertGetId(['tenant_id' => EST_CLI_A, 'payroll_group_id' => $group,
        'kind' => 'regular', 'period_year' => 2026, 'period_number' => 11, 'starts_on' => '2026-11-01', 'ends_on' => '2026-11-30', 'status' => 'approved']));
    $contact = TenancyScope::runAs(EST_CLI_A, function (): User {
        $u = User::factory()->create(['display_name' => 'Hilda Contacto']);
        $u->roleAssignments()->create(['role_id' => Role::query()->where('code', 'estudio_cliente')->value('id')]);

        return $u;
    });
    $gate = fn (): bool => TenancyScope::runAs(EST_CLI_A, fn (): bool => app(ClientApprovalGate::class)->blocksClose($period));

    $periods = estCall($contact, 'get', '/partner-portal/periods');
    $this->assertMatchesOpenApi($periods, 'get', '/partner-portal/periods', 200);
    expect($periods->json('data.0.id'))->toBe($period)
        ->and($periods->json('data.0.approval'))->toBeNull()
        ->and($periods->json('meta.has_active_firm'))->toBeTrue()
        ->and($gate())->toBeTrue();
    // El cierre espera la aprobación de la empresa cliente.
    $payroll = estUser(EST_CLI_A, 'payroll', 'Iván Planilla', 'ivan@cliente-a.pe');
    $close = estCall($payroll, 'post', "/payroll-periods/{$period}/close");
    expect($close->status())->toBe(409)
        ->and($close->json('error.code'))->toBe('client_approval_required');

    $this->assertMatchesOpenApi(estCall($contact, 'post', "/payroll-periods/{$period}/client-approval", ['decision' => 'rejected']), 'post', '/payroll-periods/{id}/client-approval', 422);
    $this->assertMatchesOpenApi(estCall($this->firmEmployee, 'post', "/payroll-periods/{$period}/client-approval", ['decision' => 'approved']), 'post', '/payroll-periods/{id}/client-approval', 403);
    $this->assertMatchesOpenApi(estCall($this->adminB, 'post', "/payroll-periods/{$period}/client-approval", ['decision' => 'approved']), 'post', '/payroll-periods/{id}/client-approval', 404);
    $ok = estCall($contact, 'post', "/payroll-periods/{$period}/client-approval", ['decision' => 'approved', 'comment' => 'Conforme']);
    $this->assertMatchesOpenApi($ok, 'post', '/payroll-periods/{id}/client-approval', 201);
    expect($ok->json('data.decision'))->toBe('approved')
        ->and($gate())->toBeFalse();
    expect(TenancyScope::runAs(EST_CLI_A, fn () => DB::table('audit_events')->where('action', 'partner.payroll_approved')->where('entity_id', $period)->value('actor_user_id')))->toBe($contact->id);

    // Un periodo aún abierto no se aprueba (transición inválida); quien calculó no aprueba (RN-EST-04).
    $open = TenancyScope::runAs(EST_CLI_A, fn (): string => (string) DB::table('payroll_periods')->insertGetId(['tenant_id' => EST_CLI_A, 'payroll_group_id' => $group,
        'kind' => 'regular', 'period_year' => 2026, 'period_number' => 12, 'starts_on' => '2026-12-01', 'ends_on' => '2026-12-31', 'status' => 'open']));
    $this->assertMatchesOpenApi(estCall($contact, 'post', "/payroll-periods/{$open}/client-approval", ['decision' => 'approved']), 'post', '/payroll-periods/{id}/client-approval', 409);
    TenancyScope::runAs(EST_CLI_A, fn () => DB::table('payroll_periods')->where('id', $open)->update(['status' => 'calculated']));
    TenancyScope::runAs(EST_CLI_A, fn () => DB::table('payroll_runs')->insert(['tenant_id' => EST_CLI_A, 'payroll_period_id' => $open, 'run_number' => 1, 'kind' => 'calculation',
        'status' => 'completed', 'requested_by_user_id' => $contact->id]));
    $self = estCall($contact, 'post', "/payroll-periods/{$open}/client-approval", ['decision' => 'approved']);
    expect($self->status())->toBe(409)
        ->and($self->json('error.code'))->toBe('segregation_of_duties');

    // P-23 · Sin estudio con acceso vigente, el portal lo informa.
    TenancyScope::runAs(EST_CLI_A, fn () => DB::table('partner_access_grants')->update(['revoked_at' => now()]));
    expect(estCall($contact, 'get', '/partner-portal/periods')->json('meta.has_active_firm'))->toBeFalse();

    // Con el parámetro apagado, el cierre ya no espera a la empresa cliente.
    TenancyScope::runAs(EST_CLI_A, fn () => app(ParameterResolver::class)->set('estudio.aprobacion_cliente_obligatoria', false, 'organization', null, null, 'El cliente delega todo'));
    expect(TenancyScope::runAs(EST_CLI_A, fn (): bool => app(ClientApprovalGate::class)->blocksClose($open)))->toBeFalse();
});
