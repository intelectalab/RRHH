<?php

/**
 * WLB-1 a WLB-4 · Marca blanca: marca aplicada sin desplegar con validación de contraste, dominio propio verificado por
 * DNS que redirige los anteriores, correos con la marca y el remitente propio, y niveles por funcionalidades del plan.
 */

use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Identity\Infrastructure\Models\UserIdentity;
use App\Modules\Notifications\Application\Email\EmailSenderSettings;
use App\Shared\Integrations\Fake\FakeDnsAdapter;
use App\Shared\Integrations\Fake\FakeEmailAdapter;
use App\Shared\Integrations\IntegrationManager;
use App\Shared\Notifications\Notifier;
use App\Shared\Outbox\Models\OutboxEvent;
use App\Shared\Outbox\OutboxService;
use App\Shared\Tenancy\Resolution\TenantDirectory;
use App\Shared\Tenancy\TenancyScope;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\AttendanceFixtures as F;
use Tests\Support\IdentityFixtures;

uses(DatabaseTransactions::class);

const WLB_TENANT = 'aaaaaaaa-0071-4000-8000-0000000000c1';
const WLB_OTHER = 'bbbbbbbb-0071-4000-8000-0000000000c2';

beforeEach(function (): void {
    if (DB::getDriverName() !== 'pgsql') {
        test()->markTestSkipped('Requiere PostgreSQL.');
    }
    $this->travelTo(CarbonImmutable::parse('2026-12-11 10:00:00'));
    $this->freezeSecond();
    Storage::fake('s3');
    TenancyScope::clear();
    F::tenant(WLB_TENANT, 'wlb-org');
    F::tenant(WLB_OTHER, 'wlb-otra');
    TenancyScope::runWithoutTenant(fn () => DB::table('tenant_domains')->insertOrIgnore(['tenant_id' => WLB_TENANT, 'domain' => 'wlb-org.gestiahr.test', 'kind' => 'subdomain', 'is_primary' => true]));
    $this->org = F::organization(WLB_TENANT);
    $this->admin = F::user(WLB_TENANT, 'admin_empresa');
    $this->employee = F::user(WLB_TENANT, 'empleado', $this->org['person']);
    $this->outsider = F::user(WLB_OTHER, 'admin_empresa');
    $this->dns = new FakeDnsAdapter;
    app(IntegrationManager::class)->setDnsAdapter($this->dns);
    $this->email = new FakeEmailAdapter;
    app(IntegrationManager::class)->setEmailAdapter($this->email);
});

afterEach(function (): void {
    TenancyScope::clear();
});

/** @param  array<string, mixed>  $body */
function wlb($user, string $method, string $path, array $body = []): TestResponse
{
    return F::call($user, (string) $user->tenant_id, $method, $path, $body);
}

/**
 * Suscripción de la organización a un plan con estas funcionalidades.
 *
 * @param  list<string>  $features
 */
function wlbPlan(array $features): void
{
    TenancyScope::runWithoutTenant(function () use ($features): void {
        DB::table('subscriptions')->where('tenant_id', WLB_TENANT)->delete();
        $plan = (string) DB::table('plans')->insertGetId(['code' => 'plan-'.Str::random(6), 'name' => 'Plan de prueba', 'status' => 'active']);
        foreach ($features as $f) {
            DB::table('plan_features')->insert(['plan_id' => $plan, 'feature_code' => $f]);
        }
        DB::table('subscriptions')->insert(['tenant_id' => WLB_TENANT, 'plan_id' => $plan, 'status' => 'active', 'starts_on' => '2026-01-01']);
    });
}

function wlbDispatch(): void
{
    $outbox = app(OutboxService::class);
    $events = TenancyScope::runAs(WLB_TENANT, fn () => OutboxEvent::query()->orderBy('occurred_at')->get());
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

it('WLB-1 · la marca se aplica sin desplegar y el color se valida por contraste', function (): void {
    $empty = wlb($this->admin, 'GET', '/branding');
    $this->assertMatchesOpenApi($empty, 'get', '/branding', 200);
    expect($empty->json('data.effective.branded'))->toBeFalse()->and($empty->json('data.contrast.minimum'))->toEqual(4.5);

    // Amarillo sobre texto blanco no alcanza el contraste mínimo: se rechaza con explicación y un color que sí cumple.
    $low = wlb($this->admin, 'PUT', '/branding', ['product_name' => 'Andina People', 'primary_color' => '#FFD60A']);
    $this->assertMatchesOpenApi($low, 'put', '/branding', 422);
    expect($low->json('error.code'))->toBe('insufficient_contrast');
    $this->assertMatchesOpenApi(wlb($this->admin, 'PUT', '/branding', ['primary_color' => 'azul']), 'put', '/branding', 422);

    $saved = wlb($this->admin, 'PUT', '/branding', ['product_name' => 'Andina People', 'primary_color' => '#1d4ed8', 'accent_color' => '#F59E0B',
        'login_message' => 'Bienvenido a Andina', 'email_footer' => 'Andina S.A.C. · Lima']);
    $this->assertMatchesOpenApi($saved, 'put', '/branding', 200);
    expect($saved->json('data.primary_color'))->toBe('#1D4ED8')->and($saved->json('data.contrast.ok'))->toBeTrue()
        ->and($saved->json('data.effective.branded'))->toBeTrue()->and($saved->json('data.effective.theme_tokens.primary_dark'))->toBeString();

    $png = UploadedFile::fake()->image('logo.png', 120, 40);
    $logo = $this->actingAs($this->admin, 'ayni')->withHeaders(['X-Tenant-Id' => WLB_TENANT, 'Idempotency-Key' => (string) Str::uuid(), 'Accept' => 'application/json'])
        ->post('/api/v1/branding/assets', ['kind' => 'logo', 'file' => $png]);
    $this->assertMatchesOpenApi($logo, 'post', '/branding/assets', 200);
    expect($logo->json('data.has_logo'))->toBeTrue();
    $badKind = $this->actingAs($this->admin, 'ayni')->withHeaders(['X-Tenant-Id' => WLB_TENANT, 'Idempotency-Key' => (string) Str::uuid(), 'Accept' => 'application/json'])
        ->post('/api/v1/branding/assets', ['kind' => 'banner', 'file' => UploadedFile::fake()->image('b.png')]);
    $this->assertMatchesOpenApi($badKind, 'post', '/branding/assets', 422);

    // La pantalla de inicio la lee del host, sin sesión ni despliegue.
    $public = F::call(null, WLB_TENANT, 'GET', '/public/branding');
    $this->assertMatchesOpenApi($public, 'get', '/public/branding', 200);
    expect($public->json('data.product_name'))->toBe('Andina People')->and($public->json('data.primary_color'))->toBe('#1D4ED8')
        ->and($public->json('data.logo_url'))->toBe('/api/v1/public/branding/logo?kind=logo');
    F::call(null, WLB_TENANT, 'GET', '/public/branding/logo?kind=logo')->assertOk()->assertHeader('Content-Type', 'image/png');
    $this->assertMatchesOpenApi(F::call(null, WLB_TENANT, 'GET', '/public/branding/logo?kind=favicon'), 'get', '/public/branding/logo', 404);
    TenancyScope::runAs(WLB_TENANT, fn () => expect(OutboxEvent::query()->where('event_type', 'branding.updated.v1')->count())->toBe(1));
});

it('WLB-2 · el dominio se activa tras verificar la propiedad y el anterior sigue funcionando y redirige', function (): void {
    $bad = wlb($this->admin, 'POST', '/branding/domains', ['domain' => 'no es dominio']);
    $this->assertMatchesOpenApi($bad, 'post', '/branding/domains', 422);
    $added = wlb($this->admin, 'POST', '/branding/domains', ['domain' => 'RRHH.Andina.pe']);
    $this->assertMatchesOpenApi($added, 'post', '/branding/domains', 201);
    $id = (string) $added->json('data.id');
    expect($added->json('data.domain'))->toBe('rrhh.andina.pe')->and($added->json('data.verified'))->toBeFalse()
        ->and($added->json('data.verification.name'))->toBe('_gestiahr-verification.rrhh.andina.pe');
    $this->assertMatchesOpenApi(wlb($this->admin, 'POST', '/branding/domains', ['domain' => 'rrhh.andina.pe']), 'post', '/branding/domains', 409);

    // Sin verificar no resuelve la organización ni puede ser principal.
    expect(app(TenantDirectory::class)->findByVerifiedDomain('rrhh.andina.pe'))->toBeNull();
    $this->assertMatchesOpenApi(wlb($this->admin, 'POST', '/branding/domains/'.$id.'/make-primary'), 'post', '/branding/domains/{id}/make-primary', 409);
    $failed = wlb($this->admin, 'POST', '/branding/domains/'.$id.'/verify');
    $this->assertMatchesOpenApi($failed, 'post', '/branding/domains/{id}/verify', 422);
    expect($failed->json('error.code'))->toBe('verification_failed');

    $this->dns->publish('_gestiahr-verification.rrhh.andina.pe', (string) $added->json('data.verification.value'));
    $verified = wlb($this->admin, 'POST', '/branding/domains/'.$id.'/verify');
    $this->assertMatchesOpenApi($verified, 'post', '/branding/domains/{id}/verify', 200);
    expect($verified->json('data.verified'))->toBeTrue()->and($verified->json('data.active'))->toBeTrue();
    expect(app(TenantDirectory::class)->findByVerifiedDomain('rrhh.andina.pe'))->not->toBeNull();
    $this->assertMatchesOpenApi(wlb($this->admin, 'POST', '/branding/domains/'.$id.'/verify'), 'post', '/branding/domains/{id}/verify', 409);

    $primary = wlb($this->admin, 'POST', '/branding/domains/'.$id.'/make-primary');
    $this->assertMatchesOpenApi($primary, 'post', '/branding/domains/{id}/make-primary', 200);
    $list = wlb($this->admin, 'GET', '/branding/domains');
    $this->assertMatchesOpenApi($list, 'get', '/branding/domains', 200);
    expect(collect($list->json('data'))->firstWhere('is_primary', true)['domain'])->toBe('rrhh.andina.pe');

    // El subdominio anterior sigue resolviendo y la marca pública indica redirigir al principal.
    $old = test()->withHeaders(['X-Tenant-Id' => WLB_TENANT])->getJson('http://wlb-org.gestiahr.test/api/v1/public/branding');
    expect($old->json('data.canonical_host'))->toBe('rrhh.andina.pe')->and($old->json('data.redirect'))->toBeTrue();
    $this->assertMatchesOpenApi(wlb($this->admin, 'DELETE', '/branding/domains/'.$id), 'delete', '/branding/domains/{id}', 409);
    TenancyScope::runAs(WLB_TENANT, fn () => expect(OutboxEvent::query()->where('event_type', 'domain.verified.v1')->count())->toBe(1));

    // Otra organización no ve ni toca el dominio.
    expect(collect(wlb($this->outsider, 'GET', '/branding/domains')->json('data'))->pluck('id')->all())->not->toContain($id);
    $this->assertMatchesOpenApi(wlb($this->outsider, 'POST', '/branding/domains/'.$id.'/verify'), 'post', '/branding/domains/{id}/verify', 404);

    // Un segundo dominio, que no es principal, se puede quitar.
    $second = wlb($this->admin, 'POST', '/branding/domains', ['domain' => 'portal.andina.pe'])->json('data.id');
    $removed = wlb($this->admin, 'DELETE', '/branding/domains/'.$second);
    $this->assertMatchesOpenApi($removed, 'delete', '/branding/domains/{id}', 200);
});

it('WLB-3 · los correos salen con la marca y desde el dominio del cliente cuando está verificado', function (): void {
    $worker = TenancyScope::runAs(WLB_TENANT, function (): User {
        $u = F::user(WLB_TENANT, 'empleado');
        $u->identities()->create(UserIdentity::attributesFor('email', 'juan@andina.pe') + ['is_primary' => true]);

        return $u;
    });
    $notify = fn () => TenancyScope::runAs(WLB_TENANT, fn () => app(Notifier::class)->notify('task.assigned', [$worker->id],
        ['title' => 'Revisar contrato', 'due_on' => '2026-12-20', 'task_id' => (string) Str::uuid()]));

    // Sin marca publicada, el correo sale con la plantilla de la plataforma.
    $notify();
    wlbDispatch();
    expect(collect($this->email->getSent())->last()['body'])->not->toContain('<!doctype html>');

    wlb($this->admin, 'PUT', '/branding', ['product_name' => 'Andina People', 'primary_color' => '#1D4ED8', 'email_footer' => 'Andina S.A.C.'])->assertOk();
    TenancyScope::runAs(WLB_TENANT, fn () => app(EmailSenderSettings::class)->configure('own', 'rrhh@andina.pe'));
    wlbDispatch();
    $notify();
    wlbDispatch();
    $sent = collect($this->email->getSent())->last();
    expect($sent['from'])->toBe('rrhh@andina.pe')->and($sent['body'])->toContain('Andina People')->and($sent['body'])->toContain('#1D4ED8')
        ->and($sent['body'])->toContain('Andina S.A.C.')->and($sent['body'])->toContain('Revisar contrato');

    // WLB-4 · Con un plan sin remitente propio, el remitente queda guardado y el correo sale con el de la plataforma.
    wlbPlan(['white_label.colors']);
    $notify();
    wlbDispatch();
    expect(collect($this->email->getSent())->last()['from'])->toBeNull();
});

it('WLB-4 · sin el nivel contratado no se ven las opciones y al bajar de plan la personalización se desactiva sin perder la configuración', function (): void {
    wlb($this->admin, 'PUT', '/branding', ['product_name' => 'Andina People', 'primary_color' => '#1D4ED8'])->assertOk();

    // Plan sin colores ni dominio: logo y nombre siguen permitidos (RN-WLB-01); lo demás se rechaza en el servidor.
    wlbPlan([]);
    $show = wlb($this->admin, 'GET', '/branding');
    expect($show->json('data.features'))->toBe(['white_label.colors' => false, 'white_label.domain' => false, 'white_label.email' => false, 'white_label.remove_product_brand' => false])
        ->and($show->json('data.primary_color'))->toBe('#1D4ED8')->and($show->json('data.effective.primary_color'))->toBeNull()
        ->and($show->json('data.effective.product_name'))->toBe('Andina People');
    $denied = wlb($this->admin, 'PUT', '/branding', ['primary_color' => '#0F766E']);
    $this->assertMatchesOpenApi($denied, 'put', '/branding', 403);
    expect($denied->json('error.code'))->toBe('plan_feature_required');
    $this->assertMatchesOpenApi(wlb($this->admin, 'PUT', '/branding', ['hide_product_brand' => true]), 'put', '/branding', 403);
    $this->assertMatchesOpenApi(wlb($this->admin, 'PUT', '/branding', ['product_name' => 'Andina Personas']), 'put', '/branding', 200);
    $this->assertMatchesOpenApi(wlb($this->admin, 'POST', '/branding/domains', ['domain' => 'rrhh.andina.pe']), 'post', '/branding/domains', 403);
    expect(F::call(null, WLB_TENANT, 'GET', '/public/branding')->json('data.primary_color'))->toBeNull();

    // Al volver al plan con colores, la configuración guardada se aplica de nuevo.
    wlbPlan(['white_label.colors', 'white_label.remove_product_brand']);
    expect(F::call(null, WLB_TENANT, 'GET', '/public/branding')->json('data.primary_color'))->toBe('#1D4ED8');
    $hide = wlb($this->admin, 'PUT', '/branding', ['hide_product_brand' => true]);
    expect($hide->json('data.effective.hide_product_brand'))->toBeTrue();
});

it('WLB · permisos, aislamiento y módulo apagado', function (): void {
    $this->assertMatchesOpenApi(wlb($this->employee, 'GET', '/branding'), 'get', '/branding', 403);
    $this->assertMatchesOpenApi(wlb($this->employee, 'PUT', '/branding', ['product_name' => 'X']), 'put', '/branding', 403);
    wlb($this->admin, 'PUT', '/branding', ['product_name' => 'Andina People'])->assertOk();
    expect(wlb($this->outsider, 'GET', '/branding')->json('data.product_name'))->toBeNull()
        ->and(F::call(null, WLB_OTHER, 'GET', '/public/branding')->json('data.branded'))->toBeFalse();

    IdentityFixtures::disableModule(WLB_TENANT, 'white_label');
    $off = wlb($this->admin, 'GET', '/branding');
    $this->assertMatchesOpenApi($off, 'get', '/branding', 403);
    expect($off->json('error.code'))->toBe('module_not_enabled');
    expect(F::call(null, WLB_TENANT, 'GET', '/public/branding')->json('data.branded'))->toBeFalse();
});
