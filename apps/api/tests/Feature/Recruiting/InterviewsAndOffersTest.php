<?php

/**
 * ENT-1 a ENT-6 · Agenda de entrevistas con choques y respuesta del candidato, formularios por etapa, evaluación
 * independiente y consolidada, oferta desde plantilla con banda, flujo ME-07, enlace seguro con evidencia y
 * contratación hacia el pre-ingreso. Caso feliz, permiso, módulo apagado, 422, aislamiento, transiciones inválidas y
 * contrato.
 */

use App\Modules\CoreHR\Infrastructure\Models\Person;
use App\Modules\Identity\Infrastructure\Models\Role;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Organization\Infrastructure\Models\LegalEntity;
use App\Modules\Recruiting\Infrastructure\Subscribers\SendRecruitingMessages;
use App\Modules\Recruiting\Infrastructure\Subscribers\SyncInterviewCalendar;
use App\Shared\Integrations\Fake\FakeCalendarAdapter;
use App\Shared\Integrations\Fake\FakeEmailAdapter;
use App\Shared\Integrations\IntegrationManager;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\Models\OutboxEvent;
use App\Shared\Permissions\ModuleGate;
use App\Shared\Permissions\PermissionResolver;
use App\Shared\Security\FieldCipher;
use App\Shared\Tenancy\TenancyScope;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\IdentityFixtures;

uses(DatabaseTransactions::class);

const ENT_TENANT = 'aaaaaaaa-0e27-4000-8000-00000000000a';
const ENT_OTHER = 'bbbbbbbb-0e27-4000-8000-00000000000b';

beforeEach(function (): void {
    if (DB::getDriverName() !== 'pgsql') {
        test()->markTestSkipped('Requiere PostgreSQL.');
    }
    $this->travelTo(CarbonImmutable::parse('2026-12-09 09:00:00'));
    TenancyScope::clear();
    foreach ([ENT_TENANT => 'ent-org', ENT_OTHER => 'ent-otra'] as $id => $slug) {
        DB::table('tenants')->insertOrIgnore(['id' => $id, 'slug' => $slug, 'name' => 'Grupo '.$slug, 'status' => 'active', 'country_code' => 'PE', 'default_currency' => 'PEN']);
        DB::select('SELECT seed_tenant_defaults(?)', [$id]);
        TenancyScope::runAs($id, fn () => IdentityFixtures::enableAllModules());
    }
    $this->admin = entUser(ENT_TENANT, 'admin_empresa', 'Ana Admin');
    $this->recruiter = entUser(ENT_TENANT, 'recruiter', 'Rosa Reclutadora');
    $this->recruiter2 = entUser(ENT_TENANT, 'recruiter', 'Raúl Reclutador');
    $this->employee = entUser(ENT_TENANT, 'empleado', 'Eva Empleada');
    $this->other = entUser(ENT_OTHER, 'admin_empresa', 'Otra Admin');
    TenancyScope::runAs(ENT_TENANT, function (): void {
        $this->entity = LegalEntity::factory()->create(['trade_name' => 'Andes Servicios'])->id;
        $this->requisition = entRequisition($this->entity);
        $this->application = entApplication($this->requisition, 'Lucía', 'Ramos Quispe', 'lucia.ramos@example.com');
        $this->contractType = (string) DB::table('contract_types')->insertGetId(['tenant_id' => ENT_TENANT, 'code' => 'IND-'.Str::random(4), 'name' => 'Plazo indeterminado', 'category' => 'indefinite']);
        $this->offerTemplate = entOfferTemplate('Estimada {{oferta.nombre}}: {{empresa.nombre_comercial}} le ofrece el puesto de {{oferta.cargo}} con un sueldo de {{oferta.salario}} desde el {{oferta.fecha_ingreso}}. Responda hasta el {{oferta.vencimiento}}.');
    });
    $this->mail = new FakeEmailAdapter;
    $this->calendar = new FakeCalendarAdapter;
    app(IntegrationManager::class)->setEmailAdapter($this->mail);
    app(IntegrationManager::class)->setCalendarAdapter($this->calendar);
});

afterEach(fn () => TenancyScope::clear());

function entUser(string $tenant, string $role, string $name): User
{
    return TenancyScope::runAs($tenant, function () use ($role, $name): User {
        $u = User::factory()->create(['display_name' => $name, 'email' => Str::slug($name).'@andes.pe']);
        $u->roleAssignments()->create(['role_id' => Role::query()->where('system_role_code', $role)->value('id')]);

        return $u;
    });
}

function entRequisition(string $entity, int $openings = 1): string
{
    return (string) DB::table('job_requisitions')->insertGetId(['tenant_id' => ENT_TENANT, 'code' => 'VAC-'.Str::upper(Str::random(5)), 'title' => 'Analista de planillas',
        'legal_entity_id' => $entity, 'status' => 'open', 'openings' => $openings, 'salary_min' => '3000.00', 'salary_max' => '3800.00', 'currency' => 'PEN']);
}

function entApplication(string $requisition, string $first, string $last, string $email): string
{
    $candidate = (string) DB::table('candidates')->insertGetId(['tenant_id' => ENT_TENANT, 'first_names' => $first, 'surnames' => $last, 'email' => $email, 'source' => 'manual']);

    return (string) DB::table('applications')->insertGetId(['tenant_id' => ENT_TENANT, 'candidate_id' => $candidate, 'job_requisition_id' => $requisition, 'status' => 'active']);
}

function entOfferTemplate(string $body): string
{
    $category = (string) DB::table('document_categories')->insertGetId(['tenant_id' => ENT_TENANT, 'code' => 'OFR-'.Str::random(4), 'name' => 'Ofertas']);
    $id = (string) DB::table('document_templates')->insertGetId(['tenant_id' => ENT_TENANT, 'code' => 'OFERTA-'.Str::random(4), 'name' => 'Carta oferta',
        'kind' => 'offer', 'status' => 'active', 'document_category_id' => $category]);
    $version = (string) DB::table('document_template_versions')->insertGetId(['tenant_id' => ENT_TENANT, 'document_template_id' => $id, 'version' => 1, 'body' => $body, 'published_at' => now()]);
    DB::table('document_templates')->where('id', $id)->update(['current_version_id' => $version]);

    return $id;
}

/** @param array<string, mixed> $body */
function entCall(?User $user, string $method, string $path, array $body = [], string $tenant = ENT_TENANT): TestResponse
{
    TenancyScope::clear();
    app('auth')->forgetGuards();
    app(PermissionResolver::class)->forget();
    app(ModuleGate::class)->forget();
    test()->flushHeaders();
    $req = test()->withHeaders(['X-Tenant-Id' => $user?->tenant_id ?? $tenant, 'Idempotency-Key' => (string) Str::uuid(), 'Accept' => 'application/json']);
    if ($user !== null) {
        $req = $req->actingAs($user, 'ayni');
    }

    return $req->json($method, '/api/v1'.$path, $body);
}

/** Último enlace del candidato que salió en un evento (token cifrado). */
function entToken(string $eventType, string $aggregateId): string
{
    $event = TenancyScope::runAs(ENT_TENANT, fn () => OutboxEvent::query()->where('event_type', $eventType)->where('aggregate_id', $aggregateId)->orderByDesc('created_at')->orderByDesc('id')->first());

    return Crypt::decryptString((string) $event->payload['token_enc']);
}

function entDispatch(string $type, object $handler): void
{
    TenancyScope::runAs(ENT_TENANT, function () use ($type, $handler): void {
        foreach (OutboxEvent::query()->where('event_type', $type)->get() as $e) {
            $handler->handle($e);
        }
    });
}

/** @return array<string, mixed> */
function entInterviewBody(object $t, array $extra = []): array
{
    return array_merge(['application_id' => $t->application, 'kind' => 'hr', 'mode' => 'video', 'starts_at' => '2026-12-10T15:00:00Z', 'ends_at' => '2026-12-10T16:00:00Z',
        'meeting_url' => 'https://meet.example.com/abc', 'interviewer_ids' => [$t->recruiter->id, $t->recruiter2->id]], $extra);
}

/** @return array<string, mixed> */
function entTemplateBody(array $extra = []): array
{
    return array_merge(['name' => 'Entrevista de RR.HH.', 'guide' => 'Abrir con la trayectoria del candidato.', 'scale_min' => 1, 'scale_max' => 5,
        'criteria' => [['name' => 'Comunicación', 'weight' => 1, 'questions' => ['Cuéntame de un conflicto que resolviste.']], ['name' => 'Conocimiento de planillas', 'weight' => 2]]], $extra);
}

test('ENT-1 · se agenda con invitación .ics, se detectan choques y el candidato confirma o pide reprogramar desde su enlace', function (): void {
    $created = entCall($this->recruiter, 'POST', '/interviews', entInterviewBody($this));
    $created->assertCreated();
    $this->assertMatchesOpenApi($created, 'post', '/interviews', 201);
    $id = (string) $created->json('data.id');
    expect($created->json('data'))->toMatchArray(['status' => 'scheduled', 'candidate_name' => 'Lucía Ramos Quispe', 'candidate_response' => 'pending', 'reschedule_count' => 0])
        ->and($created->json('data.interviewer_ids'))->toBe([$this->recruiter->id, $this->recruiter2->id])
        ->and($created->json('data.interviewers.0.role'))->toBe('lead');

    // Invitación por correo con archivo de calendario y evento en el calendario externo (por outbox).
    entDispatch(DomainEventTypes::INTERVIEW_SCHEDULED, app(SendRecruitingMessages::class));
    entDispatch(DomainEventTypes::INTERVIEW_SCHEDULED, app(SyncInterviewCalendar::class));
    $sent = collect($this->mail->getSent());
    expect($sent->pluck('to')->all())->toContain('lucia.ramos@example.com', 'rosa-reclutadora@andes.pe', 'raul-reclutador@andes.pe');
    $ics = (string) $sent->firstWhere('to', 'lucia.ramos@example.com')['attachments']['entrevista.ics'];
    expect($ics)->toContain('BEGIN:VCALENDAR', 'DTSTART:20261210T150000Z', 'UID:interview-'.$id)
        ->and($sent->firstWhere('to', 'lucia.ramos@example.com')['body'])->toContain('/entrevista/')
        ->and($this->calendar->events)->toHaveCount(1);

    // RN-ENT-02 · El mismo entrevistador no puede estar en otra entrevista que se cruza.
    $other = TenancyScope::runAs(ENT_TENANT, fn () => entApplication($this->requisition, 'Mario', 'Soto Díaz', 'mario@example.com'));
    $clash = entCall($this->recruiter, 'POST', '/interviews', entInterviewBody($this, ['application_id' => $other, 'starts_at' => '2026-12-10T15:30:00Z', 'ends_at' => '2026-12-10T16:30:00Z', 'interviewer_ids' => [$this->recruiter2->id]]));
    $clash->assertStatus(409);
    $this->assertMatchesOpenApi($clash, 'post', '/interviews', 409);
    expect($clash->json('error.code'))->toBe('interviewer_conflict')
        ->and($clash->json('error.meta.conflicts.0'))->toMatchArray(['user_id' => $this->recruiter2->id, 'kind' => 'interview', 'reference_id' => $id]);
    entCall($this->recruiter, 'POST', '/interviews', entInterviewBody($this, ['application_id' => $other, 'starts_at' => '2026-12-10T16:00:00Z', 'ends_at' => '2026-12-10T17:00:00Z']))->assertCreated();

    // El candidato ve su entrevista y la confirma, sin cuenta.
    $token = entToken(DomainEventTypes::INTERVIEW_SCHEDULED, $id);
    $view = entCall(null, 'GET', "/public/interview-invitations/{$token}");
    $view->assertOk();
    $this->assertMatchesOpenApi($view, 'get', '/public/interview-invitations/{token}', 200);
    expect($view->json('data'))->toMatchArray(['company' => 'Andes Servicios', 'job_title' => 'Analista de planillas', 'mode' => 'video'])
        ->and($view->json('data.interviewers'))->toBe(['Raúl Reclutador', 'Rosa Reclutadora']);
    entCall(null, 'POST', "/public/interview-invitations/{$token}/reschedule-request", [])->assertStatus(422);
    $ask = entCall(null, 'POST', "/public/interview-invitations/{$token}/reschedule-request", ['note' => 'Puedo por la tarde del viernes.']);
    $ask->assertOk();
    $this->assertMatchesOpenApi($ask, 'post', '/public/interview-invitations/{token}/reschedule-request', 200);
    expect(entCall($this->recruiter, 'GET', "/interviews/{$id}")->json('data'))->toMatchArray(['candidate_response' => 'reschedule_requested', 'candidate_response_note' => 'Puedo por la tarde del viernes.']);

    // Reprogramar: nuevo horario, contador, enlace nuevo (el anterior deja de valer) y evento actualizado.
    $moved = entCall($this->recruiter, 'PATCH', "/interviews/{$id}", ['starts_at' => '2026-12-11T20:00:00Z', 'ends_at' => '2026-12-11T21:00:00Z']);
    $moved->assertOk();
    $this->assertMatchesOpenApi($moved, 'patch', '/interviews/{id}', 200);
    expect($moved->json('data'))->toMatchArray(['reschedule_count' => 1, 'candidate_response' => 'pending']);
    entCall(null, 'GET', "/public/interview-invitations/{$token}")->assertNotFound();
    $newToken = entToken(DomainEventTypes::INTERVIEW_RESCHEDULED, $id);
    $confirm = entCall(null, 'POST', "/public/interview-invitations/{$newToken}/confirm");
    $confirm->assertOk();
    $this->assertMatchesOpenApi($confirm, 'post', '/public/interview-invitations/{token}/confirm', 200);
    expect($confirm->json('data.response'))->toBe('confirmed');
    entDispatch(DomainEventTypes::INTERVIEW_RESCHEDULED, app(SyncInterviewCalendar::class));
    expect($this->calendar->events)->toHaveCount(1)->and(array_values($this->calendar->events)[0]['starts_at'])->toBe('2026-12-11T20:00:00+00:00');

    // Agenda: listado del equipo y del calendario por rango.
    $list = entCall($this->recruiter, 'GET', '/interviews?from=2026-12-11&to=2026-12-11');
    $list->assertOk();
    $this->assertMatchesOpenApi($list, 'get', '/interviews', 200);
    expect(collect($list->json('data'))->pluck('id')->all())->toBe([$id]);
});

test('ENT-1 · permiso, módulo apagado, datos inválidos, aislamiento y transiciones inválidas', function (): void {
    entCall($this->employee, 'POST', '/interviews', entInterviewBody($this))->assertForbidden();
    entCall($this->employee, 'GET', '/interviews')->assertForbidden();
    $bad = entCall($this->recruiter, 'POST', '/interviews', entInterviewBody($this, ['starts_at' => '2026-12-10T16:00:00Z', 'ends_at' => '2026-12-10T15:00:00Z', 'interviewer_ids' => []]));
    $bad->assertStatus(422);
    $this->assertMatchesOpenApi($bad, 'post', '/interviews', 422);
    expect(array_keys($bad->json('error.details') ?? $bad->json('errors') ?? []))->not->toBeEmpty();
    entCall($this->recruiter, 'POST', '/interviews', entInterviewBody($this, ['starts_at' => '2026-12-01T15:00:00Z', 'ends_at' => '2026-12-01T16:00:00Z']))->assertStatus(422);

    $id = (string) entCall($this->recruiter, 'POST', '/interviews', entInterviewBody($this))->assertCreated()->json('data.id');
    entCall($this->other, 'GET', "/interviews/{$id}")->assertNotFound();
    entCall($this->other, 'POST', "/interviews/{$id}/cancel", ['reason' => 'x'])->assertNotFound();
    expect(entCall($this->other, 'GET', '/interviews')->json('data'))->toBe([]);

    // Completar antes de empezar no procede; cancelar exige motivo; cancelada ya no se completa (409).
    expect(entCall($this->recruiter, 'POST', "/interviews/{$id}/complete")->assertStatus(422)->json('error.code'))->toBe('interview_not_started');
    entCall($this->recruiter, 'POST', "/interviews/{$id}/cancel")->assertStatus(422);
    $cancel = entCall($this->recruiter, 'POST', "/interviews/{$id}/cancel", ['reason' => 'La candidata aceptó otra oferta.']);
    $cancel->assertOk();
    $this->assertMatchesOpenApi($cancel, 'post', '/interviews/{id}/cancel', 200);
    $invalid = entCall($this->recruiter, 'POST', "/interviews/{$id}/no-show");
    $invalid->assertStatus(409);
    $this->assertMatchesOpenApi($invalid, 'post', '/interviews/{id}/no-show', 409);
    expect($invalid->json('error.code'))->toBe('invalid_transition');
    // La cancelación avisa a todos y retira el evento del calendario.
    entDispatch(DomainEventTypes::INTERVIEW_SCHEDULED, app(SyncInterviewCalendar::class));
    entDispatch(DomainEventTypes::INTERVIEW_CANCELLED, app(SyncInterviewCalendar::class));
    entDispatch(DomainEventTypes::INTERVIEW_CANCELLED, app(SendRecruitingMessages::class));
    expect($this->calendar->events)->toBe([])->and(collect($this->mail->getSent())->pluck('subject')->implode('|'))->toContain('cancelada');
    expect(TenancyScope::runAs(ENT_TENANT, fn () => DB::table('audit_events')->where('entity_id', $id)->where('action', 'interview.cancel')->exists()))->toBeTrue();

    IdentityFixtures::disableModule(ENT_TENANT, 'recruiting');
    expect(entCall($this->recruiter, 'GET', '/interviews')->assertForbidden()->json('error.code'))->toBe('module_not_enabled');
});

test('ENT-1 · P-13 · quien agenda elige a los entrevistadores por nombre sin administrar usuarios', function (): void {
    $path = '/interviewers';
    $res = entCall($this->recruiter, 'GET', $path.'?q=raúl');
    $this->assertMatchesOpenApi($res, 'get', $path, 200);
    expect($res->json('data'))->toHaveCount(1)
        ->and($res->json('data.0.id'))->toBe($this->recruiter2->id)
        ->and(array_keys($res->json('data.0')))->toBe(['id', 'name', 'employee_code']);

    // Una cuenta desactivada no se ofrece; un comodín se busca como texto.
    TenancyScope::runAs(ENT_TENANT, fn () => DB::table('users')->where('id', $this->recruiter2->id)->update(['status' => 'disabled']));
    expect(entCall($this->recruiter, 'GET', $path.'?q=raúl')->json('data'))->toBe([])
        ->and(entCall($this->recruiter, 'GET', $path.'?q=%25')->json('data'))->toBe([]);

    // Aislamiento, permiso, datos inválidos y módulo apagado.
    expect(collect(entCall($this->other, 'GET', $path)->json('data'))->pluck('name')->all())->not->toContain('Rosa Reclutadora');
    $this->assertMatchesOpenApi(entCall($this->employee, 'GET', $path), 'get', $path, 403);
    entCall($this->recruiter, 'GET', $path.'?q='.str_repeat('a', 101))->assertStatus(422);
    IdentityFixtures::disableModule(ENT_TENANT, 'recruiting');
    entCall($this->recruiter, 'GET', $path)->assertStatus(403)->assertJsonPath('error.code', 'module_not_enabled');
});

test('ENT-4 · P-13 · quien prepara la oferta elige la plantilla por nombre', function (): void {
    $path = '/offer-templates';
    TenancyScope::runAs(ENT_TENANT, fn () => DB::table('document_templates')->insert(['tenant_id' => ENT_TENANT, 'code' => 'OFERTA-INACTIVA', 'name' => 'Carta retirada', 'kind' => 'offer', 'status' => 'inactive']));
    $res = entCall($this->recruiter, 'GET', $path);
    $this->assertMatchesOpenApi($res, 'get', $path, 200);
    expect(collect($res->json('data'))->pluck('id')->all())->toContain($this->offerTemplate)
        ->and(collect($res->json('data'))->pluck('name')->all())->not->toContain('Carta retirada')
        ->and(array_keys($res->json('data.0')))->toBe(['id', 'name'])
        ->and(collect(entCall($this->other, 'GET', $path)->json('data'))->pluck('id')->all())->not->toContain($this->offerTemplate);
    $this->assertMatchesOpenApi(entCall($this->employee, 'GET', $path), 'get', $path, 403);
    IdentityFixtures::disableModule(ENT_TENANT, 'recruiting');
    entCall($this->recruiter, 'GET', $path)->assertStatus(403)->assertJsonPath('error.code', 'module_not_enabled');
});

test('ENT-2 · formularios versionados con competencias y uno distinto por etapa de la vacante', function (): void {
    $competency = TenancyScope::runAs(ENT_TENANT, fn () => (string) DB::table('competencies')->insertGetId(['tenant_id' => ENT_TENANT, 'code' => 'COM-'.Str::random(4), 'name' => 'Orientación al detalle']));
    $hr = entCall($this->recruiter, 'POST', '/scorecard-templates', entTemplateBody());
    $hr->assertCreated();
    $this->assertMatchesOpenApi($hr, 'post', '/scorecard-templates', 201);
    $hrId = (string) $hr->json('data.id');
    $tech = entCall($this->recruiter, 'POST', '/scorecard-templates', entTemplateBody(['name' => 'Entrevista técnica',
        'criteria' => [['name' => 'Cálculo de planilla', 'competency_id' => $competency, 'questions' => ['¿Cómo calculas la gratificación trunca?']]]]));
    $techId = (string) $tech->assertCreated()->json('data.id');
    expect($tech->json('data.criteria.0'))->toMatchArray(['competency_id' => $competency, 'competency_name' => 'Orientación al detalle', 'questions' => ['¿Cómo calculas la gratificación trunca?']]);
    entCall($this->recruiter, 'POST', '/scorecard-templates', entTemplateBody(['scale_min' => 5, 'scale_max' => 3]))->assertStatus(422);
    entCall($this->employee, 'GET', '/scorecard-templates')->assertForbidden();

    // Un borrador no se usa: hay que publicarlo. Publicado ya no se edita.
    entCall($this->recruiter, 'PUT', "/job-requisitions/{$this->requisition}/scorecards", ['stages' => ['hr' => $hrId]])->assertStatus(422);
    foreach ([$hrId, $techId] as $t) {
        $pub = entCall($this->recruiter, 'POST', "/scorecard-templates/{$t}/publish");
        $pub->assertOk();
    }
    $this->assertMatchesOpenApi($pub, 'post', '/scorecard-templates/{id}/publish', 200);
    expect(entCall($this->recruiter, 'PATCH', "/scorecard-templates/{$hrId}", ['name' => 'Otro'])->assertStatus(409)->json('error.code'))->toBe('not_editable');
    $again = entCall($this->recruiter, 'POST', "/scorecard-templates/{$hrId}/publish");
    $again->assertStatus(409);
    $this->assertMatchesOpenApi($again, 'post', '/scorecard-templates/{id}/publish', 409);

    // La vacante usa un formulario por etapa; al agendar sin elegir, se aplica el de esa etapa.
    $stages = entCall($this->recruiter, 'PUT', "/job-requisitions/{$this->requisition}/scorecards", ['stages' => ['hr' => $hrId, 'technical' => $techId]]);
    $stages->assertOk();
    $this->assertMatchesOpenApi($stages, 'put', '/job-requisitions/{id}/scorecards', 200);
    expect($stages->json('data.stages'))->toBe(['hr' => $hrId, 'technical' => $techId]);
    $i1 = entCall($this->recruiter, 'POST', '/interviews', entInterviewBody($this))->assertCreated();
    $i2 = entCall($this->recruiter, 'POST', '/interviews', entInterviewBody($this, ['kind' => 'technical', 'starts_at' => '2026-12-12T15:00:00Z', 'ends_at' => '2026-12-12T16:00:00Z']))->assertCreated();
    expect($i1->json('data.scorecard_template_id'))->toBe($hrId)->and($i2->json('data.scorecard_template_id'))->toBe($techId);

    // Versión nueva: al publicarse retira la anterior y la vacante pasa a usarla.
    $v2 = entCall($this->recruiter, 'POST', "/scorecard-templates/{$hrId}/new-version");
    $v2->assertCreated();
    $this->assertMatchesOpenApi($v2, 'post', '/scorecard-templates/{id}/new-version', 201);
    $v2Id = (string) $v2->json('data.id');
    expect($v2->json('data'))->toMatchArray(['version' => 2, 'status' => 'draft', 'replaces_template_id' => $hrId])->and($v2->json('data.criteria'))->toHaveCount(2);
    entCall($this->recruiter, 'POST', "/scorecard-templates/{$hrId}/new-version")->assertStatus(409);
    entCall($this->recruiter, 'POST', "/scorecard-templates/{$v2Id}/publish")->assertOk();
    expect(entCall($this->recruiter, 'GET', "/scorecard-templates/{$hrId}")->json('data.status'))->toBe('retired')
        ->and(entCall($this->recruiter, 'GET', "/job-requisitions/{$this->requisition}/scorecards")->json('data.stages.hr'))->toBe($v2Id);
    entCall($this->other, 'GET', "/scorecard-templates/{$hrId}")->assertNotFound();
});

test('ENT-3 · cada entrevistador evalúa por su cuenta y la consolidación aparece cuando todos enviaron', function (): void {
    $template = (string) entCall($this->recruiter, 'POST', '/scorecard-templates', entTemplateBody())->json('data.id');
    entCall($this->recruiter, 'POST', "/scorecard-templates/{$template}/publish")->assertOk();
    $criteria = collect(entCall($this->recruiter, 'GET', "/scorecard-templates/{$template}")->json('data.criteria'))->pluck('id')->all();
    $id = (string) entCall($this->recruiter, 'POST', '/interviews', entInterviewBody($this, ['scorecard_template_id' => $template]))->json('data.id');
    $body = fn (int $a, int $b, string $rec): array => ['interview_id' => $id, 'recommendation' => $rec, 'notes' => 'Buena entrevista.',
        'ratings' => [['criterion_id' => $criteria[0], 'rating' => $a], ['criterion_id' => $criteria[1], 'rating' => $b]]];

    // Antes de la entrevista no se evalúa.
    expect(entCall($this->recruiter2, 'POST', '/scorecards', $body(4, 4, 'yes'))->assertStatus(422)->json('error.code'))->toBe('interview_not_started');
    $this->travelTo(CarbonImmutable::parse('2026-12-10 16:30:00', 'UTC'));

    // Quien no es entrevistador no evalúa; fuera de escala, 422.
    // Fuera de sus entrevistas, quien evalúa «lo asignado» no la encuentra; con alcance amplio, no es entrevistador.
    entCall($this->admin, 'POST', '/scorecards', $body(4, 4, 'yes'))->assertNotFound();
    $hrAll = IdentityFixtures::userWithPermissions(ENT_TENANT, ['recruiting.scorecards.create', 'recruiting.interviews.view']);
    expect(entCall($hrAll, 'POST', '/scorecards', $body(4, 4, 'yes'))->assertForbidden()->json('error.code'))->toBe('not_an_interviewer');
    entCall($this->recruiter2, 'POST', '/scorecards', $body(9, 4, 'yes'))->assertStatus(422);
    entCall($this->recruiter2, 'POST', '/scorecards', ['interview_id' => $id, 'ratings' => []])->assertStatus(422);

    $first = entCall($this->recruiter2, 'POST', '/scorecards', $body(5, 3, 'yes'));
    $first->assertCreated();
    $this->assertMatchesOpenApi($first, 'post', '/scorecards', 201);
    expect($first->json('data.overall_score'))->toBe('3.67');
    $dup = entCall($this->recruiter2, 'POST', '/scorecards', $body(5, 3, 'yes'));
    $dup->assertStatus(409);
    expect($dup->json('error.code'))->toBe('already_submitted');

    // RN-ENT-01 · La otra entrevistadora aún no envió: no ve la evaluación ajena ni la consolidación.
    $hidden = entCall($this->recruiter, 'GET', "/scorecards?interview_id={$id}");
    $hidden->assertOk();
    $this->assertMatchesOpenApi($hidden, 'get', '/scorecards', 200);
    expect($hidden->json('data'))->toBe([])->and($hidden->json('meta.hidden_until_submitted'))->toBeTrue();
    entCall($this->recruiter, 'GET', '/scorecards/'.$first->json('data.id'))->assertNotFound();
    expect(entCall($this->recruiter, 'GET', "/interviews/{$id}/consolidation")->json('data'))->toMatchArray(['complete' => false, 'submitted' => 1, 'pending_user_ids' => [$this->recruiter->id]]);
    // Quien no entrevista (RR.HH.) sí la ve.
    expect(entCall($this->admin, 'GET', "/scorecards?interview_id={$id}")->json('data'))->toHaveCount(1);

    entCall($this->recruiter, 'POST', '/scorecards', $body(3, 5, 'strong_yes'))->assertCreated();
    expect(entCall($this->recruiter, 'GET', "/scorecards?interview_id={$id}")->json('data'))->toHaveCount(2);
    $one = entCall($this->recruiter, 'GET', '/scorecards/'.$first->json('data.id'));
    $one->assertOk();
    $this->assertMatchesOpenApi($one, 'get', '/scorecards/{id}', 200);
    $c = entCall($this->recruiter, 'GET', "/interviews/{$id}/consolidation");
    $c->assertOk();
    $this->assertMatchesOpenApi($c, 'get', '/interviews/{id}/consolidation', 200);
    expect($c->json('data.complete'))->toBeTrue()
        ->and($c->json('data.criteria.0'))->toMatchArray(['name' => 'Comunicación', 'count' => 2, 'average' => '4.00', 'std_dev' => '1.00', 'min' => '3.00', 'max' => '5.00'])
        ->and($c->json('data.criteria.1'))->toMatchArray(['average' => '4.00', 'std_dev' => '1.00'])
        ->and($c->json('data.recommendations'))->toMatchArray(['yes' => 1, 'strong_yes' => 1]);
    entCall($this->other, 'GET', "/interviews/{$id}/consolidation")->assertNotFound();
});

test('ENT-4 · ENT-5 · la oferta sale de la plantilla, respeta la banda, pasa por aprobación y el candidato la acepta firmando', function (): void {
    $body = ['application_id' => $this->application, 'template_id' => $this->offerTemplate, 'salary' => ['amount' => '4200.00', 'currency' => 'PEN'],
        'start_date' => '2027-01-04', 'contract_type_id' => $this->contractType];
    // Fuera de la banda (3000 a 3800) exige justificación.
    expect(collect(entCall($this->recruiter, 'POST', '/offers', $body)->assertStatus(422)->json('error.details'))->pluck('field')->all())->toBe(['salary_justification']);
    $created = entCall($this->recruiter, 'POST', '/offers', $body + ['salary_justification' => 'Experiencia en régimen agrario.']);
    $created->assertCreated();
    $this->assertMatchesOpenApi($created, 'post', '/offers', 201);
    $id = (string) $created->json('data.id');
    expect($created->json('data'))->toMatchArray(['status' => 'draft', 'over_band' => true, 'version' => 1])
        ->and($created->json('data.salary.amount'))->toBe('4200.00');
    expect(entCall($this->recruiter, 'POST', '/offers', $body + ['salary_justification' => 'x'])->assertStatus(409)->json('error.code'))->toBe('offer_in_progress');

    // Vista previa: el documento final. Sin permiso del monto no viaja ni el sueldo ni la carta.
    $preview = entCall($this->recruiter, 'GET', "/offers/{$id}/preview");
    $preview->assertOk();
    $this->assertMatchesOpenApi($preview, 'get', '/offers/{id}/preview', 200);
    expect($preview->json('data.body'))->toBe('Estimada Lucía Ramos Quispe: Andes Servicios le ofrece el puesto de Analista de planillas con un sueldo de PEN 4,200.00 desde el 04/01/2027. Responda hasta el —.')
        ->and($preview->json('data.missing'))->toBe([]);
    $viewer = IdentityFixtures::userWithPermissions(ENT_TENANT, ['recruiting.offers.view']);
    $limited = entCall($viewer, 'GET', "/offers/{$id}");
    $limited->assertOk();
    $this->assertMatchesOpenApi($limited, 'get', '/offers/{id}', 200);
    expect($limited->json('data'))->not->toHaveKey('salary')->not->toHaveKey('document_body');
    entCall($viewer, 'GET', "/offers/{$id}/preview")->assertForbidden();
    entCall($this->employee, 'GET', '/offers')->assertForbidden();
    entCall($this->other, 'GET', "/offers/{$id}")->assertNotFound();

    // RN-ENT-04 · No se envía sin aprobar.
    $early = entCall($this->recruiter, 'POST', "/offers/{$id}/send");
    $early->assertStatus(409);
    $this->assertMatchesOpenApi($early, 'post', '/offers/{id}/send', 409);
    foreach (['review' => 'in_review', 'submit' => 'pending_approval'] as $action => $status) {
        $r = entCall($this->recruiter, 'POST', "/offers/{$id}/{$action}");
        $r->assertOk();
        expect($r->json('data.status'))->toBe($status);
    }
    entCall($this->recruiter, 'POST', "/offers/{$id}/approve")->assertForbidden();
    entCall($this->admin, 'POST', "/offers/{$id}/return")->assertStatus(422);
    $ret = entCall($this->admin, 'POST', "/offers/{$id}/return", ['reason' => 'Revisa la fecha de ingreso.']);
    $ret->assertOk();
    $this->assertMatchesOpenApi($ret, 'post', '/offers/{id}/return', 200);
    expect($ret->json('data'))->toMatchArray(['status' => 'draft', 'return_reason' => 'Revisa la fecha de ingreso.']);
    entCall($this->recruiter, 'POST', "/offers/{$id}/review")->assertOk();
    entCall($this->recruiter, 'POST', "/offers/{$id}/submit")->assertOk();
    $approved = entCall($this->admin, 'POST', "/offers/{$id}/approve");
    $approved->assertOk();
    $this->assertMatchesOpenApi($approved, 'post', '/offers/{id}/approve', 200);
    $sent = entCall($this->recruiter, 'POST', "/offers/{$id}/send");
    $sent->assertOk();
    $this->assertMatchesOpenApi($sent, 'post', '/offers/{id}/send', 200);
    expect($sent->json('data'))->toMatchArray(['status' => 'sent'])->and($sent->json('data.expires_at'))->toStartWith('2026-12-16');
    entCall($this->recruiter, 'PATCH', "/offers/{$id}", ['benefits_text' => 'EPS'])->assertStatus(409);

    // El candidato recibe el enlace y ve la carta final con su vencimiento.
    entDispatch(DomainEventTypes::OFFER_SENT, app(SendRecruitingMessages::class));
    expect(collect($this->mail->getSent())->firstWhere('to', 'lucia.ramos@example.com')['body'])->toContain('/oferta/', '16/12/2026');
    $token = entToken(DomainEventTypes::OFFER_SENT, $id);
    $view = entCall(null, 'GET', "/public/offer-responses/{$token}");
    $view->assertOk();
    $this->assertMatchesOpenApi($view, 'get', '/public/offer-responses/{token}', 200);
    expect($view->json('data'))->toMatchArray(['can_respond' => true, 'company' => 'Andes Servicios'])->and($view->json('data.document'))->toContain('hasta el 16/12/2026');
    entCall(null, 'POST', "/public/offer-responses/{$token}/accept", ['signed_name' => 'Otra Persona', 'accept_terms' => true])->assertStatus(422);
    $accept = entCall(null, 'POST', "/public/offer-responses/{$token}/accept", ['signed_name' => 'lucía  ramos quispe', 'accept_terms' => true]);
    $accept->assertOk();
    $this->assertMatchesOpenApi($accept, 'post', '/public/offer-responses/{token}/accept', 200);
    $offer = entCall($this->recruiter, 'GET', "/offers/{$id}")->json('data');
    expect($offer['status'])->toBe('accepted')->and($offer['acceptance'])->toHaveKeys(['signed_name', 'accepted_at', 'ip', 'user_agent', 'document_sha256'])
        ->and($offer['allowed_actions'])->toBe(['hire']);
    // El enlace deja de valer al responder.
    entCall(null, 'GET', "/public/offer-responses/{$token}")->assertNotFound();
    expect(TenancyScope::runAs(ENT_TENANT, fn () => OutboxEvent::query()->where('event_type', DomainEventTypes::OFFER_ACCEPTED)->where('aggregate_id', $id)->exists()))->toBeTrue();
    // El monto no queda en claro en la auditoría.
    expect(TenancyScope::runAs(ENT_TENANT, fn () => json_encode(DB::table('audit_events')->where('entity_id', $id)->pluck('after_data'))))->not->toContain('4200');

    // RN-ENT-08 · Vacante de un cupo con oferta aceptada: no se envía otra.
    $second = TenancyScope::runAs(ENT_TENANT, fn () => entApplication($this->requisition, 'Mario', 'Soto Díaz', 'mario@example.com'));
    $o2 = (string) entCall($this->recruiter, 'POST', '/offers', ['application_id' => $second, 'template_id' => $this->offerTemplate, 'salary' => '3500', 'start_date' => '2027-01-04'])->assertCreated()->json('data.id');
    entCall($this->recruiter, 'POST', "/offers/{$o2}/review")->assertOk();
    entCall($this->recruiter, 'POST', "/offers/{$o2}/submit")->assertOk();
    entCall($this->admin, 'POST', "/offers/{$o2}/approve")->assertOk();
    expect(entCall($this->recruiter, 'POST', "/offers/{$o2}/send")->assertStatus(409)->json('error.code'))->toBe('offer_already_accepted');
});

test('ENT-5 · la oferta vence sin respuesta, se rechaza con motivo y se emite una versión nueva', function (): void {
    $offer = function (string $application): string {
        $id = (string) entCall($this->recruiter, 'POST', '/offers', ['application_id' => $application, 'template_id' => $this->offerTemplate, 'salary' => '3500', 'start_date' => '2027-01-11'])->assertCreated()->json('data.id');
        foreach (['review', 'submit'] as $a) {
            entCall($this->recruiter, 'POST', "/offers/{$id}/{$a}")->assertOk();
        }
        entCall($this->admin, 'POST', "/offers/{$id}/approve")->assertOk();
        entCall($this->recruiter, 'POST', "/offers/{$id}/send")->assertOk();

        return $id;
    };
    $id = $offer($this->application);
    $token = entToken(DomainEventTypes::OFFER_SENT, $id);
    // Fuera de plazo: no se acepta y la oferta queda vencida (RN-ENT-05).
    $this->travelTo(CarbonImmutable::parse('2026-12-17 08:00:00'));
    expect(entCall(null, 'POST', "/public/offer-responses/{$token}/accept", ['signed_name' => 'Lucía Ramos Quispe', 'accept_terms' => true])->assertStatus(409)->json('error.code'))->toBe('offer_expired');
    expect(entCall($this->recruiter, 'GET', "/offers/{$id}")->json('data.status'))->toBe('expired');

    // Versión nueva que conserva la anterior; retirar exige motivo; el candidato rechaza con motivo.
    $v2 = entCall($this->recruiter, 'POST', "/offers/{$id}/revise");
    $v2->assertCreated();
    $this->assertMatchesOpenApi($v2, 'post', '/offers/{id}/revise', 201);
    expect($v2->json('data'))->toMatchArray(['version' => 2, 'replaces_offer_id' => $id, 'status' => 'draft']);
    $v2Id = (string) $v2->json('data.id');
    foreach (['review', 'submit'] as $a) {
        entCall($this->recruiter, 'POST', "/offers/{$v2Id}/{$a}")->assertOk();
    }
    entCall($this->admin, 'POST', "/offers/{$v2Id}/approve")->assertOk();
    entCall($this->recruiter, 'POST', "/offers/{$v2Id}/send")->assertOk();
    $t2 = entToken(DomainEventTypes::OFFER_SENT, $v2Id);
    entCall(null, 'POST', "/public/offer-responses/{$t2}/decline")->assertStatus(422);
    $declined = entCall(null, 'POST', "/public/offer-responses/{$t2}/decline", ['reason' => 'Acepté otra propuesta.']);
    $declined->assertOk();
    $this->assertMatchesOpenApi($declined, 'post', '/public/offer-responses/{token}/decline', 200);
    expect(entCall($this->recruiter, 'GET', "/offers/{$v2Id}")->json('data'))->toMatchArray(['status' => 'declined', 'decline_reason' => 'Acepté otra propuesta.']);
    $w = entCall($this->recruiter, 'POST', "/offers/{$v2Id}/withdraw", ['reason' => 'x']);
    $w->assertStatus(409);
    $this->assertMatchesOpenApi($w, 'post', '/offers/{id}/withdraw', 409);

    // El vencimiento programado también vence lo pendiente.
    $other = TenancyScope::runAs(ENT_TENANT, fn () => entApplication($this->requisition, 'Mario', 'Soto Díaz', 'mario@example.com'));
    $o3 = $offer($other);
    entCall($this->recruiter, 'POST', "/offers/{$o3}/withdraw")->assertStatus(422);
    $this->travelTo(CarbonImmutable::parse('2026-12-30 08:00:00'));
    $this->artisan('offers:expire')->assertSuccessful();
    expect(entCall($this->recruiter, 'GET', "/offers/{$o3}")->json('data.status'))->toBe('expired');
});

test('ENT-6 · contratar abre el pre-ingreso con la oferta, no duplica a la persona y cierra a los demás candidatos', function (): void {
    $other = TenancyScope::runAs(ENT_TENANT, fn () => entApplication($this->requisition, 'Mario', 'Soto Díaz', 'mario@example.com'));
    // La persona ya existe en la organización con ese documento (por ejemplo, un reingreso).
    [$personId, $document] = TenancyScope::runAs(ENT_TENANT, function (): array {
        $p = Person::factory()->create();

        return [(string) $p->id, FieldCipher::decrypt((string) DB::table('person_documents')->where('person_id', $p->id)->value('number_enc'))];
    });
    $id = (string) entCall($this->recruiter, 'POST', '/offers', ['application_id' => $this->application, 'template_id' => $this->offerTemplate, 'salary' => '3600',
        'start_date' => '2027-01-04', 'contract_type_id' => $this->contractType])->assertCreated()->json('data.id');
    expect(entCall($this->recruiter, 'POST', "/offers/{$id}/hire", ['document_type' => 'dni', 'document_number' => $document])->assertStatus(409)->json('error.code'))->toBe('offer_not_accepted');
    foreach (['review', 'submit'] as $a) {
        entCall($this->recruiter, 'POST', "/offers/{$id}/{$a}")->assertOk();
    }
    entCall($this->admin, 'POST', "/offers/{$id}/approve")->assertOk();
    entCall($this->recruiter, 'POST', "/offers/{$id}/send")->assertOk();
    entCall(null, 'POST', '/public/offer-responses/'.entToken(DomainEventTypes::OFFER_SENT, $id).'/accept', ['signed_name' => 'Lucía Ramos Quispe', 'accept_terms' => true])->assertOk();

    entCall($this->employee, 'POST', "/offers/{$id}/hire", ['document_type' => 'dni', 'document_number' => $document])->assertForbidden();
    entCall($this->recruiter, 'POST', "/offers/{$id}/hire", [])->assertStatus(422);
    $hired = entCall($this->recruiter, 'POST', "/offers/{$id}/hire", ['document_type' => 'dni', 'document_number' => $document]);
    $hired->assertOk();
    $this->assertMatchesOpenApi($hired, 'post', '/offers/{id}/hire', 200);
    $process = (string) $hired->json('data.onboarding_process_id');
    expect($hired->json('data.hired_at'))->not->toBeNull()->and($process)->not->toBe('');
    $again = entCall($this->recruiter, 'POST', "/offers/{$id}/hire", ['document_type' => 'dni', 'document_number' => $document]);
    $again->assertStatus(409);
    $this->assertMatchesOpenApi($again, 'post', '/offers/{id}/hire', 409);

    TenancyScope::runAs(ENT_TENANT, function () use ($process, $personId, $other, $id): void {
        // El pre-ingreso lleva la oferta como propuesta de alta y reutiliza a la persona existente.
        $proposal = (array) json_decode((string) DB::table('onboarding_processes')->where('id', $process)->value('hire_proposal'), true);
        expect($proposal)->toMatchArray(['legal_entity_id' => $this->entity, 'hire_date' => '2027-01-04', 'contract_type_id' => $this->contractType,
            'person_id' => $personId, 'base_salary' => '3600.00'])
            ->and(DB::table('onboarding_processes')->where('id', $process)->value('status'))->toBe('preboarding')
            ->and(DB::table('people')->where('id', $personId)->exists())->toBeTrue()
            ->and((string) DB::table('candidates')->where('id', DB::table('applications')->where('id', $this->application)->value('candidate_id'))->value('person_id'))->toBe($personId)
            ->and(DB::table('applications')->where('id', $this->application)->value('status'))->toBe('hired');
        // Vacante cubierta: el otro candidato se cierra con el aviso configurado y la vacante queda cubierta.
        expect(DB::table('applications')->where('id', $other)->first(['status', 'rejection_reason_code']))->toMatchArray(['status' => 'rejected', 'rejection_reason_code' => 'position_filled'])
            ->and(DB::table('job_requisitions')->where('id', $this->requisition)->value('status'))->toBe('filled')
            ->and(OutboxEvent::query()->where('event_type', DomainEventTypes::CANDIDATE_HIRED)->where('payload->offer_id', $id)->exists())->toBeTrue();
    });
    entDispatch(DomainEventTypes::APPLICATION_CLOSING_NOTICE, app(SendRecruitingMessages::class));
    expect(collect($this->mail->getSent())->firstWhere('to', 'mario@example.com')['subject'])->toContain('Analista de planillas');
});
