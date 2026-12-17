<?php

/**
 * API-1 a API-5 · API pública con tokens y alcances, portal de desarrolladores, límites de uso y versionado, webhooks
 * firmados que salen del outbox y servidor MCP de solo consulta.
 */

use App\Modules\Identity\Application\ApiTokens\ApiTokenService;
use App\Modules\PublicApi\Application\WebhookDeliveries;
use App\Modules\PublicApi\Domain\WebhookSignature;
use App\Shared\Identity\ApiTokenContext;
use App\Shared\Integrations\Fake\FakeWebhookAdapter;
use App\Shared\Integrations\Ports\WebhookPort;
use App\Shared\Outbox\Commands\DispatchOutboxCommand;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\OutboxService;
use App\Shared\Permissions\ModuleGate;
use App\Shared\Permissions\PermissionResolver;
use App\Shared\Settings\ParameterResolver;
use App\Shared\Tenancy\TenancyScope;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\AttendanceFixtures as F;
use Tests\Support\IdentityFixtures;

uses(DatabaseTransactions::class);

const API_TENANT = 'aaaaaaaa-0091-4000-8000-0000000000d1';
const API_OTHER = 'bbbbbbbb-0091-4000-8000-0000000000d2';

beforeEach(function (): void {
    if (DB::getDriverName() !== 'pgsql') {
        test()->markTestSkipped('Requiere PostgreSQL.');
    }
    $this->travelTo(CarbonImmutable::parse('2026-12-14 10:00:00'));
    $this->freezeSecond();
    TenancyScope::clear();
    F::tenant(API_TENANT, 'api-org');
    F::tenant(API_OTHER, 'api-otra');
    $this->org = F::organization(API_TENANT);
    $this->admin = F::user(API_TENANT, 'admin_empresa');
    $this->employee = F::user(API_TENANT, 'empleado', $this->org['person']);
    $this->outsider = F::user(API_OTHER, 'admin_empresa');
    $this->hooks = app(WebhookPort::class);
    expect($this->hooks)->toBeInstanceOf(FakeWebhookAdapter::class);
    $this->hooks->sent = [];
    $this->hooks->respond();
});

afterEach(function (): void {
    app(ApiTokenContext::class)->clear();
    TenancyScope::clear();
});

/** Petición con sesión de usuario (sin cabecera Authorization de una llamada anterior). */
function apiCall($user, string $method, string $path, array $body = [], ?string $tenant = null): TestResponse
{
    test()->flushHeaders();
    app(ApiTokenContext::class)->clear();

    return F::call($user, $tenant ?? (string) $user->tenant_id, $method, $path, $body);
}

/** Petición con un token de API (sin sesión). */
function apiBearer(string $token, string $method, string $path, array $body = [], string $tenant = API_TENANT): TestResponse
{
    test()->flushHeaders();
    app(ApiTokenContext::class)->clear();

    return F::call(null, $tenant, $method, $path, $body, ['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json']);
}

/**
 * @param  list<string>  $scopes
 * @return array<string, mixed>
 */
function apiNewToken($user, array $scopes, array $extra = []): array
{
    $r = apiCall($user, 'POST', '/api-tokens', ['name' => 'ERP contable', 'scopes' => $scopes] + $extra);
    $r->assertStatus(201);

    return $r->json('data');
}

function apiDispatch(): void
{
    TenancyScope::runAs(API_TENANT, fn () => DispatchOutboxCommand::processOutbox(app(OutboxService::class), 200));
}

// ---------------------------------------------------------------- API-1

test('API-1 · el token se muestra una sola vez, se guarda solo su huella y la creación queda auditada', function (): void {
    $r = apiCall($this->admin, 'POST', '/api-tokens', ['name' => 'ERP contable', 'scopes' => ['integrations.webhooks.view'], 'expires_at' => '2027-06-30T00:00:00Z']);
    $this->assertMatchesOpenApi($r, 'post', '/api-tokens', 201);
    $token = (string) $r->json('data.token');
    expect($token)->toStartWith('ghr_')
        ->and($r->json('data.token_prefix'))->toBe(substr($token, 0, 12))
        ->and($r->json('data.status'))->toBe('active')
        ->and($r->json('data.owner_user_id'))->toBe($this->admin->id);

    $id = (string) $r->json('data.id');
    $row = TenancyScope::runAs(API_TENANT, fn () => DB::table('api_tokens')->where('id', $id)->first());
    expect($row->token_hash)->toBe(hash('sha256', $token))
        ->and(json_encode($row))->not->toContain($token);

    $show = apiCall($this->admin, 'GET', "/api-tokens/{$id}");
    $this->assertMatchesOpenApi($show, 'get', '/api-tokens/{id}', 200);
    expect($show->json('data'))->not->toHaveKey('token');
    $list = apiCall($this->admin, 'GET', '/api-tokens');
    $this->assertMatchesOpenApi($list, 'get', '/api-tokens', 200);
    expect($list->json('data.0.id'))->toBe($id);

    $audit = TenancyScope::runAs(API_TENANT, fn () => DB::table('audit_events')->where('action', 'api_token.created')->where('entity_id', $id)->first());
    expect($audit)->not->toBeNull()->and((string) $audit->after_data)->not->toContain($token);
    expect(TenancyScope::runAs(API_TENANT, fn () => DB::table('outbox_events')->where('event_type', DomainEventTypes::API_CREDENTIAL_CREATED)->where('aggregate_id', $id)->exists()))->toBeTrue();
});

test('API-1 · RN-API-01 · un token solo accede a sus alcances y a su organización, y lo que hace queda como «api_token»', function (): void {
    $t = apiNewToken($this->admin, ['integrations.webhooks.view', 'integrations.webhooks.create']);

    $this->assertMatchesOpenApi(apiBearer($t['token'], 'GET', '/webhook-endpoints'), 'get', '/webhook-endpoints', 200);
    // Fuera de sus alcances: 403 aunque su dueño sea administrador.
    $this->assertMatchesOpenApi(apiBearer($t['token'], 'GET', '/api-tokens'), 'get', '/api-tokens', 403);
    // En otra organización el token no existe.
    $this->assertMatchesOpenApi(apiBearer($t['token'], 'GET', '/webhook-endpoints', [], API_OTHER), 'get', '/webhook-endpoints', 401);
    // Un token inventado o con otro formato.
    apiBearer('ghr_inventado_'.Str::random(40), 'GET', '/webhook-endpoints')->assertStatus(401);

    // La API pública usa los mismos servicios y validaciones: un alta inválida responde 422 igual que en la aplicación.
    $this->assertMatchesOpenApi(apiBearer($t['token'], 'POST', '/webhook-endpoints', ['url' => 'http://receptor.example.test/h', 'events' => ['employee.created']]),
        'post', '/webhook-endpoints', 422);
    $ok = apiBearer($t['token'], 'POST', '/webhook-endpoints', ['url' => 'https://receptor.example.test/h', 'events' => ['employee.created']]);
    $ok->assertStatus(201);
    $audit = TenancyScope::runAs(API_TENANT, fn () => DB::table('audit_events')->where('action', 'webhook_endpoint.created')->where('entity_id', $ok->json('data.id'))->first());
    expect($audit->actor_kind)->toBe('api_token')->and($audit->actor_user_id)->toBe($this->admin->id);

    // Registro de llamadas por token.
    $calls = TenancyScope::runAs(API_TENANT, fn () => DB::table('api_request_logs')->where('api_token_id', $t['id'])->get());
    expect($calls)->toHaveCount(4)
        ->and($calls->pluck('path')->unique()->values()->all())->toContain('/api/v1/webhook-endpoints', '/api/v1/api-tokens');
});

test('API-1 · RN-API-02 · los campos sensibles fuera de los alcances no se conceden aunque el dueño los tenga', function (): void {
    $t = apiNewToken($this->admin, ['people.employments.view']);
    $tokenId = $t['id'];
    $effective = TenancyScope::runAs(API_TENANT, function () use ($tokenId): mixed {
        app(PermissionResolver::class)->forget();
        app(ApiTokenContext::class)->enter(['id' => $tokenId, 'kind' => 'service', 'owner_user_id' => $this->admin->id, 'scopes' => ['people.employments.view'], 'rate_limit_per_minute' => null]);

        return app(PermissionResolver::class)->for($this->admin->id);
    });
    expect($effective->has('people.employments.view'))->toBeTrue()
        ->and($effective->has('people.employments.salary.view'))->toBeFalse()
        ->and($effective->isCompanyAdmin())->toBeFalse()
        ->and(array_keys($effective->actions + $effective->fields))->toBe(['people.employments.view']);
    app(ApiTokenContext::class)->clear();
    app(PermissionResolver::class)->forget();
    $full = TenancyScope::runAs(API_TENANT, fn () => app(PermissionResolver::class)->for($this->admin->id));
    expect($full->has('people.employments.salary.view'))->toBeTrue();
});

test('API-1 · nadie concede un alcance que no tiene ni uno inexistente', function (): void {
    $limited = IdentityFixtures::userWithPermissions(API_TENANT, ['identity.api_tokens.create', 'identity.api_tokens.view', 'integrations.webhooks.view']);
    $this->assertMatchesOpenApi(apiCall($limited, 'POST', '/api-tokens', ['name' => 'x', 'scopes' => ['identity.roles.view']]), 'post', '/api-tokens', 422);
    apiCall($limited, 'POST', '/api-tokens', ['name' => 'x', 'scopes' => ['no.existe.view']])->assertStatus(422)->assertJsonPath('error.details.0.rule', 'api_token_scope_unknown');
    apiCall($limited, 'POST', '/api-tokens', ['name' => 'x', 'scopes' => ['*']])->assertStatus(422)->assertJsonPath('error.details.0.rule', 'api_token_scope_invalid');
    apiCall($limited, 'POST', '/api-tokens', ['name' => 'x', 'scopes' => ['integrations.webhooks.view'], 'expires_at' => '2026-01-01'])->assertStatus(422);
    apiCall($limited, 'POST', '/api-tokens', ['name' => 'x', 'scopes' => ['integrations.webhooks.view'], 'ip_allowlist' => ['999.1.1.1']])->assertStatus(422);
    // Un prefijo «.*» se acepta si tiene al menos uno de esos permisos.
    apiCall($limited, 'POST', '/api-tokens', ['name' => 'x', 'scopes' => ['integrations.webhooks.*']])->assertStatus(201);

    $scopes = apiCall($limited, 'GET', '/api-scopes');
    $this->assertMatchesOpenApi($scopes, 'get', '/api-scopes', 200);
    expect(collect($scopes->json('data'))->pluck('code')->sort()->values()->all())->toBe(['identity.api_tokens.create', 'identity.api_tokens.view', 'integrations.webhooks.view']);
});

test('API-1 · revocar es una acción: el token deja de valer y revocarlo otra vez responde 409', function (): void {
    $t = apiNewToken($this->admin, ['integrations.webhooks.view']);
    apiBearer($t['token'], 'GET', '/webhook-endpoints')->assertOk();

    $r = apiCall($this->admin, 'POST', "/api-tokens/{$t['id']}/revoke", ['reason' => 'El proveedor terminó el contrato']);
    $this->assertMatchesOpenApi($r, 'post', '/api-tokens/{id}/revoke', 200);
    expect($r->json('data.status'))->toBe('revoked');
    apiBearer($t['token'], 'GET', '/webhook-endpoints')->assertStatus(401);

    $again = apiCall($this->admin, 'POST', "/api-tokens/{$t['id']}/revoke");
    $this->assertMatchesOpenApi($again, 'post', '/api-tokens/{id}/revoke', 409);
    expect($again->json('error.code'))->toBe('invalid_transition');
    expect(TenancyScope::runAs(API_TENANT, fn () => DB::table('audit_events')->where('action', 'api_token.revoked')->where('entity_id', $t['id'])->value('reason')))->toBe('El proveedor terminó el contrato');
});

test('API-1 · un token vencido, fuera de su IP permitida o de un dueño desactivado no autentica', function (): void {
    $expiring = apiNewToken($this->admin, ['integrations.webhooks.view'], ['expires_at' => '2026-12-20T00:00:00Z']);
    $ip = apiNewToken($this->admin, ['integrations.webhooks.view'], ['ip_allowlist' => ['203.0.113.0/24']]);
    apiBearer($expiring['token'], 'GET', '/webhook-endpoints')->assertOk();
    // Las pruebas llegan desde 127.0.0.1, fuera del rango permitido.
    apiBearer($ip['token'], 'GET', '/webhook-endpoints')->assertStatus(401);

    $this->travelTo(CarbonImmutable::parse('2026-12-21 10:00:00'));
    apiBearer($expiring['token'], 'GET', '/webhook-endpoints')->assertStatus(401);
    expect(apiCall($this->admin, 'GET', "/api-tokens/{$expiring['id']}")->json('data.status'))->toBe('expired');

    $other = apiNewToken($this->admin, ['integrations.webhooks.view']);
    TenancyScope::runAs(API_TENANT, fn () => DB::table('users')->where('id', $this->admin->id)->update(['status' => 'disabled']));
    apiBearer($other['token'], 'GET', '/webhook-endpoints')->assertStatus(401);
});

test('API-1 · RN-API-08 · un token sin uso o cuyo dueño perdió permisos queda para revisión', function (): void {
    $hr = IdentityFixtures::userWithPermissions(API_TENANT, ['identity.api_tokens.create', 'identity.api_tokens.view', 'integrations.webhooks.view']);
    $t = apiNewToken($hr, ['integrations.webhooks.view']);
    expect($t['needs_review'])->toBeFalse();

    $this->travelTo(CarbonImmutable::parse('2027-04-01 10:00:00'));
    $show = apiCall($this->admin, 'GET', "/api-tokens/{$t['id']}");
    expect($show->json('data.needs_review'))->toBeTrue()->and($show->json('data.review_reasons'))->toBe(['unused']);

    TenancyScope::runAs(API_TENANT, fn () => DB::table('role_permissions')->where('permission_code', 'integrations.webhooks.view')
        ->whereIn('role_id', DB::table('user_roles')->where('user_id', $hr->id)->pluck('role_id'))->delete());
    expect(apiCall($this->admin, 'GET', "/api-tokens/{$t['id']}")->json('data.review_reasons'))->toBe(['unused', 'owner_lost_permissions']);
});

test('API-1 · permisos, módulo contratado y aislamiento', function (): void {
    $t = apiNewToken($this->admin, ['integrations.webhooks.view']);
    $this->assertMatchesOpenApi(apiCall($this->employee, 'GET', '/api-tokens'), 'get', '/api-tokens', 403);
    $this->assertMatchesOpenApi(apiCall($this->employee, 'POST', '/api-tokens', ['name' => 'x', 'scopes' => ['integrations.webhooks.view']]), 'post', '/api-tokens', 403);
    $this->assertMatchesOpenApi(apiCall($this->outsider, 'GET', "/api-tokens/{$t['id']}"), 'get', '/api-tokens/{id}', 404);
    $this->assertMatchesOpenApi(apiCall($this->outsider, 'POST', "/api-tokens/{$t['id']}/revoke"), 'post', '/api-tokens/{id}/revoke', 404);
    expect(collect(apiCall($this->outsider, 'GET', '/api-tokens')->json('data'))->pluck('id')->all())->not->toContain($t['id']);

    IdentityFixtures::disableModule(API_TENANT, 'integrations');
    app(ModuleGate::class)->forget();
    apiCall($this->admin, 'GET', '/api-tokens')->assertStatus(403)->assertJsonPath('error.code', 'module_not_enabled');
    // Con el módulo apagado el token tampoco opera (mismas validaciones que la aplicación).
    apiBearer($t['token'], 'GET', '/webhook-endpoints')->assertStatus(403)->assertJsonPath('error.code', 'module_not_enabled');
});

// ---------------------------------------------------------------- API-3

test('API-3 · RN-API-03 · superar el límite del token responde 429 con el tiempo de espera y queda en el registro de llamadas', function (): void {
    $t = apiNewToken($this->admin, ['integrations.webhooks.view'], ['rate_limit_per_minute' => 2]);
    apiBearer($t['token'], 'GET', '/webhook-endpoints')->assertOk();
    apiBearer($t['token'], 'GET', '/webhook-endpoints')->assertOk();
    $limited = apiBearer($t['token'], 'GET', '/webhook-endpoints');
    $this->assertMatchesOpenApi($limited, 'get', '/webhook-endpoints', 429);
    expect($limited->json('error.code'))->toBe('rate_limited')->and((int) $limited->headers->get('Retry-After'))->toBeGreaterThan(0);
    // El límite es por token: la sesión del mismo administrador sigue operando.
    apiCall($this->admin, 'GET', '/webhook-endpoints')->assertOk();

    $log = apiCall($this->admin, 'GET', '/api-request-logs?filter[api_token_id]='.$t['id']);
    $this->assertMatchesOpenApi($log, 'get', '/api-request-logs', 200);
    expect($log->json('meta.summary.calls'))->toBe(3)->and($log->json('meta.summary.throttled'))->toBe(1)
        ->and($log->json('data.0.token_name'))->toBe('ERP contable');
    $this->assertMatchesOpenApi(apiCall($this->employee, 'GET', '/api-request-logs'), 'get', '/api-request-logs', 403);
    expect(apiCall($this->outsider, 'GET', '/api-request-logs')->json('meta.summary.calls'))->toBe(0);
});

test('API-3 · RN-API-06 · cada respuesta declara su versión y una versión anunciada para retiro lleva Deprecation y Sunset', function (): void {
    $r = apiCall($this->admin, 'GET', '/api-tokens');
    expect($r->headers->get('X-Api-Version'))->toBe('v1')->and($r->headers->has('Deprecation'))->toBeFalse();

    config(['public_api.versions.v1.deprecated_on' => '2027-01-01', 'public_api.versions.v1.sunset_on' => '2027-07-01']);
    $old = apiCall($this->admin, 'GET', '/api-tokens');
    expect($old->headers->get('Deprecation'))->toBe('@'.strtotime('2027-01-01 00:00:00 UTC'))
        ->and($old->headers->get('Sunset'))->toBe('Thu, 01 Jul 2027 00:00:00 GMT')
        ->and($old->headers->get('Link'))->toContain('changelog');
});

// ---------------------------------------------------------------- API-2

test('API-2 · el portal es público: contrato, referencia generada desde él, registro de cambios y entorno de pruebas', function (): void {
    test()->flushHeaders();
    app('auth')->forgetGuards();
    $spec = $this->withHeaders(['X-Tenant-Id' => API_TENANT])->get('/api/v1/public/developer/openapi');
    $spec->assertOk();
    expect($spec->headers->get('Content-Type'))->toContain('application/yaml')
        ->and(file_get_contents($spec->baseResponse->getFile()->getPathname()))->toStartWith('openapi:');

    $ref = $this->getJson('/api/v1/public/developer/reference');
    $this->assertMatchesOpenApi($ref, 'get', '/public/developer/reference', 200);
    $paths = collect($ref->json('data.groups'))->flatMap(fn (array $g) => array_column($g['operations'], 'path'));
    expect($paths)->toContain('/api-tokens', '/webhook-endpoints', '/mcp')
        ->and($paths->filter(fn (string $p) => str_starts_with($p, '/platform/'))->all())->toBe([])
        ->and($ref->json('data.authentication.scheme'))->toBe('bearer');

    $log = $this->getJson('/api/v1/public/developer/changelog');
    $this->assertMatchesOpenApi($log, 'get', '/public/developer/changelog', 200);
    expect($log->json('data.versions.0.version'))->toBe('v1')->and($log->json('data.entries'))->not->toBeEmpty();

    TenancyScope::runWithoutTenant(fn () => DB::table('tenants')->where('id', API_OTHER)->update(['is_demo' => true]));
    $real = $this->withHeaders(['X-Tenant-Id' => API_TENANT])->getJson('/api/v1/public/developer/sandbox');
    $this->assertMatchesOpenApi($real, 'get', '/public/developer/sandbox', 200);
    expect($real->json('data.current_host_is_sandbox'))->toBeFalse();
    expect($this->withHeaders(['X-Tenant-Id' => API_OTHER])->getJson('/api/v1/public/developer/sandbox')->json('data.current_host_is_sandbox'))->toBeTrue();
});

// ---------------------------------------------------------------- API-4

test('API-4 · suscribir con secreto visible una vez, eventos del catálogo y dirección HTTPS pública', function (): void {
    $r = apiCall($this->admin, 'POST', '/webhook-endpoints', ['name' => 'ERP', 'url' => 'https://erp.example.test/hooks', 'events' => ['employee.created', 'employee.terminated']]);
    $this->assertMatchesOpenApi($r, 'post', '/webhook-endpoints', 201);
    expect($r->json('data.secret'))->toStartWith('whsec_')
        ->and($r->json('data.secret_hint'))->toBe('••••'.substr((string) $r->json('data.secret'), -4))
        ->and($r->json('data.status'))->toBe('active');
    $id = (string) $r->json('data.id');
    $stored = TenancyScope::runAs(API_TENANT, fn () => DB::table('webhook_endpoints')->where('id', $id)->value('secret_enc'));
    expect($stored)->not->toContain((string) $r->json('data.secret'));
    $show = apiCall($this->admin, 'GET', "/webhook-endpoints/{$id}");
    $this->assertMatchesOpenApi($show, 'get', '/webhook-endpoints/{id}', 200);
    expect($show->json('data'))->not->toHaveKey('secret');

    foreach (['http://erp.example.test/h', 'https://localhost/h', 'https://10.0.0.5/h', 'https://192.168.1.10/h'] as $bad) {
        apiCall($this->admin, 'POST', '/webhook-endpoints', ['url' => $bad, 'events' => ['employee.created']])->assertStatus(422);
    }
    apiCall($this->admin, 'POST', '/webhook-endpoints', ['url' => 'https://erp.example.test/h', 'events' => ['employee.deleted']])
        ->assertStatus(422)->assertJsonPath('error.details.0.rule', 'webhook_event_unknown');

    // PATCH no cambia el estado (regla 3): solo nombre, dirección y eventos.
    $patch = apiCall($this->admin, 'PATCH', "/webhook-endpoints/{$id}", ['events' => ['leave.approved'], 'status' => 'paused']);
    $this->assertMatchesOpenApi($patch, 'patch', '/webhook-endpoints/{id}', 200);
    expect($patch->json('data.events'))->toBe(['leave.approved'])->and($patch->json('data.status'))->toBe('active');

    $rot = apiCall($this->admin, 'POST', "/webhook-endpoints/{$id}/rotate-secret");
    $this->assertMatchesOpenApi($rot, 'post', '/webhook-endpoints/{id}/rotate-secret', 200);
    expect($rot->json('data.secret'))->not->toBe($r->json('data.secret'));

    $events = apiCall($this->admin, 'GET', '/events');
    $this->assertMatchesOpenApi($events, 'get', '/events', 200);
    expect(collect($events->json('data'))->pluck('name')->all())->toBe(['employee.created', 'employee.updated', 'employee.terminated', 'leave.approved', 'payroll.closed', 'candidate.hired']);

    $del = apiCall($this->admin, 'DELETE', "/webhook-endpoints/{$id}");
    $this->assertMatchesOpenApi($del, 'delete', '/webhook-endpoints/{id}', 204);
    apiCall($this->admin, 'GET', "/webhook-endpoints/{$id}")->assertStatus(404);
});

test('API-4 · RN-API-04 · el evento sale del outbox firmado, con su identificador y sin datos sensibles; repetirlo no duplica', function (): void {
    $created = apiCall($this->admin, 'POST', '/webhook-endpoints', ['url' => 'https://erp.example.test/hooks', 'events' => ['employee.created']]);
    $secret = (string) $created->json('data.secret');
    apiCall($this->admin, 'POST', '/webhook-endpoints', ['url' => 'https://otro.example.test/hooks', 'events' => ['employee.terminated']])->assertStatus(201);

    $event = TenancyScope::runAs(API_TENANT, fn () => DB::transaction(fn () => app(OutboxService::class)->record(DomainEventTypes::EMPLOYEE_HIRED, 'employment', $this->org['employment'], [
        'employee_id' => $this->org['employment'], 'first_name' => 'Juan', 'last_name' => 'Prueba', 'hire_date' => '2026-12-14',
    ])));
    apiDispatch();

    expect($this->hooks->sent)->toHaveCount(1);
    $sent = $this->hooks->sent[0];
    expect($sent['url'])->toBe('https://erp.example.test/hooks')
        ->and($sent['headers']['X-Gestia-Event'])->toBe('employee.created')
        ->and($sent['headers']['X-Gestia-Event-Id'])->toBe($event->id)
        ->and(WebhookSignature::verify($secret, $sent['headers'][WebhookSignature::HEADER], $sent['body'], 300, now()->getTimestamp()))->toBeTrue()
        ->and(WebhookSignature::verify('whsec_otro', $sent['headers'][WebhookSignature::HEADER], $sent['body'], 300, now()->getTimestamp()))->toBeFalse();
    $body = json_decode($sent['body'], true);
    expect($body['id'])->toBe($event->id)
        ->and($body['data'])->toEqual(['employee_id' => $this->org['employment'], 'hire_date' => '2026-12-14'])
        ->and($body['resource'])->toBe('/employments/'.$this->org['employment'])
        ->and($sent['body'])->not->toContain('Juan');

    // El mismo evento entregado otra vez por el outbox no crea otra entrega (regla 9).
    TenancyScope::runAs(API_TENANT, fn () => app(WebhookDeliveries::class)->fanOut($event));
    expect(TenancyScope::runAs(API_TENANT, fn () => DB::table('webhook_deliveries')->where('outbox_event_id', $event->id)->count()))->toBe(1);

    $list = apiCall($this->admin, 'GET', '/webhook-deliveries');
    $this->assertMatchesOpenApi($list, 'get', '/webhook-deliveries', 200);
    expect($list->json('data.0.status'))->toBe('delivered')->and($list->json('data.0.event_id'))->toBe($event->id);
});

test('API-4 · RN-API-05 · una entrega fallida se reintenta con espera creciente; agotada, la suscripción queda con error y se avisa', function (): void {
    TenancyScope::runAs(API_TENANT, fn () => app(ParameterResolver::class)->set('webhooks.intentos_maximos', 3, 'organization', null, '2026-01-01', 'Prueba'));
    $ep = apiCall($this->admin, 'POST', '/webhook-endpoints', ['url' => 'https://caido.example.test/hooks', 'events' => ['employee.terminated']])->json('data');
    $this->hooks->respond(500, null, 503);
    // El reparto del outbox se prueba en el caso anterior; aquí se crea la entrega y se intenta como lo hace el suscriptor.
    TenancyScope::runAs(API_TENANT, function (): void {
        $event = DB::transaction(fn () => app(OutboxService::class)->record(DomainEventTypes::EMPLOYEE_TERMINATED, 'employment', $this->org['employment'], [
            'employee_id' => $this->org['employment'], 'termination_date' => '2026-12-31', 'reason' => 'Renuncia por motivos personales',
        ]));
        $deliveries = app(WebhookDeliveries::class);
        foreach ($deliveries->fanOut($event) as $id) {
            $deliveries->attempt($id);
        }
    });

    $d = TenancyScope::runAs(API_TENANT, fn () => DB::table('webhook_deliveries')->where('webhook_endpoint_id', $ep['id'])->first());
    expect($d->status)->toBe('failed')->and((int) $d->attempt)->toBe(1)->and((int) $d->response_status)->toBe(500)
        ->and(CarbonImmutable::parse((string) $d->next_attempt_at)->toDateTimeString())->toBe('2026-12-14 10:01:00')
        ->and((string) $d->payload)->not->toContain('Renuncia');

    // Antes de la espera no se reintenta.
    $this->travelTo(CarbonImmutable::parse('2026-12-14 10:00:30'));
    $this->artisan('webhooks:deliver')->assertSuccessful();
    expect($this->hooks->sent)->toHaveCount(1);

    $this->travelTo(CarbonImmutable::parse('2026-12-14 10:01:00'));
    $this->artisan('webhooks:deliver')->assertSuccessful();
    $d = TenancyScope::runAs(API_TENANT, fn () => DB::table('webhook_deliveries')->where('id', $d->id)->first());
    expect((int) $d->attempt)->toBe(2)->and(CarbonImmutable::parse((string) $d->next_attempt_at)->toDateTimeString())->toBe('2026-12-14 10:03:00');

    $this->travelTo(CarbonImmutable::parse('2026-12-14 10:03:00'));
    $this->artisan('webhooks:deliver')->assertSuccessful();
    $show = apiCall($this->admin, 'GET', "/webhook-deliveries/{$d->id}");
    $this->assertMatchesOpenApi($show, 'get', '/webhook-deliveries/{id}', 200);
    expect($show->json('data.status'))->toBe('exhausted')->and($show->json('data.attempts'))->toBe(3)->and($show->json('data.response_code'))->toBe(503);
    expect(apiCall($this->admin, 'GET', "/webhook-endpoints/{$ep['id']}")->json('data.status'))->toBe('failing');
    expect(TenancyScope::runAs(API_TENANT, fn () => DB::table('notifications')->where('category', 'webhook.failing')->where('recipient_user_id', $this->admin->id)->count()))->toBe(1)
        ->and(TenancyScope::runAs(API_TENANT, fn () => DB::table('outbox_events')->where('event_type', DomainEventTypes::WEBHOOK_DELIVERY_FAILED)->count()))->toBe(1);

    // El administrador reenvía la entrega desde el registro.
    $retry = apiCall($this->admin, 'POST', "/webhook-deliveries/{$d->id}/retry");
    $this->assertMatchesOpenApi($retry, 'post', '/webhook-deliveries/{id}/retry', 200);
    expect($retry->json('data.status'))->toBe('delivered')->and($retry->json('data.attempts'))->toBe(1);
    expect(collect($this->hooks->sent)->pluck('headers.X-Gestia-Event-Id')->unique()->count())->toBe(1);

    // Con error, los eventos nuevos no se envían hasta reanudar.
    $resume = apiCall($this->admin, 'POST', "/webhook-endpoints/{$ep['id']}/resume");
    $this->assertMatchesOpenApi($resume, 'post', '/webhook-endpoints/{id}/resume', 200);
    expect($resume->json('data.status'))->toBe('active')->and($resume->json('data.failure_count'))->toBe(0);
});

test('API-4 · pausar, reanudar y probar son acciones; una transición que no procede responde 409', function (): void {
    $id = (string) apiCall($this->admin, 'POST', '/webhook-endpoints', ['url' => 'https://erp.example.test/hooks', 'events' => ['payroll.closed']])->json('data.id');

    $resume = apiCall($this->admin, 'POST', "/webhook-endpoints/{$id}/resume");
    $this->assertMatchesOpenApi($resume, 'post', '/webhook-endpoints/{id}/resume', 409);
    expect($resume->json('error.code'))->toBe('invalid_transition');

    $pause = apiCall($this->admin, 'POST', "/webhook-endpoints/{$id}/pause");
    $this->assertMatchesOpenApi($pause, 'post', '/webhook-endpoints/{id}/pause', 200);
    expect($pause->json('data.status'))->toBe('paused');
    $this->assertMatchesOpenApi(apiCall($this->admin, 'POST', "/webhook-endpoints/{$id}/pause"), 'post', '/webhook-endpoints/{id}/pause', 409);

    // Pausada no recibe eventos.
    TenancyScope::runAs(API_TENANT, fn () => DB::transaction(fn () => app(OutboxService::class)->record(DomainEventTypes::PAYROLL_CLOSED, 'payroll_run', (string) Str::uuid(), [
        'payroll_run_id' => (string) Str::uuid(), 'closed_at' => now()->toIso8601String(), 'period_id' => (string) Str::uuid(),
    ])));
    apiDispatch();
    expect($this->hooks->sent)->toBe([]);

    $test = apiCall($this->admin, 'POST', "/webhook-endpoints/{$id}/test");
    $this->assertMatchesOpenApi($test, 'post', '/webhook-endpoints/{id}/test', 200);
    expect($test->json('data.last_test.event'))->toBe('webhook.test')->and($test->json('data.last_test.status'))->toBe('delivered')
        ->and($this->hooks->sent[0]['headers']['X-Gestia-Event'])->toBe('webhook.test');

    // La entrega pendiente no se reenvía a mano: 409.
    $pending = TenancyScope::runAs(API_TENANT, fn () => app(WebhookDeliveries::class)->enqueue($id, 'webhook.test', null, []));
    $this->assertMatchesOpenApi(apiCall($this->admin, 'POST', "/webhook-deliveries/{$pending}/retry"), 'post', '/webhook-deliveries/{id}/retry', 409);
});

test('API-4 · permisos y aislamiento de suscripciones y entregas', function (): void {
    $id = (string) apiCall($this->admin, 'POST', '/webhook-endpoints', ['url' => 'https://erp.example.test/hooks', 'events' => ['employee.created']])->json('data.id');
    $delivery = TenancyScope::runAs(API_TENANT, fn () => app(WebhookDeliveries::class)->enqueue($id, 'webhook.test', null, []));

    foreach ([['GET', '/webhook-endpoints', 'get', '/webhook-endpoints'], ['POST', "/webhook-endpoints/{$id}/pause", 'post', '/webhook-endpoints/{id}/pause'],
        ['GET', '/webhook-deliveries', 'get', '/webhook-deliveries'], ['POST', "/webhook-deliveries/{$delivery}/retry", 'post', '/webhook-deliveries/{id}/retry'],
        ['GET', '/events', 'get', '/events']] as [$m, $p, $om, $op]) {
        $this->assertMatchesOpenApi(apiCall($this->employee, $m, $p), $om, $op, 403);
    }
    $this->assertMatchesOpenApi(apiCall($this->outsider, 'GET', "/webhook-endpoints/{$id}"), 'get', '/webhook-endpoints/{id}', 404);
    $this->assertMatchesOpenApi(apiCall($this->outsider, 'POST', "/webhook-endpoints/{$id}/test"), 'post', '/webhook-endpoints/{id}/test', 404);
    $this->assertMatchesOpenApi(apiCall($this->outsider, 'GET', "/webhook-deliveries/{$delivery}"), 'get', '/webhook-deliveries/{id}', 404);
    $this->assertMatchesOpenApi(apiCall($this->outsider, 'POST', "/webhook-deliveries/{$delivery}/retry"), 'post', '/webhook-deliveries/{id}/retry', 404);
    expect(apiCall($this->outsider, 'GET', '/webhook-endpoints')->json('data'))->toBe([]);
});

// ---------------------------------------------------------------- API-5

test('API-5 · RN-API-07 · el servidor MCP solo expone consultas con los permisos del usuario y registra cada llamada', function (): void {
    $init = apiCall($this->admin, 'POST', '/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => ['protocolVersion' => '2025-03-26']]);
    $this->assertMatchesOpenApi($init, 'post', '/mcp', 200);
    expect($init->json('result.protocolVersion'))->toBe('2025-03-26')->and($init->json('result.serverInfo.name'))->toBe('gestiahr');

    $this->assertMatchesOpenApi(apiCall($this->admin, 'POST', '/mcp', ['jsonrpc' => '2.0', 'method' => 'notifications/initialized']), 'post', '/mcp', 202);

    $list = apiCall($this->admin, 'POST', '/mcp', ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list']);
    $names = collect($list->json('result.tools'))->pluck('name');
    expect($names)->toContain('headcount')
        ->and(collect($list->json('result.tools'))->every(fn (array $t) => $t['annotations']['readOnlyHint'] === true))->toBeTrue();
    foreach (['hire', 'terminate', 'sanction', 'promote', 'change_salary', 'create', 'update', 'delete', 'approve'] as $forbidden) {
        expect($names->filter(fn (string $n) => str_contains($n, $forbidden))->all())->toBe([]);
    }

    $call = apiCall($this->admin, 'POST', '/mcp', ['jsonrpc' => '2.0', 'id' => 3, 'method' => 'tools/call', 'params' => ['name' => 'headcount', 'arguments' => ['period' => 'month']]]);
    $this->assertMatchesOpenApi($call, 'post', '/mcp', 200);
    expect($call->json('result.isError'))->toBeFalse()->and($call->json('result.structuredContent.allowed'))->toBeTrue()
        ->and($call->json('result.structuredContent.definition'))->not->toBe('');
    $log = TenancyScope::runAs(API_TENANT, fn () => DB::table('ai_interactions')->where('use_case', 'mcp')->where('user_id', $this->admin->id)->get());
    expect($log)->toHaveCount(1)->and($log[0]->actor_kind)->toBe('mcp_client')->and((bool) $log[0]->was_blocked)->toBeFalse();

    // Un lote JSON-RPC, un método inexistente y una herramienta desconocida.
    $batch = apiCall($this->admin, 'POST', '/mcp', [['jsonrpc' => '2.0', 'id' => 4, 'method' => 'ping'], ['jsonrpc' => '2.0', 'id' => 5, 'method' => 'resources/list']]);
    expect($batch->json('0.result'))->toBe([])->and($batch->json('1.error.code'))->toBe(-32601);
    expect(apiCall($this->admin, 'POST', '/mcp', ['jsonrpc' => '2.0', 'id' => 6, 'method' => 'tools/call', 'params' => ['name' => 'terminate_employee']])->json('error.code'))->toBe(-32602);
});

test('API-5 · el asistente autorizado consulta con el token del usuario, no sale del MCP y lo denegado queda en la bitácora', function (): void {
    $manager = IdentityFixtures::userWithPermissions(API_TENANT, ['ai.mcp.use', 'analytics.metrics.view']);
    $auth = apiCall($manager, 'POST', '/mcp/authorizations', ['client_name' => 'Asistente de escritorio', 'expires_in_days' => 400]);
    $this->assertMatchesOpenApi($auth, 'post', '/mcp/authorizations', 201);
    $token = (string) $auth->json('data.token');
    expect($auth->json('data.kind'))->toBe('mcp')->and($auth->json('data.mcp_url'))->toEndWith('/api/v1/mcp')
        ->and($auth->json('data.scopes'))->toBe(['ai.mcp.use', 'analytics.metrics.view'])
        ->and(CarbonImmutable::parse((string) $auth->json('data.expires_at'))->toDateString())->toBe('2027-03-14');

    $call = apiBearer($token, 'POST', '/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'headcount']]);
    expect($call->json('result.isError'))->toBeFalse();
    // Sin permiso de sueldos: la herramienta ni aparece y llamarla se deniega sin la cifra.
    $tools = collect(apiBearer($token, 'POST', '/mcp', ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list'])->json('result.tools'))->pluck('name');
    expect($tools)->not->toContain('average_salary');
    $salary = apiBearer($token, 'POST', '/mcp', ['jsonrpc' => '2.0', 'id' => 3, 'method' => 'tools/call', 'params' => ['name' => 'average_salary']]);
    expect($salary->json('result.isError'))->toBeTrue()->and($salary->json('result.structuredContent'))->not->toHaveKey('value');
    $rows = TenancyScope::runAs(API_TENANT, fn () => DB::table('ai_interactions')->where('use_case', 'mcp')->where('user_id', $manager->id)->orderBy('occurred_at')->get());
    expect($rows)->toHaveCount(2)->and($rows->pluck('api_token_id')->unique()->all())->toBe([$auth->json('data.id')])
        ->and($rows->pluck('block_reason')->filter()->values()->all())->toBe(['missing_permission']);

    // El token MCP no sirve fuera del servidor MCP.
    apiBearer($token, 'GET', '/mcp/authorizations')->assertStatus(401);

    $mine = apiCall($manager, 'GET', '/mcp/authorizations');
    $this->assertMatchesOpenApi($mine, 'get', '/mcp/authorizations', 200);
    expect($mine->json('data.0.id'))->toBe($auth->json('data.id'));
    // Otro usuario no puede revocar la conexión ajena.
    apiCall($this->admin, 'POST', '/mcp/authorizations/'.$auth->json('data.id').'/revoke')->assertStatus(404);
    $rev = apiCall($manager, 'POST', '/mcp/authorizations/'.$auth->json('data.id').'/revoke');
    $this->assertMatchesOpenApi($rev, 'post', '/mcp/authorizations/{id}/revoke', 200);
    $this->assertMatchesOpenApi(apiCall($manager, 'POST', '/mcp/authorizations/'.$auth->json('data.id').'/revoke'), 'post', '/mcp/authorizations/{id}/revoke', 409);
    apiBearer($token, 'POST', '/mcp', ['jsonrpc' => '2.0', 'id' => 9, 'method' => 'ping'])->assertStatus(401);
});

test('API-5 · sin ai.mcp.use no hay servidor MCP ni autorizaciones; el aislamiento alcanza a las conexiones', function (): void {
    $this->assertMatchesOpenApi(apiCall($this->employee, 'POST', '/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping']), 'post', '/mcp', 403);
    $this->assertMatchesOpenApi(apiCall($this->employee, 'POST', '/mcp/authorizations', ['client_name' => 'x']), 'post', '/mcp/authorizations', 403);
    $this->assertMatchesOpenApi(apiCall($this->admin, 'POST', '/mcp/authorizations', []), 'post', '/mcp/authorizations', 422);
    $id = (string) apiCall($this->admin, 'POST', '/mcp/authorizations', ['client_name' => 'x'])->json('data.id');
    $this->assertMatchesOpenApi(apiCall($this->outsider, 'POST', "/mcp/authorizations/{$id}/revoke"), 'post', '/mcp/authorizations/{id}/revoke', 404);
    expect(ApiTokenService::TOKEN_PREFIX)->toBe('ghr_');
});
