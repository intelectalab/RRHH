<?php

/**
 * INT-1 · Catálogo e integraciones instaladas: credenciales cifradas que no vuelven, prueba, activación sin desplegar,
 *         sincronización con resultado y errores, pausa por fallos seguidos (RN-INT-06) y salud.
 * INT-2 · Sincronización contable: plan de cuentas y centros de costo.
 * INT-4 · Relojes biométricos conectados desde la configuración: trabajadores al reloj y marcas sin duplicar.
 * INT-5 · SSO por SAML u OIDC: descubrimiento, ingreso, aprovisionamiento por grupo, dominio obligado y baja.
 * INT-6 · Calendario: entrevistas en el calendario de quien lo conectó y bloqueo por ausencia aprobada.
 * INT-7 · Evaluaciones externas en la ficha del candidato y cursos externos que completan la inscripción.
 */

use App\Modules\Identity\Infrastructure\Models\Role;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Integrations\Infrastructure\Subscribers\SyncAbsenceCalendarBlocks;
use App\Modules\Learning\Application\Enrollments;
use App\Modules\Recruiting\Infrastructure\Models\Candidate;
use App\Shared\Integrations\Fake\FakeConnectorAdapter;
use App\Shared\Integrations\Fake\FakeSsoAdapter;
use App\Shared\Integrations\IntegrationManager;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\Models\OutboxEvent;
use App\Shared\Outbox\OutboxService;
use App\Shared\Tenancy\TenancyScope;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\AttendanceFixtures as F;

uses(DatabaseTransactions::class);

const INT_TENANT = 'aaaaaaaa-0033-4000-8000-0000000000b1';
const INT_OTHER = 'bbbbbbbb-0033-4000-8000-0000000000b2';

beforeEach(function (): void {
    if (DB::getDriverName() !== 'pgsql') {
        test()->markTestSkipped('Requiere PostgreSQL.');
    }
    $this->travelTo(CarbonImmutable::parse('2026-12-14 10:00:00'));
    TenancyScope::clear();
    Storage::fake('s3');
    F::tenant(INT_TENANT, 'int-org');
    F::tenant(INT_OTHER, 'int-otra');
    $this->org = F::organization(INT_TENANT);
    $this->admin = F::user(INT_TENANT, 'admin_empresa');
    $this->payroll = F::user(INT_TENANT, 'payroll');
    $this->recruiter = F::user(INT_TENANT, 'recruiter');
    $this->employee = F::user(INT_TENANT, 'empleado', $this->org['person']);
    $this->outsider = F::user(INT_OTHER, 'admin_empresa');
    $this->fake = new FakeConnectorAdapter;
    app(IntegrationManager::class)->setConnectorAdapter($this->fake);
    $this->sso = new FakeSsoAdapter;
    app(IntegrationManager::class)->setSsoAdapter($this->sso);
});

afterEach(fn () => TenancyScope::clear());

/** @param  array<string, mixed>  $body */
function intCall(?User $user, string $method, string $path, array $body = [], string $tenant = INT_TENANT): TestResponse
{
    return F::call($user, $user === null ? $tenant : (string) $user->tenant_id, $method, $path, $body);
}

/** Entrega los eventos pendientes de la bandeja de salida a sus suscriptores (una vez por consumidor). */
function intDispatch(string $tenant = INT_TENANT): void
{
    $outbox = app(OutboxService::class);
    $events = TenancyScope::runAs($tenant, fn () => OutboxEvent::query()->orderBy('occurred_at')->get());
    foreach ($events as $event) {
        foreach ($outbox->getSubscribersFor($event->event_type) as $subscriber) {
            try {
                $outbox->getTracker()->executeIdempotently($event->tenant_id, $subscriber->consumerName(), $event->id, fn () => $subscriber->handle($event));
            } catch (Throwable) {
                // Queda para el reintento del outbox.
            }
        }
    }
}

/**
 * @param  array<string, mixed>  $config
 * @param  array<string, string>  $credentials
 */
function intInstall(User $admin, string $connector, array $config, array $credentials, bool $activate = true): string
{
    $id = (string) intCall($admin, 'POST', '/integrations', ['connector_code' => $connector, 'name' => 'Conexión '.$connector, 'config' => $config, 'credentials' => $credentials])
        ->assertCreated()->json('data.id');
    if ($activate) {
        intCall($admin, 'POST', "/integrations/{$id}/activate")->assertOk();
    }

    return $id;
}

it('INT-1 · el catálogo se instala sin desplegar, las credenciales se cifran y nunca vuelven, y los estados cambian por acciones', function (): void {
    $catalog = intCall($this->admin, 'GET', '/integration-connectors');
    $this->assertMatchesOpenApi($catalog, 'get', '/integration-connectors', 200);
    $zk = collect($catalog->json('data'))->firstWhere('code', 'zkteco');
    expect($zk['category'])->toBe('biometric')->and($zk['has_fake_adapter'])->toBeTrue()->and($zk['writes'])->not->toBeEmpty()
        ->and(collect($zk['fields'])->firstWhere('key', 'comm_key')['secret'])->toBeTrue();
    expect(collect($catalog->json('data'))->pluck('has_fake_adapter')->unique()->all())->toBe([true]);

    $this->assertMatchesOpenApi(intCall($this->employee, 'GET', '/integrations'), 'get', '/integrations', 403);
    $this->assertMatchesOpenApi(intCall($this->payroll, 'POST', '/integrations', ['connector_code' => 'zkteco', 'name' => 'x']), 'post', '/integrations', 403);
    $this->assertMatchesOpenApi(intCall($this->admin, 'POST', '/integrations', ['connector_code' => 'no-existe', 'name' => 'x']), 'post', '/integrations', 422);
    $this->assertMatchesOpenApi(intCall($this->admin, 'POST', '/integrations', ['connector_code' => 'zkteco', 'name' => 'x', 'credentials' => ['otra' => 'y']]), 'post', '/integrations', 422);

    $created = intCall($this->admin, 'POST', '/integrations', ['connector_code' => 'zkteco', 'name' => 'Relojes Lima', 'config' => ['port' => '4370'], 'credentials' => ['comm_key' => 's3cr3t-777']]);
    $this->assertMatchesOpenApi($created, 'post', '/integrations', 201);
    $id = (string) $created->json('data.id');
    expect($created->json('data.status'))->toBe('draft')->and($created->json('data.credential_keys'))->toBe(['comm_key'])
        ->and($created->json('data'))->not->toHaveKey('credentials')->and((string) $created->getContent())->not->toContain('s3cr3t-777');
    TenancyScope::runAs(INT_TENANT, function () use ($id): void {
        expect((string) DB::table('integrations')->where('id', $id)->value('credentials_enc'))->not->toContain('s3cr3t-777')->toStartWith('fe1:');
        $audit = DB::table('audit_events')->where('entity_id', $id)->get()->map(fn ($r) => json_encode($r))->implode('|');
        expect($audit)->not->toContain('s3cr3t-777')->toContain('comm_key');
        expect(DB::table('outbox_events')->where('event_type', DomainEventTypes::INTEGRATION_INSTALLED)->where('aggregate_id', $id)->count())->toBe(1);
    });

    // Activar exige los campos obligatorios del conector.
    $missing = intCall($this->admin, 'POST', "/integrations/{$id}/activate");
    $this->assertMatchesOpenApi($missing, 'post', '/integrations/{id}/activate', 422);
    expect(collect($missing->json('error.details'))->pluck('field')->all())->toContain('config.host');
    $patched = intCall($this->admin, 'PATCH', "/integrations/{$id}", ['config' => ['host' => '10.0.0.5']]);
    $this->assertMatchesOpenApi($patched, 'patch', '/integrations/{id}', 200);
    expect($patched->json('data.credential_keys'))->toBe(['comm_key']);

    // Probar la conexión: credencial rechazada y luego aceptada.
    intCall($this->admin, 'PATCH', "/integrations/{$id}", ['credentials' => ['comm_key' => 'invalid']])->assertOk();
    expect(intCall($this->admin, 'POST', "/integrations/{$id}/test")->json('data.last_test_ok'))->toBeFalse();
    intCall($this->admin, 'PATCH', "/integrations/{$id}", ['credentials' => ['comm_key' => 's3cr3t-777']])->assertOk();
    $tested = intCall($this->admin, 'POST', "/integrations/{$id}/test");
    $this->assertMatchesOpenApi($tested, 'post', '/integrations/{id}/test', 200);
    expect($tested->json('data.last_test_ok'))->toBeTrue();

    // Sincronizar en borrador no procede; activada sí (sin desplegar).
    $this->assertMatchesOpenApi(intCall($this->admin, 'POST', "/integrations/{$id}/sync"), 'post', '/integrations/{id}/sync', 409);
    $active = intCall($this->admin, 'POST', "/integrations/{$id}/activate");
    $this->assertMatchesOpenApi($active, 'post', '/integrations/{id}/activate', 200);
    expect($active->json('data.status'))->toBe('active')->and($active->json('data.allowed_actions'))->toContain('sync', 'pause', 'disconnect');
    $this->assertMatchesOpenApi(intCall($this->admin, 'POST', "/integrations/{$id}/activate"), 'post', '/integrations/{id}/activate', 409);
    $this->assertMatchesOpenApi(intCall($this->admin, 'POST', "/integrations/{$id}/sync", ['resource' => 'nada']), 'post', '/integrations/{id}/sync', 422);
    $this->assertMatchesOpenApi(intCall($this->employee, 'POST', "/integrations/{$id}/sync"), 'post', '/integrations/{id}/sync', 403);

    $paused = intCall($this->admin, 'POST', "/integrations/{$id}/pause", ['reason' => 'mantenimiento']);
    $this->assertMatchesOpenApi($paused, 'post', '/integrations/{id}/pause', 200);
    expect($paused->json('data.health'))->toBe('down');
    $this->assertMatchesOpenApi(intCall($this->admin, 'POST', "/integrations/{$id}/pause"), 'post', '/integrations/{id}/pause', 409);
    intCall($this->admin, 'POST', "/integrations/{$id}/activate")->assertOk();

    // Aislamiento: otra organización no la ve.
    $this->assertMatchesOpenApi(intCall($this->outsider, 'GET', "/integrations/{$id}"), 'get', '/integrations/{id}', 404);
    $this->assertMatchesOpenApi(intCall($this->outsider, 'POST', "/integrations/{$id}/sync"), 'post', '/integrations/{id}/sync', 404);
    expect(intCall($this->outsider, 'GET', '/integrations')->json('data'))->toBe([]);

    $list = intCall($this->payroll, 'GET', '/integrations');
    $this->assertMatchesOpenApi($list, 'get', '/integrations', 200);
    expect($list->json('data.0.allowed_actions'))->not->toContain('disconnect');
    $this->assertMatchesOpenApi(intCall($this->admin, 'GET', '/integrations/health'), 'get', '/integrations/health', 200);

    $gone = intCall($this->admin, 'POST', "/integrations/{$id}/disconnect", ['reason' => 'cambio de proveedor']);
    $this->assertMatchesOpenApi($gone, 'post', '/integrations/{id}/disconnect', 200);
    TenancyScope::runAs(INT_TENANT, fn () => expect(DB::table('integrations')->where('id', $id)->value('credentials_enc'))->toBeNull());
    $this->assertMatchesOpenApi(intCall($this->admin, 'GET', "/integrations/{$id}"), 'get', '/integrations/{id}', 404);
});

it('INT-1 · cada sincronización deja resultado y errores; tras los fallos seguidos del parámetro se pausa y avisa', function (): void {
    TenancyScope::runAs(INT_TENANT, fn () => DB::table('tenant_settings')->insert(['tenant_id' => INT_TENANT, 'parameter_code' => 'integraciones.fallos_para_pausar', 'value' => json_encode(2)]));
    $id = intInstall($this->admin, 'odoo', ['base_url' => 'https://erp.example.test'], ['api_key' => 'k-123']);

    $this->fake->failNext(10);
    $sync = intCall($this->payroll, 'POST', "/integrations/{$id}/sync", ['resource' => 'accounts']);
    $this->assertMatchesOpenApi($sync, 'post', '/integrations/{id}/sync', 200);
    intDispatch();
    $first = intCall($this->admin, 'GET', "/integrations/{$id}")->assertOk();
    expect($first->json('data.status'))->toBe('error')->and($first->json('data.consecutive_failures'))->toBe(1)->and($first->json('data.health'))->toBe('down')
        ->and($first->json('data.last_error'))->toBeString();

    intCall($this->payroll, 'POST', "/integrations/{$id}/sync", ['resource' => 'accounts'])->assertOk();
    intDispatch();
    $second = intCall($this->admin, 'GET', "/integrations/{$id}")->assertOk();
    expect($second->json('data.status'))->toBe('paused')->and($second->json('data.paused_reason'))->toBe('consecutive_failures');
    $runs = intCall($this->admin, 'GET', "/integrations/{$id}/sync-runs");
    $this->assertMatchesOpenApi($runs, 'get', '/integrations/{id}/sync-runs', 200);
    expect(collect($runs->json('data'))->pluck('status')->all())->toBe(['failed', 'failed'])->and($runs->json('data.0.error'))->toBeString();
    TenancyScope::runAs(INT_TENANT, function () use ($id): void {
        expect(DB::table('notifications')->where('category', 'integration.paused')->where('recipient_user_id', $this->admin->id)->count())->toBe(1)
            ->and(DB::table('audit_events')->where('entity_id', $id)->where('action', 'integration.auto_paused')->count())->toBe(1);
    });
    // Pausada no sincroniza hasta reactivarla; al reactivar y sincronizar bien, vuelve a estar sana.
    $this->assertMatchesOpenApi(intCall($this->payroll, 'POST', "/integrations/{$id}/sync"), 'post', '/integrations/{id}/sync', 409);
    intCall($this->admin, 'POST', "/integrations/{$id}/activate")->assertOk();
    $this->fake->failNext(0);
    intCall($this->payroll, 'POST', "/integrations/{$id}/sync", ['resource' => 'accounts'])->assertOk();
    intDispatch();
    $ok = intCall($this->admin, 'GET', "/integrations/{$id}")->assertOk();
    expect($ok->json('data.health'))->toBe('ok')->and($ok->json('data.consecutive_failures'))->toBe(0)->and($ok->json('data.last_runs.0.status'))->toBe('succeeded');
});

it('INT-2 · la sincronización contable trae el plan de cuentas y relaciona centros de costo; uno desconocido queda como fallido', function (): void {
    TenancyScope::runAs(INT_TENANT, fn () => DB::table('cost_centers')->insert(['tenant_id' => INT_TENANT, 'legal_entity_id' => $this->org['entity'], 'code' => 'CC-ADM', 'name' => 'Administración', 'opened_on' => '2024-01-01']));
    $id = intInstall($this->admin, 'sap_business_one', ['base_url' => 'https://b1.example.test'], ['api_key' => 'k-1']);
    $this->fake->seed('cost_centers', [['code' => 'CC-ADM', 'external_id' => 'B1-10'], ['code' => 'CC-XYZ', 'external_id' => 'B1-99']]);
    intCall($this->payroll, 'POST', "/integrations/{$id}/sync")->assertOk();
    intDispatch();
    $run = intCall($this->admin, 'GET', "/integrations/{$id}/sync-runs")->json('data.0');
    expect($run['status'])->toBe('partial')->and($run['records_failed'])->toBe(1)
        ->and(collect($run['entries'])->pluck('key')->filter()->values()->all())->toBe(['CC-XYZ']);
    TenancyScope::runAs(INT_TENANT, function () use ($id): void {
        expect(DB::table('accounting_accounts')->whereIn('code', ['6211', '4111'])->count())->toBe(2)
            ->and(DB::table('integration_mappings')->where('integration_id', $id)->where('entity_type', 'cost_center')->value('external_id'))->toBe('B1-10');
    });
});

it('INT-4 · un reloj se conecta desde la configuración, recibe a los trabajadores y sus marcas entran con su origen sin duplicarse', function (): void {
    $id = intInstall($this->admin, 'zkteco', ['host' => '10.0.0.5'], ['comm_key' => '1234']);
    $device = intCall($this->admin, 'POST', '/punch-devices', ['code' => 'ZK-01', 'name' => 'Reloj ingreso', 'kind' => 'biometric_clock', 'site_id' => $this->org['site'],
        'serial_number' => 'ZK123', 'integration_id' => $id])->assertCreated();
    expect($device->json('data.integration_id'))->toBe($id)->and($device->json('data.integration_status'))->toBe('active');
    $deviceId = (string) $device->json('data.id');
    $this->assertMatchesOpenApi(intCall($this->admin, 'POST', '/punch-devices', ['code' => 'ZK-02', 'name' => 'x', 'kind' => 'biometric_clock',
        'integration_id' => (string) Str::uuid()]), 'post', '/punch-devices', 422);

    intCall($this->admin, 'POST', "/integrations/{$id}/sync", ['resource' => 'workers'])->assertOk();
    intDispatch();
    expect(collect($this->fake->pushed('device_users'))->pluck('device_user_id')->all())->toContain('JUAN', 'MARTA');
    TenancyScope::runAs(INT_TENANT, fn () => expect(DB::table('attendance_device_user_maps')->where('attendance_device_id', $deviceId)->where('device_user_id', 'JUAN')->value('employment_id'))->toBe($this->org['employment']));

    $this->fake->seed('punches', [['device_user_id' => 'JUAN', 'punched_at' => '2026-12-14T08:01:00', 'kind' => 'in'], ['device_user_id' => 'DESCONOCIDO', 'punched_at' => '2026-12-14T08:02:00']]);
    intCall($this->admin, 'POST', "/integrations/{$id}/sync", ['resource' => 'punches'])->assertOk();
    intDispatch();
    TenancyScope::runAs(INT_TENANT, function () use ($id, $deviceId): void {
        $punch = DB::table('attendance_punches')->where('attendance_device_id', $deviceId)->first();
        expect($punch->source_ref)->toBe('integration:'.$id)->and($punch->employment_id)->toBe($this->org['employment'])
            ->and(DB::table('attendance_unmatched_punches')->where('attendance_device_id', $deviceId)->count())->toBe(1);
        // El reloj reenvía las mismas marcas: no se duplican.
        DB::table('integration_mappings')->where('integration_id', $id)->where('entity_type', 'device_cursor')->delete();
    });
    intCall($this->admin, 'POST', "/integrations/{$id}/sync", ['resource' => 'punches'])->assertOk();
    intDispatch();
    TenancyScope::runAs(INT_TENANT, fn () => expect(DB::table('attendance_punches')->where('attendance_device_id', $deviceId)->count())->toBe(1));

    $devices = intCall($this->admin, 'GET', "/integrations/{$id}/devices");
    $this->assertMatchesOpenApi($devices, 'get', '/integrations/{id}/devices', 200);
    expect($devices->json('data.0.enrolled_workers'))->toBe(2)->and($devices->json('data.0.pending_unmatched'))->toBe(1)->and($devices->json('data.0.connection'))->toBe('ok');
    $this->assertMatchesOpenApi(intCall($this->outsider, 'GET', "/integrations/{$id}/devices"), 'get', '/integrations/{id}/devices', 404);
});

it('INT-5 · SSO por dominio: ingreso, aprovisionamiento con el rol del grupo, dominio obligado y baja desde el directorio', function (): void {
    $roleEmployee = (string) TenancyScope::runAs(INT_TENANT, fn () => Role::query()->where('system_role_code', 'empleado')->value('id'));
    $roleManager = (string) TenancyScope::runAs(INT_TENANT, fn () => Role::query()->where('system_role_code', 'manager')->value('id'));
    $this->assertMatchesOpenApi(intCall($this->employee, 'POST', '/sso-connections', ['name' => 'x', 'protocol' => 'oidc']), 'post', '/sso-connections', 403);
    $this->assertMatchesOpenApi(intCall($this->admin, 'POST', '/sso-connections', ['name' => 'x', 'protocol' => 'ldap']), 'post', '/sso-connections', 422);
    $created = intCall($this->admin, 'POST', '/sso-connections', ['name' => 'Entra ID', 'protocol' => 'oidc', 'issuer' => 'https://login.example.test', 'client_id' => 'gestia',
        'client_secret' => 'oidc-secret-9', 'domains' => ['Andina.PE'], 'enforced' => true, 'auto_provision' => true, 'default_role_id' => $roleEmployee,
        'group_role_map' => ['Jefaturas' => $roleManager]]);
    $this->assertMatchesOpenApi($created, 'post', '/sso-connections', 201);
    $sso = (string) $created->json('data.id');
    expect($created->json('data.domains'))->toBe(['andina.pe'])->and($created->json('data.has_client_secret'))->toBeTrue()
        ->and((string) $created->getContent())->not->toContain('oidc-secret-9');

    // En borrador no obliga: el correo entra (o falla) por clave; activada, la clave no sirve para ese dominio.
    $act = intCall($this->admin, 'POST', "/sso-connections/{$sso}/activate");
    $this->assertMatchesOpenApi($act, 'post', '/sso-connections/{id}/activate', 200);
    $this->assertMatchesOpenApi(intCall($this->admin, 'POST', "/sso-connections/{$sso}/activate"), 'post', '/sso-connections/{id}/activate', 409);
    $login = intCall(null, 'POST', '/auth/login', ['email' => 'ana@andina.pe', 'password' => 'cualquier-cosa']);
    expect($login->status())->toBe(422)->and($login->json('error.code'))->toBe('sso_required');
    // Otros dominios siguen con clave.
    expect(intCall(null, 'POST', '/auth/login', ['email' => 'ana@otra.pe', 'password' => 'cualquier-cosa'])->json('error.code'))->toBe('invalid_credentials');

    $disc = intCall(null, 'POST', '/auth/sso/discover', ['email' => 'ana@andina.pe']);
    $this->assertMatchesOpenApi($disc, 'post', '/auth/sso/discover', 200);
    expect($disc->json('data.sso'))->toBeTrue()->and($disc->json('data.enforced'))->toBeTrue()->and($disc->json('data.authorization_url'))->toContain('state=');
    expect(intCall(null, 'POST', '/auth/sso/discover', ['email' => 'ana@otra.pe'])->json('data.sso'))->toBeFalse();
    $this->assertMatchesOpenApi(intCall(null, 'POST', '/auth/sso/discover', ['email' => 'no-es-correo']), 'post', '/auth/sso/discover', 422);

    // Respuesta alterada o state ajeno: rechazada.
    $tampered = intCall(null, 'POST', "/auth/sso/{$sso}/callback", ['code' => 'x.y', 'state' => $disc->json('data.state')]);
    $this->assertMatchesOpenApi($tampered, 'post', '/auth/sso/{connection_id}/callback', 422);
    $disc = intCall(null, 'POST', '/auth/sso/discover', ['email' => 'ana@andina.pe']);
    $cb = intCall(null, 'POST', "/auth/sso/{$sso}/callback", ['code' => FakeSsoAdapter::code($sso, 'sub-ana', 'ana@andina.pe', 'Ana Quispe', ['Jefaturas']), 'state' => $disc->json('data.state')]);
    $this->assertMatchesOpenApi($cb, 'post', '/auth/sso/{connection_id}/callback', 200);
    $userId = (string) $cb->json('data.user.id');
    TenancyScope::runAs(INT_TENANT, function () use ($userId, $roleManager): void {
        expect(DB::table('user_roles')->where('user_id', $userId)->pluck('role_id')->all())->toBe([$roleManager])
            ->and(DB::table('users')->where('id', $userId)->value('status'))->toBe('active');
    });
    // El state es de un solo uso.
    expect(intCall(null, 'POST', "/auth/sso/{$sso}/callback", ['code' => FakeSsoAdapter::code($sso, 'sub-ana', 'ana@andina.pe'), 'state' => $disc->json('data.state')])->json('error.code'))->toBe('sso_invalid_response');

    // Sin aprovisionamiento, quien no tiene usuario no entra.
    intCall($this->admin, 'PATCH', "/sso-connections/{$sso}", ['auto_provision' => false])->assertOk();
    $disc = intCall(null, 'POST', '/auth/sso/discover', ['email' => 'luis@andina.pe']);
    expect(intCall(null, 'POST', "/auth/sso/{$sso}/callback", ['code' => FakeSsoAdapter::code($sso, 'sub-luis', 'luis@andina.pe'), 'state' => $disc->json('data.state')])->json('error.code'))->toBe('sso_user_not_found');

    // La baja en el proveedor desactiva al usuario; los roles se siguen administrando aquí.
    $this->sso->setDirectory([['subject' => 'sub-otro', 'email' => 'otro@andina.pe', 'active' => true]]);
    $sync = intCall($this->admin, 'POST', "/sso-connections/{$sso}/sync-directory");
    $this->assertMatchesOpenApi($sync, 'post', '/sso-connections/{id}/sync-directory', 200);
    expect($sync->json('meta.deactivated'))->toBe(1);
    TenancyScope::runAs(INT_TENANT, fn () => expect(User::query()->whereKey($userId)->firstOrFail()->canSignIn())->toBeFalse());

    $this->assertMatchesOpenApi(intCall($this->admin, 'GET', '/sso-connections'), 'get', '/sso-connections', 200);
    $this->assertMatchesOpenApi(intCall($this->admin, 'GET', "/sso-connections/{$sso}"), 'get', '/sso-connections/{id}', 200);
    $this->assertMatchesOpenApi(intCall($this->outsider, 'GET', "/sso-connections/{$sso}"), 'get', '/sso-connections/{id}', 404);
    $this->assertMatchesOpenApi(intCall($this->admin, 'POST', "/sso-connections/{$sso}/deactivate"), 'post', '/sso-connections/{id}/deactivate', 200);
    $this->assertMatchesOpenApi(intCall($this->admin, 'POST', "/sso-connections/{$sso}/sync-directory"), 'post', '/sso-connections/{id}/sync-directory', 409);
});

it('INT-6 · la entrevista llega al calendario de quien lo conectó y una ausencia aprobada lo bloquea', function (): void {
    $id = intInstall($this->admin, 'google_calendar', ['tenant_domain' => 'andina.pe', 'client_id' => 'cal-app'], ['client_secret' => 'cal-secret']);
    $interviewer = TenancyScope::runAs(INT_TENANT, function (): User {
        $u = User::factory()->withEmail('marta@andina.pe')->create(['person_id' => $this->org['bossPerson']]);
        $u->roleAssignments()->create(['role_id' => Role::query()->where('system_role_code', 'manager')->value('id')]);

        return $u;
    });

    $mine = intCall($interviewer, 'GET', '/me/calendar-links');
    $this->assertMatchesOpenApi($mine, 'get', '/me/calendar-links', 200);
    expect($mine->json('meta.available.0.id'))->toBe($id);
    $this->assertMatchesOpenApi(intCall($interviewer, 'POST', '/me/calendar-links', ['integration_id' => (string) Str::uuid()]), 'post', '/me/calendar-links', 422);
    $link = intCall($interviewer, 'POST', '/me/calendar-links', ['integration_id' => $id, 'block_absences' => true]);
    $this->assertMatchesOpenApi($link, 'post', '/me/calendar-links', 201);
    $linkId = (string) $link->json('data.id');

    // Entrevista (ENT-1) por el puerto de calendario: va al calendario de quien conectó el suyo; los demás reciben el .ics.
    TenancyScope::runAs(INT_TENANT, function (): void {
        $ref = app(IntegrationManager::class)->calendar()->upsertEvent('interview:demo:0', ['title' => 'Entrevista', 'starts_at' => '2026-12-15T15:00:00Z', 'ends_at' => '2026-12-15T16:00:00Z',
            'location' => null, 'meeting_url' => 'https://meet.example.test/x', 'attendees' => ['marta@andina.pe', 'externo@otra.pe']], null);
        expect($ref)->toStartWith('cal:');
    });
    expect(collect($this->fake->pushed('calendar_events'))->pluck('calendar')->all())->toBe(['marta@andina.pe']);

    // Ausencia aprobada de Marta: bloquea su calendario; reintentar el evento no duplica el bloqueo.
    $event = TenancyScope::runAs(INT_TENANT, fn () => DB::transaction(fn () => app(OutboxService::class)->record(DomainEventTypes::ABSENCE_APPROVED, 'absence_request', (string) Str::uuid(), [
        'absence_request_id' => (string) Str::uuid(), 'employment_id' => $this->org['bossEmployment'], 'absence_type_id' => (string) Str::uuid(),
        'starts_on' => '2026-12-20', 'ends_on' => '2026-12-22', 'affects_attendance' => true, 'status' => 'approved'])));
    app(SyncAbsenceCalendarBlocks::class)->handle($event);
    app(SyncAbsenceCalendarBlocks::class)->handle($event);
    $blocks = collect($this->fake->pushed('calendar_events'))->where('kind', 'out_of_office')->values();
    expect($blocks)->toHaveCount(1)->and($blocks[0]['starts_on'])->toBe('2026-12-20')->and($this->fake->effects())->toBe(2);

    $revoked = intCall($interviewer, 'POST', "/me/calendar-links/{$linkId}/revoke");
    $this->assertMatchesOpenApi($revoked, 'post', '/me/calendar-links/{id}/revoke', 200);
    $this->assertMatchesOpenApi(intCall($interviewer, 'POST', "/me/calendar-links/{$linkId}/revoke"), 'post', '/me/calendar-links/{id}/revoke', 409);
    $this->assertMatchesOpenApi(intCall($this->employee, 'POST', "/me/calendar-links/{$linkId}/revoke"), 'post', '/me/calendar-links/{id}/revoke', 404);
});

it('INT-7 · la evaluación externa llega a la ficha del candidato y un curso externo completado actualiza la inscripción', function (): void {
    $ats = intInstall($this->admin, 'evaluaciones_psicometricas', ['base_url' => 'https://tests.example.test'], ['api_key' => 'ats-key']);
    $candidate = (string) TenancyScope::runAs(INT_TENANT, fn () => Candidate::factory()->create()->id);

    $this->assertMatchesOpenApi(intCall($this->employee, 'POST', "/candidates/{$candidate}/external-assessments", ['integration_id' => $ats, 'kind' => 'psychometric']),
        'post', '/candidates/{id}/external-assessments', 403);
    $this->assertMatchesOpenApi(intCall($this->recruiter, 'POST', "/candidates/{$candidate}/external-assessments", ['integration_id' => $ats, 'kind' => 'criminal_record']),
        'post', '/candidates/{id}/external-assessments', 422);
    $this->fake->failNext(1);
    $req = intCall($this->recruiter, 'POST', "/candidates/{$candidate}/external-assessments", ['integration_id' => $ats, 'kind' => 'psychometric']);
    $this->assertMatchesOpenApi($req, 'post', '/candidates/{id}/external-assessments', 201);
    $check = (string) $req->json('data.id');
    // El proveedor falló en el primer intento: queda pedida (pendiente de integración) y el reintento la envía una sola vez.
    intDispatch();
    intDispatch();
    expect($this->fake->pushed('assessment_requests'))->toHaveCount(1);
    TenancyScope::runAs(INT_TENANT, fn () => expect(DB::table('background_checks')->where('id', $check)->value('status'))->toBe('in_progress'));

    intCall($this->admin, 'POST', "/integrations/{$ats}/sync")->assertOk();
    intDispatch();
    $file = intCall($this->recruiter, 'GET', "/candidates/{$candidate}/external-assessments");
    $this->assertMatchesOpenApi($file, 'get', '/candidates/{id}/external-assessments', 200);
    expect($file->json('data.0.status'))->toBe('completed')->and($file->json('data.0.result.score'))->toBe(78);
    TenancyScope::runAs(INT_TENANT, function () use ($check): void {
        expect(DB::table('data_access_logs')->where('entity_id', $check)->where('entity_type', 'ExternalAssessment')->count())->toBe(1)
            ->and((string) DB::table('background_checks')->where('id', $check)->value('result_summary_enc'))->not->toContain('compatible');
    });
    $this->assertMatchesOpenApi(intCall($this->payroll, 'GET', "/candidates/{$candidate}/external-assessments"), 'get', '/candidates/{id}/external-assessments', 403);
    $this->assertMatchesOpenApi(intCall($this->outsider, 'GET', "/candidates/{$candidate}/external-assessments"), 'get', '/candidates/{id}/external-assessments', 404);

    // Cursos externos: el catálogo llega como cursos publicados, la inscripción se envía y la finalización externa la completa.
    $lms = intInstall($this->admin, 'catalogo_cursos_externo', ['base_url' => 'https://lms.example.test'], ['api_key' => 'lms-key']);
    $this->fake->seed('course_catalog', [['external_id' => 'C-77', 'title' => 'Excel intermedio', 'duration_minutes' => 240]]);
    intCall($this->admin, 'POST', "/integrations/{$lms}/sync", ['resource' => 'course_catalog'])->assertOk();
    intDispatch();
    $enrollment = TenancyScope::runAs(INT_TENANT, function () use ($lms): string {
        $course = (string) DB::table('integration_mappings')->where('integration_id', $lms)->where('entity_type', 'course')->value('entity_id');
        expect(DB::table('courses')->where('id', $course)->value('modality'))->toBe('external');

        return (string) app(Enrollments::class)->enroll($course, $this->org['employment'], '2027-01-31', false, 'assigned', null);
    });
    intCall($this->admin, 'POST', "/integrations/{$lms}/sync", ['resource' => 'enrollments'])->assertOk();
    intDispatch();
    $external = (string) TenancyScope::runAs(INT_TENANT, fn () => DB::table('integration_mappings')->where('integration_id', $lms)->where('entity_type', 'enrollment')->where('entity_id', $enrollment)->value('external_id'));
    expect($external)->toStartWith('EXT-');
    $this->fake->complete($external, ['score' => 92]);
    intCall($this->admin, 'POST', "/integrations/{$lms}/sync", ['resource' => 'course_completions'])->assertOk();
    intDispatch();
    expect(intCall($this->admin, 'GET', "/integrations/{$lms}/sync-runs")->json('data.0'))->toMatchArray(['status' => 'succeeded']);
    TenancyScope::runAs(INT_TENANT, function () use ($enrollment): void {
        $e = DB::table('enrollments')->where('id', $enrollment)->first();
        expect($e->status)->toBe('completed')->and((float) $e->score)->toBe(92.0);
    });
});
