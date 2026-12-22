<?php

/**
 * WHA-1 a WHA-5 · Autoservicio por WhatsApp: vinculación con documento y código, menú guiado con consultas, boletas y
 * constancias por enlace de un solo uso, vacaciones con el mismo flujo de aprobación (el jefe responde SI/NO) y
 * marcación con ubicación y geocerca. El proveedor es el adaptador falso; las respuestas salen por el outbox.
 *
 * «Hoy» es el lunes 14 de diciembre de 2026, 10:00 (UTC). Juan (DNI 45678912) es colaborador; Marta es su jefa.
 */

use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Identity\Infrastructure\Models\UserIdentity;
use App\Modules\WhatsApp\Application\ConversationEngine;
use App\Shared\Files\FileService;
use App\Shared\Help\ChannelAssistant;
use App\Shared\Integrations\Fake\FakeMessagingAdapter;
use App\Shared\Integrations\IntegrationManager;
use App\Shared\LegalParameters\LegalParameters;
use App\Shared\Messaging\HubSignature;
use App\Shared\Outbox\Contracts\OutboxWriter;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\Models\OutboxEvent;
use App\Shared\Outbox\OutboxService;
use App\Shared\Permissions\ModuleGate;
use App\Shared\Permissions\PermissionResolver;
use App\Shared\Security\FieldCipher;
use App\Shared\Settings\ParameterResolver;
use App\Shared\Tenancy\TenancyScope;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\AttendanceFixtures as F;

uses(DatabaseTransactions::class);

const WHA_TENANT = 'aaaaaaaa-0e33-4000-8000-00000000000a';
const WHA_OTHER = 'bbbbbbbb-0e33-4000-8000-00000000000b';
const WHA_SECRET = 'secreto-del-webhook-de-prueba';
const WHA_BUSINESS = '+51999000111';
const WHA_JUAN = '+51987654321';
const WHA_MARTA = '+51911222333';
const WHA_LAT = -12.0464;
const WHA_LON = -77.0428;

beforeEach(function (): void {
    if (DB::getDriverName() !== 'pgsql') {
        test()->markTestSkipped('Requiere PostgreSQL.');
    }
    $this->travelTo(CarbonImmutable::parse('2026-12-14 10:00:00'));
    $this->freezeSecond();
    Storage::fake('s3');
    config(['files.disk' => 's3', 'tenancy.app_url' => 'https://{slug}.gestiahr.test']);
    TenancyScope::clear();
    app(LegalParameters::class)->sync('PE');
    F::tenant(WHA_TENANT, 'wha-org');
    F::tenant(WHA_OTHER, 'wha-otra');
    $this->org = F::organization(WHA_TENANT);
    $this->admin = F::user(WHA_TENANT, 'admin_empresa');
    $this->hr = F::user(WHA_TENANT, 'rrhh');
    $this->boss = whaWithEmail(F::user(WHA_TENANT, 'manager', $this->org['bossPerson']), 'marta@wha.test');
    $this->employee = whaWithEmail(F::user(WHA_TENANT, 'empleado', $this->org['person']), 'juan@wha.test');
    $this->outsider = F::user(WHA_OTHER, 'admin_empresa');
    $this->fake = new FakeMessagingAdapter;
    app(IntegrationManager::class)->setMessagingAdapter($this->fake);
    TenancyScope::runAs(WHA_TENANT, function (): void {
        foreach ([$this->org['employment'], $this->org['bossEmployment']] as $employment) {
            DB::table('employment_labor_regimes')->insert(['tenant_id' => WHA_TENANT, 'employment_id' => $employment, 'labor_regime_code' => 'pe_micro', 'valid_from' => '2024-01-01']);
        }
        DB::table('sites')->where('id', $this->org['site'])->update(['latitude' => WHA_LAT, 'longitude' => WHA_LON, 'geofence_radius_m' => 150]);
    });
    // Flujo publicado: aprueba el jefe directo.
    $flow = whaCall($this->admin, 'POST', '/approval-flows', ['name' => 'Vacaciones', 'subject_type' => 'vacation_request',
        'steps' => ['levels' => [['mode' => 'sequential', 'approvers' => [['kind' => 'manager']]]]]]);
    $flow->assertCreated();
    whaCall($this->admin, 'POST', '/approval-flows/'.$flow->json('data.id').'/publish')->assertOk();
    // Canal activo con todos los trámites.
    whaCall($this->admin, 'PUT', '/channels/whatsapp/settings', ['enabled' => true, 'business_number' => WHA_BUSINESS, 'webhook_secret' => WHA_SECRET,
        'allowed_actions' => ['boleta', 'vacaciones', 'constancia', 'marcacion']])->assertOk();
});

afterEach(function (): void {
    TenancyScope::clear();
});

function whaWithEmail(User $user, string $email): User
{
    TenancyScope::runAs((string) $user->tenant_id, fn () => $user->identities()->create(UserIdentity::attributesFor('email', $email) + ['is_primary' => true]));

    return $user;
}

/** @param  array<string, mixed>  $body */
function whaCall(?User $user, string $method, string $path, array $body = []): TestResponse
{
    return F::call($user, $user === null ? WHA_TENANT : (string) $user->tenant_id, $method, $path, $body);
}

/**
 * Entrega un mensaje al webhook firmado (como el proveedor) y devuelve la respuesta.
 *
 * @param  array<string, mixed>  $payload
 */
function whaHook(array $payload, string $tenant = WHA_TENANT, string $secret = WHA_SECRET): TestResponse
{
    TenancyScope::clear();
    app('auth')->forgetGuards();
    app(PermissionResolver::class)->forget();
    app(ModuleGate::class)->forget();
    $raw = (string) json_encode($payload);

    return test()->withHeaders(['X-Tenant-Id' => $tenant, HubSignature::HEADER => HubSignature::sign($raw, $secret), 'Idempotency-Key' => (string) Str::uuid()])
        ->postJson('/api/v1/channels/whatsapp/webhook', $payload);
}

/** IDs de los mensajes salientes ya enviados por la conversación. */
function whaOutbound(): array
{
    return TenancyScope::runAs(WHA_TENANT, fn () => DB::table('whatsapp_messages')->where('direction', 'outbound')->pluck('body_enc', 'id')->all());
}

/**
 * Escribe un mensaje desde un número y devuelve las respuestas nuevas (texto descifrado, unidas).
 *
 * @param  array<string, mixed>  $extra
 */
function whaSay(string $from, string $body, ?string $id = null, array $extra = []): string
{
    $before = whaOutbound();
    $r = whaHook(['id' => $id ?? 'wamid.'.Str::uuid(), 'from' => $from, 'to' => WHA_BUSINESS, 'type' => 'text', 'body' => $body] + $extra);
    $r->assertOk();
    test()->lastHook = $r;
    $new = array_diff_key(whaOutbound(), $before);

    return implode("\n---\n", array_map(fn ($enc): string => FieldCipher::decrypt((string) $enc), array_values($new)));
}

function whaLocation(string $from, float $lat, float $lon, ?string $id = null): string
{
    $before = whaOutbound();
    $r = whaHook(['id' => $id ?? 'wamid.'.Str::uuid(), 'from' => $from, 'to' => WHA_BUSINESS, 'type' => 'location', 'latitude' => $lat, 'longitude' => $lon]);
    $r->assertOk();
    test()->lastHook = $r;
    $new = array_diff_key(whaOutbound(), $before);

    return implode("\n---\n", array_map(fn ($enc): string => FieldCipher::decrypt((string) $enc), array_values($new)));
}

/** Último código enviado al usuario por correo para un propósito. */
function whaCode(User $user, string $purpose): ?string
{
    $event = TenancyScope::runAs((string) $user->tenant_id, fn () => OutboxEvent::query()->where('event_type', DomainEventTypes::USER_MESSAGE_CODE_ISSUED)
        ->where('payload->user_id', $user->id)->where('payload->purpose', $purpose)->orderByDesc('occurred_at')->orderByDesc('id')->first());

    return $event === null ? null : Crypt::decryptString((string) $event->payload['code_enc']);
}

/** Vincula un número con su documento y el código recibido. */
function whaLink(string $phone, string $dni, User $user): void
{
    whaSay($phone, 'Hola');
    whaSay($phone, $dni);
    expect(whaSay($phone, (string) whaCode($user, 'whatsapp_link')))->toContain('quedó vinculado');
}

function whaDispatch(string $like): void
{
    $outbox = app(OutboxService::class);
    $events = TenancyScope::runAs(WHA_TENANT, fn () => OutboxEvent::query()->where('event_type', 'like', $like)->orderBy('occurred_at')->get());
    foreach ($events as $event) {
        foreach ($outbox->getSubscribersFor($event->event_type) as $subscriber) {
            $outbox->getTracker()->executeIdempotently($event->tenant_id, $subscriber->consumerName(), $event->id, fn () => $subscriber->handle($event));
        }
    }
}

function whaParam(string $code, mixed $value): void
{
    TenancyScope::runAs(WHA_TENANT, fn () => app(ParameterResolver::class)->set($code, $value, 'organization', null, '2026-01-01', 'prueba'));
}

test('WHA-1 · un número sin vincular no recibe datos; se vincula con documento y código y se desvincula desde el portal', function (): void {
    $settings = whaCall($this->admin, 'GET', '/channels/whatsapp/settings');
    $settings->assertOk();
    $this->assertMatchesOpenApi($settings, 'get', '/channels/whatsapp/settings', 200);
    expect($settings->json('data'))->toMatchArray(['enabled' => true, 'business_number' => WHA_BUSINESS, 'webhook_secret_set' => true,
        'webhook_url' => 'https://wha-org.gestiahr.test/api/v1/channels/whatsapp/webhook', 'document_delivery' => 'link', 'step_up_minutes' => 15])
        ->and($settings->json('data'))->not->toHaveKey('webhook_secret');

    // RN-WHA-01 · Un número desconocido pide el saldo: solo recibe el pedido de documento.
    $reply = whaSay(WHA_JUAN, '1');
    $this->assertMatchesOpenApi(test()->lastHook, 'post', '/channels/whatsapp/webhook', 200);
    expect($reply)->toContain('escribe el número de tu documento')->not->toContain('días');

    // Un documento que no existe recibe la misma respuesta y no se envía ningún código.
    expect(whaSay(WHA_JUAN, '99999999'))->toContain('Si el documento corresponde');
    expect(whaCode($this->employee, 'whatsapp_link'))->toBeNull();

    // Su documento: el código llega por correo (otro medio); uno errado descuenta intentos.
    expect(whaSay(WHA_JUAN, '45678912'))->toContain('Si el documento corresponde');
    $code = whaCode($this->employee, 'whatsapp_link');
    expect($code)->toMatch('/^\d{6}$/');
    expect(whaSay(WHA_JUAN, $code === '000000' ? '111111' : '000000'))->toContain('Te quedan 2 intentos');
    $linked = whaSay(WHA_JUAN, (string) $code, 'wamid.link-ok');
    expect($linked)->toContain('quedó vinculado')->toContain('1. Saldo de vacaciones')->toContain('7. Marcar asistencia')
        ->not->toContain('8. Aprobaciones');

    // El mismo mensaje entregado otra vez por el proveedor no se procesa de nuevo.
    $again = whaHook(['id' => 'wamid.link-ok', 'from' => WHA_JUAN, 'to' => WHA_BUSINESS, 'type' => 'text', 'body' => (string) $code]);
    $again->assertOk();
    expect($again->json('data'))->toMatchArray(['received' => 1, 'processed' => 0, 'duplicates' => 1]);

    TenancyScope::runAs(WHA_TENANT, function (): void {
        $contact = DB::table('whatsapp_contacts')->where('status', 'linked')->first();
        expect($contact->person_id)->toBe($this->org['person'])->and($contact->user_id)->toBe($this->employee->id)
            ->and(FieldCipher::decrypt($contact->phone_enc))->toBe(WHA_JUAN);
        expect(DB::table('audit_events')->where('action', 'whatsapp.linked')->where('entity_id', $contact->id)->exists())->toBeTrue();
        expect(DB::table('outbox_events')->where('event_type', DomainEventTypes::WHATSAPP_LINKED)->count())->toBe(1);
        // El texto de los mensajes se guarda cifrado.
        expect(DB::table('whatsapp_messages')->where('body_enc', 'like', '%vinculado%')->exists())->toBeFalse();
    });

    // Firma inválida: 400 y nada se procesa.
    $bad = whaHook(['id' => 'wamid.x', 'from' => WHA_JUAN, 'to' => WHA_BUSINESS, 'type' => 'text', 'body' => '1'], WHA_TENANT, 'otro-secreto-cualquiera');
    $this->assertMatchesOpenApi($bad, 'post', '/channels/whatsapp/webhook', 400);

    // Las respuestas salen por el proveedor una sola vez aunque el evento se reprocese.
    whaDispatch('whatsapp.reply_requested%');
    $sent = count($this->fake->getMessages());
    whaDispatch('whatsapp.reply_requested%');
    expect(count($this->fake->getMessages()))->toBe($sent)->and($sent)->toBeGreaterThan(3)
        ->and(collect($this->fake->getMessages())->pluck('phone')->unique()->values()->all())->toBe([WHA_JUAN]);

    // El colaborador ve su número enmascarado y lo desvincula desde el portal.
    $me = whaCall($this->employee, 'GET', '/me/whatsapp');
    $me->assertOk();
    $this->assertMatchesOpenApi($me, 'get', '/me/whatsapp', 200);
    expect($me->json('data'))->toMatchArray(['linked' => true, 'channel_enabled' => true, 'allowed_actions' => ['unlink']])
        ->and($me->json('data.contact.phone_last4'))->toBe('4321');
    $unlink = whaCall($this->employee, 'POST', '/me/whatsapp/unlink');
    $unlink->assertOk();
    $this->assertMatchesOpenApi($unlink, 'post', '/me/whatsapp/unlink', 200);
    expect($unlink->json('data.contact.status'))->toBe('revoked');
    $twice = whaCall($this->employee, 'POST', '/me/whatsapp/unlink');
    $twice->assertStatus(409)->assertJsonPath('error.code', 'invalid_transition');
    $this->assertMatchesOpenApi($twice, 'post', '/me/whatsapp/unlink', 409);

    // Desvinculado, el número vuelve a no recibir datos.
    expect(whaSay(WHA_JUAN, '1'))->toContain('escribe el número de tu documento');
});

test('WHA-2 · menú numerado con los mismos servicios y permisos del portal; lo sensible se deriva a RRHH', function (): void {
    whaLink(WHA_JUAN, '45678912', $this->employee);

    expect(whaSay(WHA_JUAN, '1'))->toContain('días de vacaciones disponibles');
    expect(whaSay(WHA_JUAN, '2'))->toContain('descanso');
    expect(whaSay(WHA_JUAN, '3'))->toContain('No tienes solicitudes recientes');
    // El colaborador no aprueba: la opción no existe para él.
    expect(whaSay(WHA_JUAN, '8'))->toContain('no está disponible');
    expect(whaSay(WHA_JUAN, 'qué tal el clima'))->toContain('No entendí');

    // La organización apaga la marcación: deja de aparecer y de funcionar.
    whaCall($this->admin, 'PUT', '/channels/whatsapp/settings', ['allowed_actions' => ['boleta', 'vacaciones', 'constancia']])->assertOk();
    expect(whaSay(WHA_JUAN, 'MENU'))->not->toContain('Marcar asistencia');
    expect(whaSay(WHA_JUAN, '7'))->toContain('no está disponible');

    // RN-WHA-07 · Lo sensible no se trata en el chat: se deriva a RRHH con su contexto.
    expect(whaSay(WHA_JUAN, 'Quiero hacer una denuncia por acoso'))->toContain('no se atiende por este canal');
    $list = whaCall($this->hr, 'GET', '/whatsapp/conversations?filter[status]=open');
    $list->assertOk();
    $this->assertMatchesOpenApi($list, 'get', '/whatsapp/conversations', 200);
    expect($list->json('data'))->toHaveCount(1)
        ->and($list->json('data.0'))->toMatchArray(['person_id' => $this->org['person'], 'handoff_reason' => 'sensitive', 'phone_last4' => '4321', 'allowed_actions' => ['close']]);
    $id = (string) $list->json('data.0.id');
    // El colaborador no ve las conversaciones derivadas.
    whaCall($this->employee, 'GET', '/whatsapp/conversations')->assertForbidden();
    $close = whaCall($this->hr, 'POST', "/whatsapp/conversations/{$id}/close");
    $close->assertOk();
    $this->assertMatchesOpenApi($close, 'post', '/whatsapp/conversations/{id}/close', 200);
    $again = whaCall($this->hr, 'POST', "/whatsapp/conversations/{$id}/close");
    $again->assertStatus(409)->assertJsonPath('error.code', 'invalid_transition');
    $this->assertMatchesOpenApi($again, 'post', '/whatsapp/conversations/{id}/close', 409);
    TenancyScope::runAs(WHA_TENANT, fn () => expect(DB::table('outbox_events')->where('event_type', DomainEventTypes::WHATSAPP_HANDOFF_REQUESTED)->count())->toBe(1));

    // Configurar exige permiso y datos válidos; con el módulo apagado, 403 module_not_enabled y el webhook no procesa.
    $denied = whaCall($this->employee, 'PUT', '/channels/whatsapp/settings', ['enabled' => false]);
    $denied->assertForbidden();
    $this->assertMatchesOpenApi($denied, 'put', '/channels/whatsapp/settings', 403);
    $invalid = whaCall($this->admin, 'PUT', '/channels/whatsapp/settings', ['business_number' => '999', 'allowed_actions' => ['cualquiera']]);
    $this->assertMatchesOpenApi($invalid, 'put', '/channels/whatsapp/settings', 422);
    TenancyScope::runAs(WHA_TENANT, fn () => DB::table('tenant_modules')->where('module_code', 'whatsapp')->delete());
    $off = whaCall($this->admin, 'GET', '/channels/whatsapp/settings');
    $off->assertForbidden()->assertJsonPath('error.code', 'module_not_enabled');
    $this->assertMatchesOpenApi($off, 'get', '/channels/whatsapp/settings', 403);
    $hook = whaHook(['id' => 'wamid.off', 'from' => WHA_JUAN, 'to' => WHA_BUSINESS, 'type' => 'text', 'body' => '1']);
    $hook->assertOk();
    expect($hook->json('data'))->toMatchArray(['processed' => 0, 'ignored' => 1]);
});

test('WHA-4 · el colaborador pide vacaciones por WhatsApp con el mismo flujo y el jefe aprueba respondiendo al aviso', function (): void {
    whaLink(WHA_JUAN, '45678912', $this->employee);
    whaLink(WHA_MARTA, '40000001', $this->boss);

    expect(whaSay(WHA_JUAN, '6'))->toContain('días disponibles');
    expect(whaSay(WHA_JUAN, 'el 21 de diciembre'))->toContain('No entendí las fechas');
    // Las fechas sin año son las próximas; el saldo y las reglas los valida el servicio de vacaciones del portal.
    $preview = whaSay(WHA_JUAN, '21/12 al 23/12');
    expect($preview)->toContain('Del 21/12/2026 al 23/12/2026 son 3 días')->toContain('Responde 1');
    expect(whaSay(WHA_JUAN, '1'))->toContain('Queda pendiente de aprobación');

    $request = TenancyScope::runAs(WHA_TENANT, fn () => DB::table('vacation_requests')->where('employment_id', $this->org['employment'])->first());
    expect($request->status)->toBe('pending')->and($request->channel)->toBe('whatsapp')->and($request->requested_by_user_id)->toBe($this->employee->id);
    TenancyScope::runAs(WHA_TENANT, function () use ($request): void {
        // Misma auditoría que el portal, a nombre del colaborador.
        expect(DB::table('audit_events')->where('entity_id', $request->id)->where('action', 'vacation_request.created')->value('actor_user_id'))->toBe($this->employee->id);
    });
    // El portal muestra el origen.
    $show = whaCall($this->employee, 'GET', '/vacation-requests/'.$request->id);
    $show->assertOk();
    $this->assertMatchesOpenApi($show, 'get', '/vacation-requests/{id}', 200);
    expect($show->json('data.channel'))->toBe('whatsapp');

    // Aviso al jefe con el código para responder (plantilla de mensajería, sin montos).
    whaDispatch('leave.requested%');
    $code = ConversationEngine::approvalCode((string) $request->workflow_instance_id);
    TenancyScope::runAs(WHA_TENANT, fn () => expect(DB::table('notification_deliveries')->where('template_code', 'whatsapp.approval_requested')
        ->where('idempotency_key', 'whatsapp_approval:'.$request->workflow_instance_id.':'.$this->boss->id)->count())->toBe(1));
    expect(whaSay(WHA_MARTA, '8'))->toContain($code)->toContain('Juan Prueba');

    // Rechazar exige motivo; un código ajeno no decide nada.
    expect(whaSay(WHA_MARTA, "NO {$code}"))->toContain('escribe el motivo');
    expect(whaSay(WHA_MARTA, 'SI ABCDEF'))->toContain('No tienes una aprobación pendiente');
    expect(whaSay(WHA_MARTA, "SI {$code}"))->toContain('Aprobaste la solicitud')->toContain('aprobada');
    TenancyScope::runAs(WHA_TENANT, function () use ($request): void {
        expect(DB::table('vacation_requests')->where('id', $request->id)->value('status'))->toBe('approved');
        expect(DB::table('workflow_decisions')->where('decided_by_user_id', $this->boss->id)->where('decision', 'approve')->exists())->toBeTrue();
    });
    // Ya decidida, el mismo código no vuelve a decidir nada.
    expect(whaSay(WHA_MARTA, "SI {$code}"))->toContain('No tienes una aprobación pendiente');
    expect(whaSay(WHA_JUAN, '3'))->toContain('aprobada');
});

test('WHA-3 · boleta y constancia por enlace de un solo uso tras reverificar; nunca montos en el chat', function (): void {
    TenancyScope::runAs(WHA_TENANT, function (): void {
        $group = (string) DB::table('payroll_groups')->insertGetId(['tenant_id' => WHA_TENANT, 'code' => 'MEN', 'name' => 'Mensual', 'legal_entity_id' => $this->org['entity'], 'currency' => 'PEN'], 'id');
        $period = (string) DB::table('payroll_periods')->insertGetId(['tenant_id' => WHA_TENANT, 'payroll_group_id' => $group, 'period_year' => 2026, 'period_number' => 11,
            'starts_on' => '2026-11-01', 'ends_on' => '2026-11-30'], 'id');
        $file = app(FileService::class)->upload('%PDF-1.4 boleta', 'boleta.pdf', 'application/pdf', null, null);
        $this->payslip = (string) DB::table('payslips')->insertGetId(['tenant_id' => WHA_TENANT, 'payroll_period_id' => $period, 'employment_id' => $this->org['employment'],
            'legal_entity_id' => $this->org['entity'], 'number' => 'B-0007', 'currency' => 'PEN', 'content' => '{}', 'net_amount' => '2345.67', 'status' => 'published',
            'published_at' => now(), 'file_id' => $file->id], 'id');
    });
    whaLink(WHA_JUAN, '45678912', $this->employee);

    // RN-WHA-02 · Pasada la ventana de reverificación, pide un código antes de entregar la boleta.
    $this->travel(20)->minutes();
    expect(whaSay(WHA_JUAN, '4'))->toContain('enviamos un código');
    expect(whaSay(WHA_JUAN, '123'))->toContain('Te quedan 2 intentos');
    $reply = whaSay(WHA_JUAN, (string) whaCode($this->employee, 'whatsapp_step_up'));
    expect($reply)->toContain('enlace de un solo uso')->toContain('vence en 30 minutos')->not->toContain('2345')->not->toContain('2,345');
    preg_match('#https://wha-org\.gestiahr\.test/api/v1/public/whatsapp-links/([A-Za-z0-9]{48})/file#', $reply, $m);
    $token = $m[1] ?? '';
    expect($token)->not->toBe('');

    // Abrir el enlace entrega el PDF y registra la entrega y el acceso del trabajador.
    $open = whaCall(null, 'GET', "/public/whatsapp-links/{$token}/file");
    $open->assertOk();
    $this->assertMatchesOpenApi($open, 'get', '/public/whatsapp-links/{token}/file', 200);
    expect($open->headers->get('Content-Type'))->toContain('application/pdf');
    TenancyScope::runAs(WHA_TENANT, function (): void {
        expect(DB::table('payslip_deliveries')->where('payslip_id', $this->payslip)->where('channel', 'whatsapp')->whereNotNull('first_viewed_at')->exists())->toBeTrue();
        expect(DB::table('payslips')->where('id', $this->payslip)->value('status'))->toBe('viewed');
        expect(DB::table('data_access_logs')->where('entity_id', $this->payslip)->where('user_id', $this->employee->id)->where('access_kind', 'download')->exists())->toBeTrue();
    });
    // Un solo uso: la segunda vez, 404; un token inventado, también.
    $reuse = whaCall(null, 'GET', "/public/whatsapp-links/{$token}/file");
    $this->assertMatchesOpenApi($reuse, 'get', '/public/whatsapp-links/{token}/file', 404);
    whaCall(null, 'GET', '/public/whatsapp-links/'.str_repeat('a', 48).'/file')->assertNotFound();

    // Un enlace vencido no abre.
    expect(whaSay(WHA_JUAN, '4'))->toContain('enlace de un solo uso');
    $last = TenancyScope::runAs(WHA_TENANT, fn () => DB::table('whatsapp_document_links')->whereNull('used_at')->count());
    expect($last)->toBe(1);
    $this->travel(31)->minutes();
    TenancyScope::runAs(WHA_TENANT, fn () => expect(DB::table('whatsapp_document_links')->whereNull('used_at')->where('expires_at', '>', now())->count())->toBe(0));

    // Constancia de trabajo: se pide como en el portal y se emite al instante si la organización lo configuró.
    whaParam('constancias.emision_automatica', ['employment_certificate']);
    expect(whaSay(WHA_JUAN, '5'))->toContain('Aún no tienes constancias emitidas')->toContain('R para pedir');
    expect(whaSay(WHA_JUAN, 'R'))->toContain('enviamos un código');
    $cert = whaSay(WHA_JUAN, (string) whaCode($this->employee, 'whatsapp_step_up'));
    expect($cert)->toContain('ya está emitida')->toContain('/public/whatsapp-links/');
    preg_match('#/public/whatsapp-links/([A-Za-z0-9]{48})/file#', $cert, $c);
    whaCall(null, 'GET', '/public/whatsapp-links/'.($c[1] ?? 'x').'/file')->assertOk();
    TenancyScope::runAs(WHA_TENANT, fn () => expect(DB::table('certificate_requests')->where('employment_id', $this->org['employment'])->value('status'))->toBe('issued'));

    // Con la política «portal», solo se indica dónde está; no hay enlace.
    whaCall($this->admin, 'PUT', '/channels/whatsapp/settings', ['document_delivery' => 'portal'])->assertOk();
    $portal = whaSay(WHA_JUAN, '4');
    expect($portal)->toContain('disponible en el portal')->not->toContain('http');
});

test('WHA-5 · marcación con la ubicación compartida, geocerca de la app y un mensaje repetido no duplica la marca', function (): void {
    whaParam('asistencia.exigir_geocerca', true);
    whaParam('asistencia.metodos_permitidos', ['web', 'app', 'whatsapp']);
    whaLink(WHA_JUAN, '45678912', $this->employee);

    expect(whaSay(WHA_JUAN, '7'))->toContain('1. Entrada');
    expect(whaSay(WHA_JUAN, '1'))->toContain('Comparte tu ubicación');
    // RN-WHA-05 · Sin ubicación no hay marca.
    expect(whaSay(WHA_JUAN, 'estoy en la oficina'))->toContain('un texto no sirve');
    expect(whaLocation(WHA_JUAN, WHA_LAT + 0.0002, WHA_LON, 'wamid.punch-1'))->toContain('Registramos tu entrada a las 05:00');

    TenancyScope::runAs(WHA_TENANT, function (): void {
        $punch = DB::table('attendance_punches')->where('employment_id', $this->org['employment'])->first();
        expect($punch->method)->toBe('whatsapp')->and($punch->kind)->toBe('in')->and((bool) $punch->within_geofence)->toBeTrue()
            ->and($punch->client_id)->toBe('wa:wamid.punch-1')->and($punch->observations)->toBeNull();
    });
    // El proveedor reintenta el mismo mensaje: no hay otra marca.
    whaHook(['id' => 'wamid.punch-1', 'from' => WHA_JUAN, 'to' => WHA_BUSINESS, 'type' => 'location', 'latitude' => WHA_LAT, 'longitude' => WHA_LON])
        ->assertOk()->assertJsonPath('data.duplicates', 1);

    // Fuera de la geocerca: la marca queda observada y se avisa.
    $this->travel(8)->hours();
    whaSay(WHA_JUAN, '7');
    whaSay(WHA_JUAN, '2');
    expect(whaLocation(WHA_JUAN, -12.10, -77.10))->toContain('Quedó observada');
    TenancyScope::runAs(WHA_TENANT, function (): void {
        expect(DB::table('attendance_punches')->where('employment_id', $this->org['employment'])->count())->toBe(2);
        $out = DB::table('attendance_punches')->where('kind', 'out')->first();
        expect($out->method)->toBe('whatsapp')->and((string) $out->observations)->toContain('outside_geofence')->and((bool) $out->within_geofence)->toBeFalse();
    });
    // La marca aparece en el portal con su medio.
    $list = whaCall($this->hr, 'GET', '/time-punches?filter[method]=whatsapp');
    $list->assertOk();
    $this->assertMatchesOpenApi($list, 'get', '/time-punches', 200);
    expect($list->json('data'))->toHaveCount(2);
});

test('WHA-1 · RRHH revoca un número, el cese lo revoca y otra organización no ve ni toca nada', function (): void {
    whaLink(WHA_JUAN, '45678912', $this->employee);
    whaLink(WHA_MARTA, '40000001', $this->boss);

    $list = whaCall($this->hr, 'GET', '/whatsapp/contacts?filter[status]=linked');
    $list->assertOk();
    $this->assertMatchesOpenApi($list, 'get', '/whatsapp/contacts', 200);
    expect($list->json('data'))->toHaveCount(2)->and(collect($list->json('data'))->pluck('phone_last4')->sort()->values()->all())->toBe(['2333', '4321']);
    $juan = collect($list->json('data'))->firstWhere('person_id', $this->org['person']);
    whaCall($this->employee, 'GET', '/whatsapp/contacts')->assertForbidden();

    // Aislamiento: otra organización no lista ni revoca, y su webhook con nuestro secreto no pasa.
    $other = whaCall($this->outsider, 'GET', '/whatsapp/contacts');
    $other->assertOk();
    expect($other->json('data'))->toBe([]);
    $foreign = whaCall($this->outsider, 'POST', '/whatsapp/contacts/'.$juan['id'].'/revoke');
    $this->assertMatchesOpenApi($foreign, 'post', '/whatsapp/contacts/{id}/revoke', 404);
    whaHook(['id' => 'wamid.otra', 'from' => WHA_JUAN, 'to' => WHA_BUSINESS, 'type' => 'text', 'body' => '1'], WHA_OTHER)->assertStatus(400);

    // Pérdida del teléfono: RRHH revoca; repetir es una transición inválida.
    $revoke = whaCall($this->hr, 'POST', '/whatsapp/contacts/'.$juan['id'].'/revoke', ['reason' => 'Robo del teléfono']);
    $revoke->assertOk();
    $this->assertMatchesOpenApi($revoke, 'post', '/whatsapp/contacts/{id}/revoke', 200);
    expect($revoke->json('data'))->toMatchArray(['status' => 'revoked', 'revoke_reason' => 'Robo del teléfono', 'allowed_actions' => []]);
    $twice = whaCall($this->hr, 'POST', '/whatsapp/contacts/'.$juan['id'].'/revoke');
    $this->assertMatchesOpenApi($twice, 'post', '/whatsapp/contacts/{id}/revoke', 409);
    expect(whaSay(WHA_JUAN, '1'))->toContain('escribe el número de tu documento');

    // RN-WHA-06 · El cese efectivo de Marta revoca su número.
    TenancyScope::runAs(WHA_TENANT, fn () => DB::transaction(fn () => app(OutboxWriter::class)->record(DomainEventTypes::EMPLOYEE_TERMINATED, 'employment', $this->org['bossEmployment'], [
        'employee_id' => $this->org['bossEmployment'], 'employment_id' => $this->org['bossEmployment'], 'person_id' => $this->org['bossPerson'],
        'termination_date' => '2026-12-14', 'reason' => 'renuncia',
    ])));
    whaDispatch('employee.terminated%');
    TenancyScope::runAs(WHA_TENANT, fn () => expect(DB::table('whatsapp_contacts')->where('person_id', $this->org['bossPerson'])->value('status'))->toBe('revoked')
        ->and(DB::table('whatsapp_contacts')->where('person_id', $this->org['bossPerson'])->value('revoke_reason'))->toBe('employment_ended'));
    expect(whaSay(WHA_MARTA, '1'))->toContain('escribe el número de tu documento');
});

test('WHA-2 · IAR-9 · el ayudante de IA entiende texto libre, pero no envía trámites', function (): void {
    $asked = 0;
    app()->instance(ChannelAssistant::class, new class($asked) implements ChannelAssistant
    {
        public function __construct(public int &$asked) {}

        public function option(string $text, array $options, string $userId, string $locale): ?string
        {
            $this->asked++;

            return str_contains($text, 'descansar') ? '6' : (str_contains($text, 'aprobar') ? '8' : null);
        }

        public function answer(string $text, string $userId, string $locale): ?string
        {
            return str_contains($text, 'aguinaldo') ? 'Se paga con la gratificación.' : null;
        }
    });
    whaLink(WHA_JUAN, '45678912', $this->employee);
    // Abre la opción 6 (pide fechas); no crea ninguna solicitud.
    expect(whaSay(WHA_JUAN, 'quiero descansar unos días'))->toBe(whaSayAgain('6'));
    TenancyScope::runAs(WHA_TENANT, fn () => expect(DB::table('vacation_requests')->count())->toBe(0));
    whaSay(WHA_JUAN, 'CANCELAR');
    expect(whaSay(WHA_JUAN, 'cuándo dan el aguinaldo'))->toContain('gratificación')->toContain('MENU');
    // Una opción que la persona no puede usar no se abre aunque la IA la proponga.
    expect(whaSay(WHA_JUAN, 'quiero aprobar algo'))->toBe((string) trans('whatsapp.option_unavailable', [], 'es'));
    // Lo sensible va a RRHH sin pasar por la IA.
    $before = $asked;
    whaSay(WHA_JUAN, 'quiero hacer una denuncia');
    expect($asked)->toBe($before);
});

test('WHA-2 · RN-WHA-07 · sin activar el ayudante de IA, el texto libre recibe el aviso del menú', function (): void {
    whaLink(WHA_JUAN, '45678912', $this->employee);
    expect(whaSay(WHA_JUAN, 'cuándo dan el aguinaldo'))->toBe((string) trans('whatsapp.not_understood', [], 'es'));
});

/** Respuesta de la opción escrita como número, para compararla con la que abrió la IA. */
function whaSayAgain(string $option): string
{
    whaSay(WHA_JUAN, 'CANCELAR');

    return whaSay(WHA_JUAN, $option);
}
