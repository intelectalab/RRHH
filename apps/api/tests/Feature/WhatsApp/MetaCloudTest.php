<?php

/**
 * WHA-1 · NOT-5 · WhatsApp por la API oficial de Meta, con las respuestas de Meta simuladas (Http::fake): credenciales
 * por organización, verificación del webhook, mensajes entrantes, entregas, plantillas y códigos.
 */

use App\Modules\Notifications\Infrastructure\Models\NotificationDelivery;
use App\Modules\Notifications\Infrastructure\Models\NotificationTemplate;
use App\Shared\Integrations\IntegrationManager;
use App\Shared\Integrations\WhatsApp\MetaCloudAdapter;
use App\Shared\Integrations\WhatsApp\MetaTemplate;
use App\Shared\Messaging\HubSignature;
use App\Shared\Messaging\MessageSender;
use App\Shared\Messaging\OutboundMessage;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\Models\OutboxEvent;
use App\Shared\Outbox\OutboxService;
use App\Shared\Tenancy\TenancyScope;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\AttendanceFixtures as F;

uses(DatabaseTransactions::class);

const META_TENANT = 'aaaaaaaa-0e35-4000-8000-00000000000a';
const META_OTHER = 'bbbbbbbb-0e35-4000-8000-00000000000b';
const META_TOKEN = 'token-de-verificacion-largo';

beforeEach(function (): void {
    if (DB::getDriverName() !== 'pgsql') {
        test()->markTestSkipped('Requiere PostgreSQL.');
    }
    config(['tenancy.app_url' => 'https://{slug}.gestiahr.test', 'integrations.meta.app_secret' => 'clave-de-la-app', 'integrations.meta.system_token' => '',
        'integrations.meta.graph_version' => 'v25.0']);
    TenancyScope::clear();
    F::tenant(META_TENANT, 'meta-org');
    F::tenant(META_OTHER, 'meta-otra');
    $this->admin = F::user(META_TENANT, 'admin_empresa');
    $this->employee = F::user(META_TENANT, 'empleado');
    metaCall($this->admin, 'PUT', '/channels/whatsapp/settings', ['enabled' => true, 'provider' => 'meta_cloud', 'business_number' => '+51999000222',
        'webhook_secret' => META_TOKEN, 'access_token' => 'EAAG-token', 'phone_number_id' => '1234567890', 'business_account_id' => '9876543210'])->assertOk();
});

afterEach(fn () => TenancyScope::clear());

/** @param array<string, mixed> $body */
function metaCall($user, string $method, string $path, array $body = []): TestResponse
{
    TenancyScope::clear();
    $headers = ['X-Tenant-ID' => META_TENANT] + ($method === 'POST' ? ['Idempotency-Key' => (string) Str::uuid()] : []);

    return test()->actingAs($user, 'ayni')->withHeaders($headers)->json($method, '/api/v1'.$path, $body);
}

/** Procesa el outbox como outbox:dispatch (consumo idempotente por evento). */
function metaDispatch(): void
{
    $outbox = app(OutboxService::class);
    $types = [DomainEventTypes::MESSAGE_SEND_REQUESTED, DomainEventTypes::MESSAGE_TEMPLATE_APPROVAL_REQUESTED, DomainEventTypes::WHATSAPP_REPLY_REQUESTED];
    $events = TenancyScope::runAs(META_TENANT, fn () => OutboxEvent::query()->whereIn('event_type', $types)->orderBy('occurred_at')->get());
    foreach ($events as $event) {
        foreach ($outbox->getSubscribersFor($event->event_type) as $subscriber) {
            $outbox->getTracker()->executeIdempotently($event->tenant_id, $subscriber->consumerName(), $event->id, fn () => $subscriber->handle($event));
        }
    }
}

/** @param array<string, mixed> $value */
function metaHook(array $value, string $field = 'messages', ?string $signature = null, string $tenant = META_TENANT): TestResponse
{
    $raw = (string) json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => '9876543210', 'changes' => [['field' => $field, 'value' => $value]]]]]);
    TenancyScope::clear();
    app('auth')->forgetGuards();

    return test()->call('POST', '/api/v1/channels/whatsapp/webhook', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
        'HTTP_X_TENANT_ID' => $tenant, 'HTTP_X_HUB_SIGNATURE_256' => $signature ?? HubSignature::sign($raw, 'clave-de-la-app')], $raw);
}

test('la configuración no muestra secretos y exige los identificadores de Meta', function (): void {
    $r = metaCall($this->admin, 'GET', '/channels/whatsapp/settings')->assertOk();
    expect($r->json('data.phone_number_id'))->toBe('1234567890')->and($r->json('data.access_token_set'))->toBeTrue()->and($r->json('data.platform_ready'))->toBeTrue()
        ->and($r->getContent())->not->toContain('EAAG-token')->not->toContain(META_TOKEN);

    TenancyScope::runAs(META_TENANT, fn () => DB::table('message_channels')->where('channel', 'whatsapp')->delete());
    metaCall($this->admin, 'PUT', '/channels/whatsapp/settings', ['enabled' => true, 'provider' => 'meta_cloud', 'business_number' => '+51999000222', 'webhook_secret' => META_TOKEN])
        ->assertStatus(422);
});

test('Meta verifica el webhook con el token de la organización y nadie más', function (): void {
    $url = '/api/v1/channels/whatsapp/webhook?hub.mode=subscribe&hub.challenge=11580&hub.verify_token=';
    TenancyScope::clear();
    $ok = $this->withHeaders(['X-Tenant-ID' => META_TENANT])->get($url.META_TOKEN);
    expect($ok->getStatusCode())->toBe(200)->and($ok->getContent())->toBe('11580');
    TenancyScope::clear();
    $this->withHeaders(['X-Tenant-ID' => META_TENANT])->get($url.'otro-token')->assertStatus(403);
    TenancyScope::clear();
    $this->withHeaders(['X-Tenant-ID' => META_OTHER])->get($url.META_TOKEN)->assertClientError();
});

test('conectar comprueba el número y apunta los mensajes al webhook de la organización; solo quien administra puede', function (): void {
    Http::fake(['graph.facebook.com/v25.0/1234567890*' => Http::response(['display_phone_number' => '+51 999 000 222', 'verified_name' => 'Meta Org', 'quality_rating' => 'GREEN']),
        'graph.facebook.com/v25.0/9876543210/subscribed_apps' => Http::response(['success' => true])]);

    metaCall($this->admin, 'POST', '/channels/whatsapp/connect')->assertOk()->assertJsonPath('data.verified_name', 'Meta Org');
    Http::assertSent(fn (Request $r): bool => str_ends_with($r->url(), '/subscribed_apps') && $r['override_callback_uri'] === 'https://meta-org.gestiahr.test/api/v1/channels/whatsapp/webhook'
        && $r['verify_token'] === META_TOKEN && $r->hasHeader('Authorization', 'Bearer EAAG-token'));
    metaCall($this->employee, 'POST', '/channels/whatsapp/connect')->assertStatus(403);
});

test('si Meta rechaza las credenciales se muestra el código, no el detalle', function (): void {
    Http::fake(['*' => Http::response(['error' => ['message' => 'Invalid OAuth access token EAAG-token', 'code' => 190]], 401)]);
    $r = metaCall($this->admin, 'POST', '/channels/whatsapp/connect')->assertStatus(422);
    expect($r->getContent())->toContain('190')->not->toContain('EAAG-token');
});

test('un mensaje de Meta abre la conversación y se responde por la misma vía; repetido no duplica', function (): void {
    Http::fake(['graph.facebook.com/v25.0/1234567890/messages' => Http::response(['messages' => [['id' => 'wamid.OUT1']]])]);
    $value = ['metadata' => ['display_phone_number' => '51999000222', 'phone_number_id' => '1234567890'],
        'messages' => [['from' => '51987654321', 'id' => 'wamid.IN1', 'timestamp' => '1', 'type' => 'text', 'text' => ['body' => 'hola']]]];

    metaHook($value)->assertOk()->assertJsonPath('data.processed', 1);
    metaHook($value)->assertOk()->assertJsonPath('data.duplicates', 1);
    metaDispatch();
    Http::assertSent(fn (Request $r): bool => $r['to'] === '51987654321' && $r['type'] === 'text' && $r['text']['body'] !== '');
    metaHook($value, signature: 'sha256=mala')->assertStatus(400);
    expect(TenancyScope::runAs(META_OTHER, fn () => DB::table('whatsapp_messages')->count()))->toBe(0);

    // El aviso de lectura no retrocede aunque llegue después el de entrega.
    TenancyScope::runAs(META_TENANT, fn () => DB::table('whatsapp_messages')->where('direction', 'outbound')->limit(1)->update(['provider_message_id' => 'wamid.OUT1', 'status' => 'sent']));
    metaHook(['statuses' => [['id' => 'wamid.OUT1', 'status' => 'read']]])->assertOk();
    metaHook(['statuses' => [['id' => 'wamid.OUT1', 'status' => 'delivered']]])->assertOk();
    expect(TenancyScope::runAs(META_TENANT, fn () => DB::table('whatsapp_messages')->where('provider_message_id', 'wamid.OUT1')->value('status')))->toBe('read');
});

test('la plantilla se aprueba por aviso de Meta y desde entonces los códigos salen por WhatsApp', function (): void {
    Http::fake(['graph.facebook.com/v25.0/9876543210/message_templates' => Http::response(['id' => '1', 'status' => 'PENDING']),
        'graph.facebook.com/v25.0/1234567890/messages' => Http::response(['messages' => [['id' => 'wamid.T1']]])]);
    $body = (string) trans('notifications.messages', [], 'es')['identity.login_code']['whatsapp'];
    $id = collect(metaCall($this->admin, 'GET', '/notification-templates?channel=whatsapp&locale=es')->assertOk()->json('data'))->firstWhere('key', 'identity.login_code')['id'];
    metaCall($this->admin, 'POST', "/notification-templates/{$id}/request-approval")->assertSuccessful();
    metaDispatch();
    Http::assertSent(fn (Request $r): bool => str_ends_with($r->url(), '/message_templates') && $r['category'] === 'AUTHENTICATION' && $r['components'][1]['buttons'][0]['otp_type'] === 'COPY_CODE');

    metaHook(['event' => 'APPROVED', 'message_template_name' => MetaTemplate::name('identity.login_code', $body), 'message_template_language' => 'es', 'reason' => 'NONE'], 'message_template_status_update')->assertOk();
    TenancyScope::runAs(META_TENANT, function () use ($id): void {
        expect(NotificationTemplate::query()->findOrFail($id)->approval_status)->toBe('approved');
        app(MessageSender::class)->send('whatsapp', '+51987654321', 'identity.login_code', ['code' => '482913', 'minutes' => 10], 'es', 'login', 'meta-k1');
    });
    metaDispatch();
    Http::assertSent(fn (Request $r): bool => ($r['type'] ?? null) === 'template' && $r['template']['components'][0]['parameters'][0]['text'] === '482913'
        && $r['template']['components'][1]['sub_type'] === 'url');
    metaHook(['statuses' => [['id' => 'wamid.T1', 'status' => 'failed', 'errors' => [['code' => 131026]]]]])->assertOk();
    TenancyScope::runAs(META_TENANT, function (): void {
        $d = NotificationDelivery::query()->where('idempotency_key', 'meta-k1')->firstOrFail();
        expect($d->status)->toBe('bounced')->and($d->error)->toBe('meta_code_131026');
    });
});

test('el texto de la plantilla cumple las reglas de Meta', function (): void {
    expect(MetaTemplate::body('{organization}: {title}. Ingresa: {link}', 'es'))->toBe("Aviso de {{1}}: {{2}}. Ingresa: {{3}}\nGestiaHR")
        ->and(MetaTemplate::clean("a\n\tb    c"))->toBe('a b c')
        ->and(MetaTemplate::name('whatsapp.approval_requested', 'x'))->toMatch('/^gestiahr_whatsapp_approval_requested_[0-9a-f]{8}$/');
});

test('una plantilla de aviso envía sus variables en el orden del texto', function (): void {
    Http::fake(['*' => Http::response(['messages' => [['id' => 'wamid.X']]])]);
    $port = app(IntegrationManager::class)->messagingFor('meta_cloud');
    expect($port)->toBeInstanceOf(MetaCloudAdapter::class);
    TenancyScope::runAs(META_TENANT, fn () => $port->send(new OutboundMessage('whatsapp', '+51987654321', 'x', 'r1', 'gestiahr_x:pt', 'whatsapp.approval_requested',
        ['organization' => 'Org', 'code' => 'ABC123'], ['organization', 'code', 'code'])));
    Http::assertSent(fn (Request $r): bool => $r['template']['language']['code'] === 'pt_BR' && array_column($r['template']['components'][0]['parameters'], 'text') === ['Org', 'ABC123', 'ABC123']);
});

test('sin credenciales de esta organización no se envía con las de otra', function (): void {
    Http::fake();
    expect(fn () => TenancyScope::runAs(META_OTHER, fn () => app(MetaCloudAdapter::class)->send(new OutboundMessage('whatsapp', '+51987654321', 'x', 'r1'))))
        ->toThrow(RuntimeException::class, 'meta_credentials_missing');
    Http::assertNothingSent();
});
