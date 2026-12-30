<?php

/**
 * WEB-8 · WEB-10 a WEB-13 · Lo que el sitio pide a la plataforma y lo que la consola configura o modera: cookies,
 * medición y popups; libro de reclamaciones; boletín con doble confirmación y comentarios moderados; seguimiento de
 * leads, prueba social con permiso y resumen; y el chatbot comercial con solo contenido público.
 *
 * Son rutas de plataforma (sin organización ni módulos contratados): no aplica 403 module_not_enabled. El
 * aislamiento se prueba con la frontera de la consola: desde el host de una organización todo responde 404.
 */

use App\Modules\Ai\Domain\AiCompletion;
use App\Modules\Ai\Infrastructure\FakeAiProvider;
use App\Modules\Platform\Application\Web\WebMessages;
use App\Modules\Platform\Infrastructure\Models\PlatformUser;
use App\Shared\Security\Totp;
use App\Shared\Tenancy\TenancyScope;
use App\Shared\Time\LocalDate;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

uses(DatabaseTransactions::class);

const WS_PASSWORD = 'Sitio-Consola-2026!';
const WS_TENANT = '0199a000-0000-7000-8000-00000000ab01';

beforeEach(function (): void {
    if (DB::getDriverName() !== 'pgsql') {
        test()->markTestSkipped('Requiere PostgreSQL.');
    }
    TenancyScope::clear();
    config(['platform.public_form_attempts_per_minute' => 1000, 'platform.public_chat_messages_per_minute' => 1000]);
});

afterEach(function (): void {
    Carbon::setTestNow();
    app(FakeAiProvider::class)->respondWith(null);
    TenancyScope::clear();
});

/**
 * @param  array<string, mixed>  $body
 * @param  array<string, string>  $headers
 */
function wsPublic(string $method, string $path, array $body = [], array $headers = []): TestResponse
{
    TenancyScope::clear();

    // Sin la cookie de la consola de una llamada anterior (el sitio llama sin sesión).
    return test()->flushHeaders()->withUnencryptedCookie('gestia_console_session', '')->withHeaders($headers)->json($method, '/api/v1/public'.$path, $body);
}

/**
 * @param  array<string, mixed>  $body
 */
function wsConsole(?string $token, string $method, string $path, array $body = []): TestResponse
{
    TenancyScope::clear();
    app('auth')->forgetGuards();
    $request = test()->flushHeaders();
    $headers = ['Idempotency-Key' => (string) Str::uuid()];
    if ($token !== null) {
        $request = $request->withCredentials()->withUnencryptedCookie('gestia_console_session', $token);
        $headers['X-XSRF-TOKEN'] = hash_hmac('sha256', 'console-xsrf|'.$token, (string) config('app.key'));
    } else {
        $request = $request->withUnencryptedCookie('gestia_console_session', '');
    }

    return $request->withHeaders($headers)->json($method, '/api/v1/platform'.$path, $body);
}

function wsEnrolled(string $email, string $role): string
{
    PlatformUser::create(['email' => $email, 'full_name' => 'Consola '.$role, 'role' => $role, 'status' => 'active', 'password_hash' => Hash::make(WS_PASSWORD)]);
    $login = wsConsole(null, 'POST', '/auth/login', ['email' => $email, 'password' => WS_PASSWORD])->assertOk();
    $token = (string) $login->getCookie('gestia_console_session', false)?->getValue();
    $secret = (string) wsConsole($token, 'POST', '/auth/mfa/totp')->assertOk()->json('data.secret');
    wsConsole($token, 'POST', '/auth/mfa/totp/confirm', ['code' => Totp::at(Totp::base32Decode($secret), Totp::currentStep())])->assertOk();

    return $token;
}

/**
 * @return array<string, mixed>
 */
function wsComplaint(array $override = []): array
{
    return array_merge([
        'kind' => 'claim', 'consumer_name' => 'Lucía Paredes', 'consumer_doc_type' => 'dni', 'consumer_doc' => '45781236',
        'consumer_email' => 'lucia@cliente.test', 'consumer_address' => 'Av. Arequipa 1234, Lima', 'good_type' => 'service',
        'good_description' => 'Suscripción mensual al plan Esencial', 'claimed_amount' => ['amount' => '150.00', 'currency' => 'PEN'],
        'detail' => 'Se cobró dos veces la suscripción del mes de noviembre.', 'request' => 'Devolver el cobro duplicado.',
        'consent' => true, 'locale' => 'es',
    ], $override);
}

function wsLink(string $kind, string $email, string $param): string
{
    $body = (string) DB::table('web_messages')->where('kind', $kind)->where('to_email', $email)->orderByDesc('created_at')->value('body');
    preg_match('/'.preg_quote($param, '/').'\?token=([A-Za-z0-9]+)/', $body, $m);

    return $m[1] ?? '';
}

test('WEB-11 · ajustes de cookies, medición y chatbot desde la consola; el sitio recibe solo lo público', function (): void {
    $admin = wsEnrolled('sitio@gestia.test', 'superadmin');

    $settings = wsConsole($admin, 'GET', '/web-settings')->assertOk();
    $this->assertMatchesOpenApi($settings, 'get', '/platform/web-settings', 200);
    expect($settings->json('data.cookies.categories.analytics'))->toBeTrue()
        ->and($settings->json('data.chatbot.retention_days'))->toBeInt();

    $changed = wsConsole($admin, 'PATCH', '/web-settings', [
        'cookies' => ['policy_version' => '2026-12-10', 'categories' => ['marketing' => true]],
        'measurement' => ['ga4_id' => 'G-ABC1234XYZ'],
    ])->assertOk();
    $this->assertMatchesOpenApi($changed, 'patch', '/platform/web-settings', 200);
    expect($changed->json('data.cookies.policy_version'))->toBe('2026-12-10')
        ->and($changed->json('data.cookies.categories.analytics'))->toBeTrue()
        ->and($changed->json('data.cookies.categories.marketing'))->toBeTrue();
    $audit = DB::table('platform_audit_events')->where('action', 'web_settings.updated')->get();
    expect($audit)->toHaveCount(2);

    $invalid = wsConsole($admin, 'PATCH', '/web-settings', ['measurement' => ['ga4_id' => 'UA-1']])->assertStatus(422);
    $this->assertMatchesOpenApi($invalid, 'patch', '/platform/web-settings', 422);
    wsConsole($admin, 'PATCH', '/web-settings', [])->assertStatus(422);

    $site = wsPublic('GET', '/site-settings')->assertOk();
    $this->assertMatchesOpenApi($site, 'get', '/public/site-settings', 200);
    expect($site->json('data.cookies.policy_version'))->toBe('2026-12-10')
        ->and($site->json('data.measurement.ga4_id'))->toBe('G-ABC1234XYZ')
        ->and($site->json('data.chatbot'))->not->toHaveKey('retention_days');

    $support = wsEnrolled('soporte-sitio@gestia.test', 'support');
    $denied = wsConsole($support, 'PATCH', '/web-settings', ['social_proof' => ['enabled' => true]])->assertForbidden();
    $this->assertMatchesOpenApi($denied, 'patch', '/platform/web-settings', 403);
});

test('WEB-11 · popups con reglas, estados por acción y nunca en el registro ni el pago', function (): void {
    $admin = wsEnrolled('popups@gestia.test', 'superadmin');

    $created = wsConsole($admin, 'POST', '/web-popups', [
        'name' => 'Guía de planilla', 'trigger' => 'scroll', 'trigger_value' => 60, 'pages' => ['/blog/*', '/planilla'],
        'excluded_pages' => ['/precios'], 'device' => 'desktop', 'frequency_days' => 14, 'locale' => 'es',
        'title' => 'Descarga la guía de planilla', 'body' => 'Una guía práctica para el cierre de cada mes.',
        'cta_label' => 'Descargar', 'cta_href' => '/es/blog/guia-planilla',
    ])->assertCreated();
    $this->assertMatchesOpenApi($created, 'post', '/platform/web-popups', 201);
    $id = (string) $created->json('data.id');
    expect($created->json('data.pages'))->toBe(['/blog/*', '/planilla'])
        ->and($created->json('data.allowed_actions'))->toEqualCanonicalizing(['pause', 'archive']);

    $invalid = wsConsole($admin, 'POST', '/web-popups', ['name' => 'x', 'trigger' => 'hover'])->assertStatus(422);
    $this->assertMatchesOpenApi($invalid, 'post', '/platform/web-popups', 422);

    $site = collect(wsPublic('GET', '/site-settings')->json('data.popups'))->firstWhere('id', $id);
    expect($site['excluded_pages'])->toContain('/precios', '/registro', '/registro/*', '/pago')
        ->and($site)->not->toHaveKey('name');

    $paused = wsConsole($admin, 'POST', '/web-popups/'.$id.'/pause')->assertOk();
    $this->assertMatchesOpenApi($paused, 'post', '/platform/web-popups/{id}/pause', 200);
    expect(collect(wsPublic('GET', '/site-settings')->json('data.popups'))->firstWhere('id', $id))->toBeNull();
    $twice = wsConsole($admin, 'POST', '/web-popups/'.$id.'/pause')->assertStatus(409);
    $this->assertMatchesOpenApi($twice, 'post', '/platform/web-popups/{id}/pause', 409);
    expect($twice->json('error.code'))->toBe('invalid_transition');

    $this->assertMatchesOpenApi(wsConsole($admin, 'POST', '/web-popups/'.$id.'/activate')->assertOk(), 'post', '/platform/web-popups/{id}/activate', 200);
    $edited = wsConsole($admin, 'PATCH', '/web-popups/'.$id, ['title' => 'Guía 2027', 'pages' => []])->assertOk();
    $this->assertMatchesOpenApi($edited, 'patch', '/platform/web-popups/{id}', 200);
    expect($edited->json('data.title'))->toBe('Guía 2027')->and($edited->json('data.pages'))->toBe([]);

    $this->assertMatchesOpenApi(wsConsole($admin, 'POST', '/web-popups/'.$id.'/archive')->assertOk(), 'post', '/platform/web-popups/{id}/archive', 200);
    $locked = wsConsole($admin, 'PATCH', '/web-popups/'.$id, ['title' => 'Otra'])->assertStatus(409);
    $this->assertMatchesOpenApi($locked, 'patch', '/platform/web-popups/{id}', 409);
    $this->assertMatchesOpenApi(wsConsole($admin, 'GET', '/web-popups')->assertOk(), 'get', '/platform/web-popups', 200);
    $this->assertMatchesOpenApi(wsConsole($admin, 'GET', '/web-popups/'.$id)->assertOk(), 'get', '/platform/web-popups/{id}', 200);
    wsConsole($admin, 'GET', '/web-popups/'.Str::uuid())->assertNotFound();
    expect(DB::table('platform_audit_events')->where('entity_type', 'web_popup')->where('entity_id', $id)->count())->toBe(5);

    $readonly = wsEnrolled('lectura-popups@gestia.test', 'readonly');
    $this->assertMatchesOpenApi(wsConsole($readonly, 'GET', '/web-popups')->assertForbidden(), 'get', '/platform/web-popups', 403);
});

test('WEB-12 · libro de reclamaciones: código correlativo, plazo en días hábiles, copia por correo y respuesta', function (): void {
    Carbon::setTestNow(Carbon::parse('2026-12-04 10:00', 'America/Lima'));
    DB::table('legal_parameters')->where('country_code', 'PE')->where('code', 'libro_reclamaciones_plazo_respuesta_dias')->delete();
    DB::table('legal_parameters')->insert([
        'country_code' => 'PE', 'code' => 'libro_reclamaciones_plazo_respuesta_dias', 'name' => 'Plazo de respuesta',
        'unit' => 'business_days', 'value_numeric' => 3, 'valid_from' => '2026-01-01', 'verified' => true,
    ]);
    DB::table('country_holidays')->insert(['country_code' => 'PE', 'holiday_date' => '2026-12-08', 'name' => 'Feriado de prueba']);
    $year = '2026';
    DB::table('web_complaints')->where('code', 'like', 'LR-'.$year.'-%')->delete();

    $key = (string) Str::uuid();
    $first = wsPublic('POST', '/complaints', wsComplaint(), ['Idempotency-Key' => $key])->assertCreated();
    $this->assertMatchesOpenApi($first, 'post', '/public/complaints', 201);
    // Viernes 4 → lunes 7, (martes 8 feriado), miércoles 9, jueves 10.
    expect($first->json('data.code'))->toBe('LR-2026-000001')->and($first->json('data.due_on'))->toBe('2026-12-10');
    $replay = wsPublic('POST', '/complaints', wsComplaint(), ['Idempotency-Key' => $key])->assertCreated();
    expect($replay->json('data.id'))->toBe($first->json('data.id'));
    $second = wsPublic('POST', '/complaints', wsComplaint(['kind' => 'complaint', 'claimed_amount' => null]))->assertCreated();
    expect($second->json('data.code'))->toBe('LR-2026-000002');

    $copy = DB::table('web_messages')->where('kind', 'complaint_received')->where('ref_id', $first->json('data.id'))->first();
    expect($copy)->not->toBeNull()->and((string) $copy->body)->toContain('LR-2026-000001')->toContain('10/12/2026');

    $invalid = wsPublic('POST', '/complaints', wsComplaint(['consumer_doc' => '', 'detail' => 'corto']))->assertStatus(422);
    $this->assertMatchesOpenApi($invalid, 'post', '/public/complaints', 422);
    wsPublic('POST', '/complaints', wsComplaint(['website' => 'http://spam.test']))->assertStatus(422);
    wsPublic('POST', '/complaints', wsComplaint(['is_minor' => true]))->assertStatus(422);

    $admin = wsEnrolled('reclamos@gestia.test', 'superadmin');
    $list = wsConsole($admin, 'GET', '/web-complaints')->assertOk();
    $this->assertMatchesOpenApi($list, 'get', '/platform/web-complaints', 200);
    $id = (string) $first->json('data.id');
    $show = wsConsole($admin, 'GET', '/web-complaints/'.$id)->assertOk();
    $this->assertMatchesOpenApi($show, 'get', '/platform/web-complaints/{id}', 200);
    expect($show->json('data.claimed_amount'))->toBe(['amount' => '150.00', 'currency' => 'PEN'])
        ->and($show->json('data.allowed_actions'))->toEqualCanonicalizing(['review', 'answer']);

    $early = wsConsole($admin, 'POST', '/web-complaints/'.$id.'/close')->assertStatus(409);
    $this->assertMatchesOpenApi($early, 'post', '/platform/web-complaints/{id}/close', 409);

    $support = wsEnrolled('soporte-reclamos@gestia.test', 'support');
    wsConsole($support, 'GET', '/web-complaints/'.$id)->assertOk();
    $denied = wsConsole($support, 'POST', '/web-complaints/'.$id.'/answer', ['answer' => 'Procede la devolución.'])->assertForbidden();
    $this->assertMatchesOpenApi($denied, 'post', '/platform/web-complaints/{id}/answer', 403);

    $this->assertMatchesOpenApi(wsConsole($admin, 'POST', '/web-complaints/'.$id.'/review')->assertOk(), 'post', '/platform/web-complaints/{id}/review', 200);
    $short = wsConsole($admin, 'POST', '/web-complaints/'.$id.'/answer', ['answer' => 'ok'])->assertStatus(422);
    $this->assertMatchesOpenApi($short, 'post', '/platform/web-complaints/{id}/answer', 422);
    $answered = wsConsole($admin, 'POST', '/web-complaints/'.$id.'/answer', ['answer' => 'Procede la devolución del cobro duplicado en cinco días.'])->assertOk();
    $this->assertMatchesOpenApi($answered, 'post', '/platform/web-complaints/{id}/answer', 200);
    expect($answered->json('data.status'))->toBe('answered')
        ->and(DB::table('web_messages')->where('kind', 'complaint_answer')->where('ref_id', $id)->exists())->toBeTrue();
    $closed = wsConsole($admin, 'POST', '/web-complaints/'.$id.'/close')->assertOk();
    $this->assertMatchesOpenApi($closed, 'post', '/platform/web-complaints/{id}/close', 200);
    expect($closed->json('data.status'))->toBe('closed')->and($closed->json('data.closed_at'))->not->toBeNull()
        ->and(DB::table('platform_audit_events')->where('entity_type', 'web_complaint')->where('entity_id', $id)->count())->toBe(3);

    // Sin parámetro vigente la hoja se registra igual y la fecha queda vacía.
    DB::table('legal_parameters')->where('code', 'libro_reclamaciones_plazo_respuesta_dias')->delete();
    $pending = wsPublic('POST', '/complaints', wsComplaint())->assertCreated();
    expect($pending->json('data.due_on'))->toBeNull();
    app(WebMessages::class)->deliver();
});

test('WEB-8 · boletín con doble confirmación y baja en un clic', function (): void {
    $sub = wsPublic('POST', '/newsletter-subscriptions', ['email' => 'Lector@Empresa.test', 'locale' => 'es', 'consent' => true, 'consent_purpose' => 'Recibir el boletín de GestiaHR', 'source_page' => '/es/blog'])->assertCreated();
    $this->assertMatchesOpenApi($sub, 'post', '/public/newsletter-subscriptions', 201);
    expect(DB::table('web_newsletter_subscriptions')->where('email', 'lector@empresa.test')->value('status'))->toBe('pending');
    $invalid = wsPublic('POST', '/newsletter-subscriptions', ['email' => 'no-es-correo', 'consent' => true, 'consent_purpose' => 'x'])->assertStatus(422);
    $this->assertMatchesOpenApi($invalid, 'post', '/public/newsletter-subscriptions', 422);
    wsPublic('POST', '/newsletter-subscriptions', ['email' => 'otro@empresa.test', 'consent' => false, 'consent_purpose' => 'x'])->assertStatus(422);

    $confirm = wsLink('newsletter_confirm', 'lector@empresa.test', '/boletin/confirmar');
    $unsubscribe = wsLink('newsletter_confirm', 'lector@empresa.test', '/boletin/baja');
    expect($confirm)->not->toBe('')->and(DB::table('web_newsletter_subscriptions')->where('confirm_token_hash', $confirm)->exists())->toBeFalse();
    $ok = wsPublic('POST', '/newsletter-subscriptions/'.$confirm.'/confirm')->assertOk();
    $this->assertMatchesOpenApi($ok, 'post', '/public/newsletter-subscriptions/{token}/confirm', 200);
    expect(DB::table('web_newsletter_subscriptions')->where('email', 'lector@empresa.test')->value('status'))->toBe('confirmed');

    // Suscribirse de nuevo ya confirmado no envía otro correo.
    $before = DB::table('web_messages')->where('kind', 'newsletter_confirm')->count();
    wsPublic('POST', '/newsletter-subscriptions', ['email' => 'lector@empresa.test', 'consent' => true, 'consent_purpose' => 'Recibir el boletín'])->assertCreated();
    expect(DB::table('web_messages')->where('kind', 'newsletter_confirm')->count())->toBe($before);

    $bye = wsPublic('POST', '/newsletter-subscriptions/'.$unsubscribe.'/unsubscribe')->assertOk();
    $this->assertMatchesOpenApi($bye, 'post', '/public/newsletter-subscriptions/{token}/unsubscribe', 200);
    wsPublic('POST', '/newsletter-subscriptions/'.$unsubscribe.'/unsubscribe')->assertOk();
    $again = wsPublic('POST', '/newsletter-subscriptions/'.$confirm.'/confirm')->assertStatus(409);
    $this->assertMatchesOpenApi($again, 'post', '/public/newsletter-subscriptions/{token}/confirm', 409);
    wsPublic('POST', '/newsletter-subscriptions/'.str_repeat('x', 40).'/confirm')->assertNotFound();

    $admin = wsEnrolled('boletin@gestia.test', 'superadmin');
    $list = wsConsole($admin, 'GET', '/web-newsletter-subscriptions?filter[status]=unsubscribed')->assertOk();
    $this->assertMatchesOpenApi($list, 'get', '/platform/web-newsletter-subscriptions', 200);
    expect(collect($list->json('data'))->pluck('email'))->toContain('lector@empresa.test');
});

test('WEB-8 · comentarios del blog: pendientes hasta que la consola los aprueba', function (): void {
    $posted = wsPublic('POST', '/articles/cierre-de-planilla/comments', ['author_name' => 'Marco', 'author_email' => 'marco@x.test', 'body' => '¿Sirve también para la micro empresa?', 'consent' => true])->assertCreated();
    $this->assertMatchesOpenApi($posted, 'post', '/public/articles/{slug}/comments', 201);
    $invalid = wsPublic('POST', '/articles/cierre-de-planilla/comments', ['author_name' => 'M', 'body' => '', 'consent' => true])->assertStatus(422);
    $this->assertMatchesOpenApi($invalid, 'post', '/public/articles/{slug}/comments', 422);

    $public = wsPublic('GET', '/articles/cierre-de-planilla/comments')->assertOk();
    $this->assertMatchesOpenApi($public, 'get', '/public/articles/{slug}/comments', 200);
    expect($public->json('data'))->toBe([]);

    $admin = wsEnrolled('moderacion@gestia.test', 'superadmin');
    $queue = wsConsole($admin, 'GET', '/web-comments?filter[status]=pending')->assertOk();
    $this->assertMatchesOpenApi($queue, 'get', '/platform/web-comments', 200);
    $id = (string) $posted->json('data.id');
    $approved = wsConsole($admin, 'POST', '/web-comments/'.$id.'/approve')->assertOk();
    $this->assertMatchesOpenApi($approved, 'post', '/platform/web-comments/{id}/approve', 200);
    $shown = wsPublic('GET', '/articles/cierre-de-planilla/comments')->json('data');
    expect($shown)->toHaveCount(1)->and($shown[0])->not->toHaveKey('author_email');

    $twice = wsConsole($admin, 'POST', '/web-comments/'.$id.'/approve')->assertStatus(409);
    $this->assertMatchesOpenApi($twice, 'post', '/platform/web-comments/{id}/approve', 409);
    $this->assertMatchesOpenApi(wsConsole($admin, 'POST', '/web-comments/'.$id.'/reject')->assertOk(), 'post', '/platform/web-comments/{id}/reject', 200);
    expect(wsPublic('GET', '/articles/cierre-de-planilla/comments')->json('data'))->toBe([]);

    $support = wsEnrolled('soporte-moderacion@gestia.test', 'support');
    $this->assertMatchesOpenApi(wsConsole($support, 'POST', '/web-comments/'.$id.'/approve')->assertForbidden(), 'post', '/platform/web-comments/{id}/approve', 403);
});

test('WEB-13 · seguimiento de leads con responsable, estados por acción e historial', function (): void {
    wsPublic('POST', '/leads', ['kind' => 'contact', 'full_name' => 'Rosa Quispe', 'email' => 'rosa@empresa.test', 'company_name' => 'Andina SAC', 'consent' => true, 'consent_purpose' => 'Contacto comercial'])->assertCreated();
    $id = (string) DB::table('web_leads')->where('email', 'rosa@empresa.test')->value('id');
    $admin = wsEnrolled('ventas@gestia.test', 'superadmin');
    $seller = (string) PlatformUser::query()->where('email', 'ventas@gestia.test')->value('id');

    $assigned = wsConsole($admin, 'POST', '/web-leads/'.$id.'/assign', ['platform_user_id' => $seller, 'note' => 'Lo tomo yo'])->assertOk();
    $this->assertMatchesOpenApi($assigned, 'post', '/platform/web-leads/{id}/assign', 200);
    expect($assigned->json('data.assigned_platform_user_id'))->toBe($seller)->and($assigned->json('data.status'))->toBe('new');
    $bad = wsConsole($admin, 'POST', '/web-leads/'.$id.'/assign', ['platform_user_id' => (string) Str::uuid()])->assertStatus(422);
    $this->assertMatchesOpenApi($bad, 'post', '/platform/web-leads/{id}/assign', 422);

    $this->assertMatchesOpenApi(wsConsole($admin, 'POST', '/web-leads/'.$id.'/contact', ['note' => 'Llamada inicial'])->assertOk(), 'post', '/platform/web-leads/{id}/contact', 200);
    $this->assertMatchesOpenApi(wsConsole($admin, 'POST', '/web-leads/'.$id.'/qualify')->assertOk(), 'post', '/platform/web-leads/{id}/qualify', 200);
    $back = wsConsole($admin, 'POST', '/web-leads/'.$id.'/contact')->assertStatus(409);
    $this->assertMatchesOpenApi($back, 'post', '/platform/web-leads/{id}/contact', 409);
    $converted = wsConsole($admin, 'POST', '/web-leads/'.$id.'/convert')->assertOk();
    $this->assertMatchesOpenApi($converted, 'post', '/platform/web-leads/{id}/convert', 200);
    expect($converted->json('data.allowed_actions'))->toBe([]);

    $notes = wsConsole($admin, 'PATCH', '/web-leads/'.$id, ['notes' => 'Firmó el plan Esencial', 'status' => 'new'])->assertOk();
    $this->assertMatchesOpenApi($notes, 'patch', '/platform/web-leads/{id}', 200);
    expect($notes->json('data.notes'))->toBe('Firmó el plan Esencial')->and($notes->json('data.status'))->toBe('converted');

    $events = wsConsole($admin, 'GET', '/web-leads/'.$id.'/events')->assertOk();
    $this->assertMatchesOpenApi($events, 'get', '/platform/web-leads/{id}/events', 200);
    expect(collect($events->json('data'))->pluck('action')->all())->toBe(['note', 'convert', 'qualify', 'contact', 'assign'])
        ->and($events->json('data.4.assigned_name'))->toBe('Consola superadmin');

    $other = DB::table('web_leads')->insertGetId(['kind' => 'contact', 'email' => 'otro@x.test', 'consent_purpose' => 'Contacto', 'consent_at' => now()]);
    $this->assertMatchesOpenApi(wsConsole($admin, 'POST', '/web-leads/'.$other.'/discard')->assertOk(), 'post', '/platform/web-leads/{id}/discard', 200);
    $this->assertMatchesOpenApi(wsConsole($admin, 'POST', '/web-leads/'.$other.'/reopen')->assertOk(), 'post', '/platform/web-leads/{id}/reopen', 200);

    $support = wsEnrolled('soporte-ventas@gestia.test', 'support');
    $this->assertMatchesOpenApi(wsConsole($support, 'POST', '/web-leads/'.$id.'/assign', ['platform_user_id' => null])->assertForbidden(), 'post', '/platform/web-leads/{id}/assign', 403);
});

test('WEB-13 · prueba social solo con el permiso del cliente y resumen del sitio', function (): void {
    $admin = wsEnrolled('marca@gestia.test', 'superadmin');
    $created = wsConsole($admin, 'POST', '/web-testimonials', ['kind' => 'testimonial', 'client_name' => 'Textiles Andinos', 'quote' => 'Cerramos la planilla en la mitad del tiempo.', 'author_name' => 'Carla Ríos', 'author_role' => 'Jefa de RR. HH.', 'locale' => 'es'])->assertCreated();
    $this->assertMatchesOpenApi($created, 'post', '/platform/web-testimonials', 201);
    $id = (string) $created->json('data.id');
    $this->assertMatchesOpenApi(wsConsole($admin, 'POST', '/web-testimonials', ['kind' => 'figure', 'client_name' => 'X'])->assertStatus(422), 'post', '/platform/web-testimonials', 422);

    $blocked = wsConsole($admin, 'POST', '/web-testimonials/'.$id.'/publish')->assertStatus(409);
    $this->assertMatchesOpenApi($blocked, 'post', '/platform/web-testimonials/{id}/publish', 409);
    expect($blocked->json('error.code'))->toBe('permission_required');

    $permitted = wsConsole($admin, 'POST', '/web-testimonials/'.$id.'/confirm-permission', ['permission_note' => 'Autorizó por correo el 3/12/2026'])->assertOk();
    $this->assertMatchesOpenApi($permitted, 'post', '/platform/web-testimonials/{id}/confirm-permission', 200);
    $published = wsConsole($admin, 'POST', '/web-testimonials/'.$id.'/publish')->assertOk();
    $this->assertMatchesOpenApi($published, 'post', '/platform/web-testimonials/{id}/publish', 200);

    // Apagada la prueba social, el sitio no recibe nada.
    $this->assertMatchesOpenApi(wsPublic('GET', '/testimonials?locale=es')->assertOk(), 'get', '/public/testimonials', 200);
    expect(wsPublic('GET', '/testimonials?locale=es')->json('data'))->toBe([]);
    wsConsole($admin, 'PATCH', '/web-settings', ['social_proof' => ['enabled' => true]])->assertOk();
    expect(wsPublic('GET', '/testimonials?locale=es')->json('data.0.client_name'))->toBe('Textiles Andinos');

    // Cambiar la cita retira el permiso y lo despublica.
    $edited = wsConsole($admin, 'PATCH', '/web-testimonials/'.$id, ['quote' => 'Ahora cerramos la planilla en un día.'])->assertOk();
    $this->assertMatchesOpenApi($edited, 'patch', '/platform/web-testimonials/{id}', 200);
    expect($edited->json('data.permission_confirmed'))->toBeFalse()->and($edited->json('data.status'))->toBe('draft')
        ->and(wsPublic('GET', '/testimonials?locale=es')->json('data'))->toBe([]);
    $this->assertMatchesOpenApi(wsConsole($admin, 'POST', '/web-testimonials/'.$id.'/archive')->assertOk(), 'post', '/platform/web-testimonials/{id}/archive', 200);
    $this->assertMatchesOpenApi(wsConsole($admin, 'GET', '/web-testimonials')->assertOk(), 'get', '/platform/web-testimonials', 200);

    $metrics = wsConsole($admin, 'GET', '/web-metrics?from=2026-01-01&to=2026-12-31')->assertOk();
    $this->assertMatchesOpenApi($metrics, 'get', '/platform/web-metrics', 200);
    expect($metrics->json('data'))->toHaveKeys(['leads', 'signups', 'demos', 'waitlist', 'newsletter', 'chatbot', 'complaints', 'comments_pending']);
    $badRange = wsConsole($admin, 'GET', '/web-metrics?from=2026-12-31&to=2026-01-01')->assertStatus(422);
    $this->assertMatchesOpenApi($badRange, 'get', '/platform/web-metrics', 422);

    $readonly = wsEnrolled('lectura-marca@gestia.test', 'readonly');
    $this->assertMatchesOpenApi(wsConsole($readonly, 'POST', '/web-testimonials', ['kind' => 'logo', 'client_name' => 'X', 'logo_url' => '/x.png'])->assertForbidden(), 'post', '/platform/web-testimonials', 403);
});

test('WEB-10 · chatbot con contenido público, fuentes citadas, derivación y retención', function (): void {
    $first = wsPublic('POST', '/chat/messages', ['message' => '¿Puedo hacer una prueba gratis antes de contratar?', 'locale' => 'es', 'source_page' => '/es'])->assertOk();
    $this->assertMatchesOpenApi($first, 'post', '/public/chat/messages', 200);
    $ref = (string) $first->json('data.session_ref');
    expect($ref)->not->toBe('')
        ->and(collect($first->json('data.reply.citations'))->pluck('id'))->toContain('faq:prueba')
        ->and($first->json('data.reply.explanation'))->not->toBe('')
        ->and($first->json('data.handoff'))->toBe('sales');
    $session = DB::table('web_chat_sessions')->where('visitor_ref', hash('sha256', $ref))->first();
    expect($session)->not->toBeNull()->and((int) $session->input_tokens)->toBeGreaterThan(0)
        ->and(DB::table('web_chat_sessions')->where('visitor_ref', $ref)->exists())->toBeFalse();

    // Sin contenido que responda: deriva al formulario y no llama al modelo.
    $unknown = wsPublic('POST', '/chat/messages', ['message' => 'zzzz qqqq', 'session_ref' => $ref, 'locale' => 'es'])->assertOk();
    expect($unknown->json('data.handoff'))->toBe('lead')->and($unknown->json('data.quick_replies.0.kind'))->toBe('lead')
        ->and($unknown->json('data.session_ref'))->toBe($ref);
    expect((int) DB::table('web_chat_sessions')->where('id', $session->id)->value('message_count'))->toBe(2);

    // Nunca un monto que no esté en el catálogo publicado.
    app(FakeAiProvider::class)->respondWith(fn ($prompt) => new AiCompletion('El plan cuesta S/ 9 999 al mes.', 'Fuente: catálogo.', [$prompt->sources[0]['id']], 5, 5, 'fake'));
    $price = wsPublic('POST', '/chat/messages', ['message' => '¿Puedo probar gratis?', 'locale' => 'es'])->assertOk();
    expect($price->json('data.reply.text'))->toContain('/precios')->not->toContain('9 999');
    app(FakeAiProvider::class)->respondWith(null);

    $invalid = wsPublic('POST', '/chat/messages', ['message' => ''])->assertStatus(422);
    $this->assertMatchesOpenApi($invalid, 'post', '/public/chat/messages', 422);

    // Tope de mensajes por conversación y chatbot apagado.
    config(['platform.settings' => array_merge((array) config('platform.settings'), ['web.chatbot' => ['enabled' => true, 'max_messages_per_session' => 2, 'retention_days' => 30]])]);
    $limit = wsPublic('POST', '/chat/messages', ['message' => '¿Puedo probar gratis?', 'session_ref' => $ref])->assertStatus(409);
    $this->assertMatchesOpenApi($limit, 'post', '/public/chat/messages', 409);
    expect($limit->json('error.code'))->toBe('chat_limit');
    $admin = wsEnrolled('chat@gestia.test', 'superadmin');
    wsConsole($admin, 'PATCH', '/web-settings', ['chatbot' => ['enabled' => false]])->assertOk();
    expect(wsPublic('POST', '/chat/messages', ['message' => 'Hola'])->assertStatus(409)->json('error.code'))->toBe('chat_disabled');

    $list = wsConsole($admin, 'GET', '/web-chat-sessions')->assertOk();
    $this->assertMatchesOpenApi($list, 'get', '/platform/web-chat-sessions', 200);
    $one = wsConsole($admin, 'GET', '/web-chat-sessions/'.$session->id)->assertOk();
    $this->assertMatchesOpenApi($one, 'get', '/platform/web-chat-sessions/{id}', 200);
    expect($one->json('data.transcript'))->toHaveCount(4);
    $support = wsEnrolled('soporte-chat@gestia.test', 'support');
    $this->assertMatchesOpenApi(wsConsole($support, 'GET', '/web-chat-sessions')->assertForbidden(), 'get', '/platform/web-chat-sessions', 403);

    // Retención: la tarea diaria borra las conversaciones vencidas.
    DB::table('web_chat_sessions')->where('id', $session->id)->update(['delete_after_on' => LocalDate::today()->subDay()->toDateString()]);
    $this->artisan('web:run --purge')->assertSuccessful();
    expect(DB::table('web_chat_sessions')->where('id', $session->id)->exists())->toBeFalse();
});

test('WEB-8 a WEB-13 · nada responde desde el host de una organización', function (): void {
    DB::table('tenants')->insertOrIgnore(['id' => WS_TENANT, 'slug' => 'ws-andes', 'name' => 'Andes Sitio', 'status' => 'active', 'country_code' => 'PE', 'default_currency' => 'PEN']);
    $admin = wsEnrolled('frontera@gestia.test', 'superadmin');
    TenancyScope::clear();
    foreach ([['GET', '/api/v1/public/site-settings'], ['POST', '/api/v1/public/complaints'], ['POST', '/api/v1/public/chat/messages'], ['GET', '/api/v1/public/testimonials']] as [$method, $path]) {
        test()->flushHeaders()->withHeaders(['X-Tenant-Id' => WS_TENANT])->json($method, $path, [])->assertNotFound();
    }
    app('auth')->forgetGuards();
    $console = test()->flushHeaders()->withCredentials()->withUnencryptedCookie('gestia_console_session', $admin)
        ->withHeaders(['X-Tenant-Id' => WS_TENANT, 'X-XSRF-TOKEN' => hash_hmac('sha256', 'console-xsrf|'.$admin, (string) config('app.key'))])
        ->getJson('/api/v1/platform/web-complaints');
    expect($console->status())->toBeIn([401, 404])->and($console->json('data'))->toBeNull();
});
