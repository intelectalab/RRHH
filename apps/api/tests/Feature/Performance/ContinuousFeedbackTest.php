<?php

/**
 * FBK-3 · Feedback continuo: pedir (en Pendientes), dar con visibilidad (RN-FBK-02), anonimato solo si la política lo
 * permite, vínculo con competencia u objetivo, declinar con motivo e indicadores de uso sin contenido (RN-FBK-05).
 */

use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Tenancy\TenancyScope;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Support\AttendanceFixtures as F;

uses(DatabaseTransactions::class);

const CFB_TENANT = 'aaaaaaaa-0f3c-4000-8000-00000000000a';
const CFB_OTHER = 'bbbbbbbb-0f3c-4000-8000-00000000000b';

beforeEach(function (): void {
    if (DB::getDriverName() !== 'pgsql') {
        test()->markTestSkipped('Requiere PostgreSQL.');
    }
    $this->travelTo(CarbonImmutable::parse('2027-02-01 09:00:00'));
    Storage::fake('s3');
    TenancyScope::clear();
    F::tenant(CFB_TENANT, 'cfb-org');
    F::tenant(CFB_OTHER, 'cfb-otra');
    $this->org = F::organization(CFB_TENANT);
    $this->hr = F::user(CFB_TENANT, 'rrhh');
    $this->boss = F::user(CFB_TENANT, 'manager', $this->org['bossPerson']);
    $this->employee = F::user(CFB_TENANT, 'empleado', $this->org['person']);
    $this->other = F::user(CFB_OTHER, 'admin_empresa');
});

afterEach(fn () => TenancyScope::clear());

/** @param array<string, mixed> $body */
function cfb($user, string $method, string $path, array $body = []): TestResponse
{
    return F::call($user, (string) $user->tenant_id, $method, $path, $body);
}

test('FBK-3 · pedir y dar feedback con visibilidad: el receptor sabe quién lo dio, el jefe ve lo suyo y lo privado no sale', function (): void {
    $competency = TenancyScope::runAs(CFB_TENANT, fn (): string => (string) DB::table('competencies')->insertGetId(['tenant_id' => CFB_TENANT, 'name' => 'Comunicación', 'code' => 'COM', 'kind' => 'core']));

    // La colaboradora pide feedback sobre sí misma; no puede pedirlo sobre su jefe ni a sí misma.
    $this->assertMatchesOpenApi(cfb($this->employee, 'POST', '/feedback-requests', ['asked_user_id' => $this->hr->id, 'about_employment_id' => $this->org['bossEmployment'], 'question' => '¿Cómo lo ves?']), 'post', '/feedback-requests', 403);
    $this->assertMatchesOpenApi(cfb($this->employee, 'POST', '/feedback-requests', ['asked_user_id' => $this->employee->id, 'question' => '¿Yo?']), 'post', '/feedback-requests', 422);
    $asked = cfb($this->employee, 'POST', '/feedback-requests', ['asked_user_id' => $this->hr->id, 'question' => '¿Cómo me fue en la presentación?', 'competency_id' => $competency, 'due_on' => '2027-02-10']);
    $this->assertMatchesOpenApi($asked, 'post', '/feedback-requests', 201);
    $requestId = (string) $asked->json('data.id');
    expect($asked->json('data'))->toMatchArray(['about_employment_id' => $this->org['employment'], 'status' => 'pending']);

    // Aparece en Pendientes de quien debe responder, con aviso.
    $inbox = cfb($this->hr, 'GET', '/inbox')->assertOk();
    expect(collect($inbox->json('data.items'))->where('kind', 'feedback_request')->pluck('id')->all())->toContain($requestId);
    $received = cfb($this->hr, 'GET', '/feedback-requests?filter[box]=received');
    $this->assertMatchesOpenApi($received, 'get', '/feedback-requests', 200);
    expect($received->json('data.0.allowed_actions'))->toBe(['answer', 'decline']);

    // Responde: el vínculo con la competencia viene de la solicitud; la receptora sabe quién lo dio.
    $this->assertMatchesOpenApi(cfb($this->hr, 'POST', '/feedback', ['kind' => 'praise']), 'post', '/feedback', 422);
    $given = cfb($this->hr, 'POST', '/feedback', ['feedback_request_id' => $requestId, 'kind' => 'praise', 'content' => 'Clara y bien preparada.', 'visibility' => 'recipient_and_manager']);
    $this->assertMatchesOpenApi($given, 'post', '/feedback', 201);
    $praise = (string) $given->json('data.id');
    expect($given->json('data'))->toMatchArray(['competency_id' => $competency, 'competency_name' => 'Comunicación', 'about_employment_id' => $this->org['employment']]);
    $this->assertMatchesOpenApi(cfb($this->hr, 'POST', '/feedback', ['feedback_request_id' => $requestId, 'kind' => 'praise', 'content' => 'Otra vez']), 'post', '/feedback', 409);

    $managerOnly = (string) cfb($this->hr, 'POST', '/feedback', ['about_employment_id' => $this->org['employment'], 'kind' => 'constructive', 'content' => 'Debe delegar más.', 'visibility' => 'manager_only'])->assertCreated()->json('data.id');
    $private = (string) cfb($this->hr, 'POST', '/feedback', ['about_employment_id' => $this->org['employment'], 'kind' => 'note', 'content' => 'Nota para mí.', 'visibility' => 'private'])->assertCreated()->json('data.id');
    $this->assertMatchesOpenApi(cfb($this->employee, 'POST', '/feedback', ['about_employment_id' => $this->org['employment'], 'kind' => 'note', 'content' => 'A mí misma']), 'post', '/feedback', 422);

    $mine = cfb($this->employee, 'GET', '/feedback');
    $this->assertMatchesOpenApi($mine, 'get', '/feedback', 200);
    expect(array_column($mine->json('data'), 'id'))->toBe([$praise])->and($mine->json('data.0.author_name'))->toBe($this->hr->display_name);
    $this->assertMatchesOpenApi(cfb($this->employee, 'GET', "/feedback/{$praise}"), 'get', '/feedback/{id}', 200);
    $this->assertMatchesOpenApi(cfb($this->employee, 'GET', "/feedback/{$managerOnly}"), 'get', '/feedback/{id}', 404);
    $this->assertMatchesOpenApi(cfb($this->employee, 'GET', "/feedback/{$private}"), 'get', '/feedback/{id}', 404);
    $team = cfb($this->boss, 'GET', '/feedback?filter[box]=team')->assertOk();
    expect(array_column($team->json('data'), 'id'))->toEqualCanonicalizing([$praise, $managerOnly]);
    cfb($this->boss, 'GET', "/feedback/{$private}")->assertNotFound();
    expect(array_column(cfb($this->hr, 'GET', '/feedback?filter[box]=given')->json('data'), 'id'))->toEqualCanonicalizing([$praise, $managerOnly, $private]);
    $this->assertMatchesOpenApi(cfb($this->hr, 'GET', '/feedback?filter[box]=todo'), 'get', '/feedback', 400);

    TenancyScope::runAs(CFB_TENANT, function () use ($requestId, $praise): void {
        expect(DB::table('feedback_requests')->where('id', $requestId)->value('status'))->toBe('answered')
            ->and(DB::table('notifications')->where('category', 'feedback.requested')->where('recipient_user_id', $this->hr->id)->where('subject_id', $requestId)->count())->toBe(1)
            ->and(DB::table('notifications')->where('category', 'feedback.received')->where('recipient_user_id', $this->employee->id)->where('subject_id', $praise)->count())->toBe(1)
            ->and(DB::table('outbox_events')->where('event_type', DomainEventTypes::FEEDBACK_GIVEN)->where('aggregate_id', $praise)->count())->toBe(1);
    });

    // Aislamiento y módulo apagado.
    $this->assertMatchesOpenApi(cfb($this->other, 'GET', "/feedback/{$praise}"), 'get', '/feedback/{id}', 404);
    TenancyScope::runAs(CFB_TENANT, fn () => DB::table('tenant_modules')->where('module_code', 'performance')->update(['status' => 'inactive']));
    $off = cfb($this->employee, 'GET', '/feedback');
    $this->assertMatchesOpenApi($off, 'get', '/feedback', 403);
    expect($off->json('error.code'))->toBe('module_not_enabled');
});

test('FBK-3 · anonimato solo con la política activa, declinar con motivo e indicadores de uso sin contenido', function (): void {
    $body = ['about_employment_id' => $this->org['employment'], 'kind' => 'constructive', 'content' => 'Llega tarde a las reuniones.', 'is_anonymous' => true];
    expect(cfb($this->hr, 'POST', '/feedback', $body)->assertUnprocessable()->json('error.details.0.field'))->toBe('is_anonymous');
    TenancyScope::runAs(CFB_TENANT, fn () => DB::table('tenant_settings')->insert(['tenant_id' => CFB_TENANT, 'parameter_code' => 'desempeno.feedback_anonimo', 'scope_kind' => 'organization', 'value' => 'true', 'valid_from' => '2020-01-01']));
    $anon = (string) cfb($this->hr, 'POST', '/feedback', $body)->assertCreated()->json('data.id');
    expect(cfb($this->employee, 'GET', "/feedback/{$anon}")->json('data'))->toMatchArray(['author_name' => null, 'is_anonymous' => true])
        ->and(cfb($this->hr, 'GET', "/feedback/{$anon}")->json('data.author_name'))->toBe($this->hr->display_name);

    // Declinar: solo quien recibió la solicitud, con motivo, una vez.
    $rid = (string) cfb($this->boss, 'POST', '/feedback-requests', ['asked_user_id' => $this->hr->id, 'about_employment_id' => $this->org['employment'], 'question' => '¿Cómo trabaja con tu equipo?'])->assertCreated()->json('data.id');
    $path = "/feedback-requests/{$rid}/decline";
    $this->assertMatchesOpenApi(cfb($this->boss, 'POST', $path, ['reason' => 'Yo no']), 'post', '/feedback-requests/{id}/decline', 403);
    $this->assertMatchesOpenApi(cfb($this->hr, 'POST', $path, []), 'post', '/feedback-requests/{id}/decline', 422);
    $declined = cfb($this->hr, 'POST', $path, ['reason' => 'No trabajo con esa persona.']);
    $this->assertMatchesOpenApi($declined, 'post', '/feedback-requests/{id}/decline', 200);
    expect($declined->json('data.status'))->toBe('declined');
    $this->assertMatchesOpenApi(cfb($this->hr, 'POST', $path, ['reason' => 'Otra vez']), 'post', '/feedback-requests/{id}/decline', 409);
    $this->assertMatchesOpenApi(cfb($this->other, 'POST', $path, ['reason' => 'Ajeno']), 'post', '/feedback-requests/{id}/decline', 404);
    expect(array_column(cfb($this->boss, 'GET', '/feedback-requests?filter[box]=sent')->json('data'), 'decline_reason'))->toBe(['No trabajo con esa persona.']);

    // RN-FBK-05: RRHH ve frecuencia y cumplimiento, nunca contenido; sin el permiso, 403.
    $usage = cfb($this->hr, 'GET', '/conversation-usage');
    $this->assertMatchesOpenApi($usage, 'get', '/conversation-usage', 200);
    expect($usage->json('data.feedback_by_kind.constructive'))->toBe(1)->and($usage->json('data.requests_pending'))->toBe(0)
        ->and(json_encode($usage->json('data')))->not->toContain('Llega tarde');
    $this->assertMatchesOpenApi(cfb($this->employee, 'GET', '/conversation-usage'), 'get', '/conversation-usage', 403);
    $this->assertMatchesOpenApi(cfb($this->hr, 'GET', '/conversation-usage?since=ayer'), 'get', '/conversation-usage', 422);
});
