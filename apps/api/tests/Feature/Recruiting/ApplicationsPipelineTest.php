<?php

/**
 * ATS-4 a ATS-9 · Postulación pública con formulario configurable, consentimiento y protección contra envíos
 * automáticos; tablero por etapas con acciones y motivo de descarte; ficha única del candidato con notas internas;
 * base de talento con conservación; vacantes internas y referidos; indicadores con su definición. Caso feliz,
 * permiso, módulo apagado, 422, aislamiento, transiciones inválidas y contrato.
 */

use App\Modules\Identity\Infrastructure\Models\Role;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Organization\Infrastructure\Models\JobProfile;
use App\Modules\Organization\Infrastructure\Models\LegalEntity;
use App\Modules\Organization\Infrastructure\Models\OrgUnit;
use App\Modules\Organization\Infrastructure\Models\Site;
use App\Shared\Integrations\Fake\FakeEmailAdapter;
use App\Shared\Integrations\IntegrationManager;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\Models\OutboxEvent;
use App\Shared\Outbox\OutboxService;
use App\Shared\Permissions\ModuleGate;
use App\Shared\Permissions\PermissionResolver;
use App\Shared\Tenancy\TenancyScope;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\IdentityFixtures;

uses(DatabaseTransactions::class);

const ATP_TENANT = 'aaaaaaaa-0a76-4000-8000-00000000000a';
const ATP_OTHER = 'bbbbbbbb-0a76-4000-8000-00000000000b';

beforeEach(function (): void {
    if (DB::getDriverName() !== 'pgsql') {
        test()->markTestSkipped('Requiere PostgreSQL.');
    }
    $this->travelTo(CarbonImmutable::parse('2026-12-09 10:00:00'));
    Storage::fake((string) config('files.disk', 's3'));
    TenancyScope::clear();
    foreach ([ATP_TENANT => 'atp-org', ATP_OTHER => 'atp-otra'] as $id => $slug) {
        DB::table('tenants')->insertOrIgnore(['id' => $id, 'slug' => $slug, 'name' => 'Grupo '.$slug, 'status' => 'active', 'country_code' => 'PE', 'default_currency' => 'PEN']);
        DB::select('SELECT seed_tenant_defaults(?)', [$id]);
        TenancyScope::runAs($id, fn () => IdentityFixtures::enableAllModules());
    }
    $this->admin = atpUser(ATP_TENANT, 'admin_empresa');
    $this->recruiter = atpUser(ATP_TENANT, 'recruiter');
    $this->employee = atpUser(ATP_TENANT, 'empleado');
    $this->other = atpUser(ATP_OTHER, 'admin_empresa');
    TenancyScope::runAs(ATP_TENANT, function (): void {
        $this->entity = LegalEntity::factory()->create()->id;
        $this->profile = JobProfile::factory()->create()->id;
        $this->unit = OrgUnit::factory()->create(['legal_entity_id' => $this->entity])->id;
        $this->site = Site::factory()->create(['legal_entity_id' => $this->entity])->id;
    });
    $this->mail = new FakeEmailAdapter;
    app(IntegrationManager::class)->setEmailAdapter($this->mail);
});

afterEach(fn () => TenancyScope::clear());

function atpUser(string $tenant, string $role, ?string $personId = null): User
{
    return TenancyScope::runAs($tenant, function () use ($role, $personId): User {
        $u = User::factory()->create(['person_id' => $personId]);
        $u->roleAssignments()->create(['role_id' => Role::query()->where('system_role_code', $role)->value('id')]);

        return $u;
    });
}

/** @param array<string, mixed> $body */
function atp(?User $user, string $method, string $path, array $body = [], string $tenant = ATP_TENANT): TestResponse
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

/**
 * Vacante aprobada y publicada en el portal (y en el canal interno si se pide).
 *
 * @param  list<string>  $channels
 */
function atpOpenRequisition(object $t, string $title = 'Analista de selección', array $channels = ['career_site'], array $extra = []): string
{
    $position = TenancyScope::runAs(ATP_TENANT, fn () => (string) DB::table('positions')->insertGetId(['tenant_id' => ATP_TENANT, 'code' => 'POS-'.Str::upper(Str::random(5)),
        'title' => $title, 'job_profile_id' => $t->profile, 'org_unit_id' => $t->unit, 'site_id' => $t->site, 'legal_entity_id' => $t->entity,
        'status' => 'approved', 'seats' => 1, 'valid_from' => '2026-01-01']));
    $id = (string) atp($t->recruiter, 'POST', '/job-requisitions', array_merge(['position_id' => $position, 'title' => $title, 'description' => 'Lidera procesos de selección.',
        'requirements' => 'Experiencia en reclutamiento.', 'recruiter_user_id' => $t->recruiter->id], $extra))->assertCreated()->json('data.id');
    atp($t->recruiter, 'POST', "/job-requisitions/{$id}/submit")->assertOk();
    atp($t->admin, 'POST', "/job-requisitions/{$id}/approve")->assertOk();
    atp($t->recruiter, 'POST', "/job-requisitions/{$id}/publish", ['channels' => $channels])->assertOk();

    return $id;
}

function atpSlug(string $requisitionId): string
{
    return TenancyScope::runAs(ATP_TENANT, fn () => (string) DB::table('job_postings')->where('job_requisition_id', $requisitionId)->where('channel', 'career_site')->value('slug'));
}

/**
 * Abre la oferta (token del formulario) y postula pasado el tiempo mínimo.
 *
 * @param  array<string, mixed>  $body
 */
function atpApply(string $slug, array $body, bool $wait = true): TestResponse
{
    $job = atp(null, 'GET', "/public/careers/jobs/{$slug}")->assertOk();
    if ($wait) {
        test()->travel(5)->seconds();
    }

    return atp(null, 'POST', "/public/careers/jobs/{$slug}/applications", array_merge(['form_token' => $job->json('data.application_form.form_token'),
        'consent' => true, 'consent_version' => $job->json('data.application_form.privacy.version'),
        'first_name' => 'Lucía', 'last_name' => 'Ramos', 'email' => 'lucia.ramos@correo.test', 'phone' => '999111222',
        'cv' => ['file_base64' => base64_encode('%PDF-1.4 cv'), 'file_name' => 'cv.pdf', 'mime' => 'application/pdf']], $body));
}

function atpDispatch(string $type): void
{
    $events = TenancyScope::runAs(ATP_TENANT, fn () => OutboxEvent::query()->where('event_type', $type)->orderBy('created_at')->get());
    foreach ($events as $event) {
        foreach (app(OutboxService::class)->getSubscribersFor($event->event_type) as $subscriber) {
            $subscriber->handle($event);
        }
    }
}

test('ATS-4 · postulación pública: formulario configurable, consentimiento previo, filtro que solo marca para revisión, protección y confirmación con seguimiento', function (): void {
    $id = atpOpenRequisition($this);
    $form = ['fields' => ['document' => 'required', 'salary_expectation' => 'optional', 'accommodation' => 'optional'],
        'questions' => [['id' => 'lima', 'text' => '¿Vives en Lima?', 'type' => 'yes_no', 'required' => true, 'review_if' => ['op' => 'equals', 'value' => 'no']],
            ['id' => 'anios', 'text' => 'Años de experiencia', 'type' => 'number', 'review_if' => ['op' => 'lt', 'value' => 2]]]];
    // RN-ATS-11 · Los ajustes razonables nunca son obligatorios.
    atp($this->recruiter, 'PATCH', "/job-requisitions/{$id}", ['application_form' => ['fields' => ['accommodation' => 'required']]])->assertStatus(422);
    $patched = atp($this->recruiter, 'PATCH', "/job-requisitions/{$id}", ['application_form' => $form, 'status' => 'filled']);
    $patched->assertOk();
    $this->assertMatchesOpenApi($patched, 'patch', '/job-requisitions/{id}', 200);
    expect($patched->json('data.status'))->toBe('open')->and($patched->json('data.application_form.questions'))->toHaveCount(2);
    $slug = atpSlug($id);

    // El portal publica el formulario sin la regla de revisión, con el aviso de privacidad.
    $job = atp(null, 'GET', "/public/careers/jobs/{$slug}")->assertOk();
    $this->assertMatchesOpenApi($job, 'get', '/public/careers/jobs/{slug}', 200);
    expect($job->json('data.application_form.questions.0'))->not->toHaveKey('review_if')
        ->and($job->json('data.application_form.fields.document'))->toBe('required')
        ->and($job->json('data.application_form.privacy.text'))->toContain('29733');

    // Sin aceptar el aviso no se guarda nada (RN-ATS-03).
    $noConsent = atpApply($slug, ['consent' => false, 'document_number' => '45678912', 'answers' => ['lima' => 'no', 'anios' => 1]]);
    $noConsent->assertStatus(422);
    $this->assertMatchesOpenApi($noConsent, 'post', '/public/careers/jobs/{slug}/applications', 422);
    expect($noConsent->json('error.code'))->toBe('consent_required')
        ->and(TenancyScope::runAs(ATP_TENANT, fn () => DB::table('candidates')->count()))->toBe(0);
    // Envío inmediato o con el campo trampa: automático.
    expect(atpApply($slug, ['document_number' => '45678912', 'answers' => ['lima' => 'no']], false)->assertStatus(422)->json('error.code'))->toBe('automated_submission');
    expect(atpApply($slug, ['document_number' => '45678912', 'answers' => ['lima' => 'no'], 'website' => 'http://spam'])->assertStatus(422)->json('error.code'))->toBe('automated_submission');
    // Dato obligatorio del formulario y respuesta obligatoria.
    atpApply($slug, ['answers' => ['lima' => 'no']])->assertStatus(422);
    atpApply($slug, ['document_number' => '45678912', 'answers' => []])->assertStatus(422);

    $ok = atpApply($slug, ['document_number' => '45678912', 'salary_expectation' => '4500.00', 'talent_pool_consent' => true,
        'answers' => ['lima' => 'no', 'anios' => 1], 'accommodation_needs' => 'Rampa de acceso']);
    $ok->assertCreated();
    $this->assertMatchesOpenApi($ok, 'post', '/public/careers/jobs/{slug}/applications', 201);
    $token = (string) $ok->json('data.tracking_token');
    $app = TenancyScope::runAs(ATP_TENANT, fn () => DB::table('applications')->first());
    // Las preguntas filtro marcan para revisión; nunca descartan.
    expect($app->status)->toBe('new')->and((bool) $app->flagged_for_review)->toBeTrue()
        ->and(json_decode((string) $app->review_flags, true))->toHaveCount(2)
        ->and(TenancyScope::runAs(ATP_TENANT, fn () => DB::table('consents')->where('candidate_id', $app->candidate_id)->where('status', 'granted')->value('version')))->toBe('ats-privacy-2026-12');

    // Confirmación de recepción con enlace de seguimiento.
    atpDispatch(DomainEventTypes::CANDIDATE_APPLIED);
    expect($this->mail->getSent())->toHaveCount(1)->and($this->mail->getSent()[0]['to'])->toBe('lucia.ramos@correo.test')
        ->and($this->mail->getSent()[0]['body'])->toContain('/empleos/seguimiento/'.$token);
    $track = atp(null, 'GET', "/public/careers/applications/{$token}")->assertOk();
    $this->assertMatchesOpenApi($track, 'get', '/public/careers/applications/{token}', 200);
    expect($track->json('data'))->toMatchArray(['status' => 'received', 'requisition_title' => 'Analista de selección', 'can_withdraw' => true]);

    // Postular dos veces a la misma vacante: 409; la otra organización no ve el seguimiento.
    expect(atpApply($slug, ['document_number' => '45678912', 'answers' => ['lima' => 'yes']])->assertStatus(409)->json('error.code'))->toBe('already_applied');
    atp(null, 'GET', "/public/careers/applications/{$token}", [], ATP_OTHER)->assertNotFound();
    // El candidato retira su postulación desde su enlace.
    $w = atp(null, 'POST', "/public/careers/applications/{$token}/withdraw")->assertOk();
    $this->assertMatchesOpenApi($w, 'post', '/public/careers/applications/{token}/withdraw', 200);
    expect($w->json('data.status'))->toBe('withdrawn');
    expect(atp(null, 'POST', "/public/careers/applications/{$token}/withdraw")->assertStatus(409)->json('error.code'))->toBe('invalid_transition');
    IdentityFixtures::disableModule(ATP_TENANT, 'recruiting');
    atp(null, 'GET', "/public/careers/applications/{$token}")->assertNotFound();
});

test('ATS-5 · tablero por plantilla: mover queda en la actividad, descartar exige motivo del catálogo y las etapas automáticas avisan', function (): void {
    // Plantilla propia con acciones automáticas.
    $pipeline = atp($this->recruiter, 'POST', '/recruitment-pipelines', ['name' => 'Operaciones', 'stages' => [
        ['name' => 'Nuevo', 'kind' => 'new'],
        ['name' => 'Filtro telefónico', 'kind' => 'screening', 'sla_days' => 3, 'automation' => ['candidate_message' => 'Te llamaremos esta semana.', 'recruiter_task' => 'Agenda la llamada.']],
        ['name' => 'Entrevista', 'kind' => 'interview'],
        ['name' => 'Oferta', 'kind' => 'offer'],
        ['name' => 'Contratado', 'kind' => 'hired']]]);
    $pipeline->assertCreated();
    $this->assertMatchesOpenApi($pipeline, 'post', '/recruitment-pipelines', 201);
    atp($this->recruiter, 'POST', '/recruitment-pipelines', ['name' => 'Mala', 'stages' => [['name' => 'Entrevista', 'kind' => 'interview'], ['name' => 'Nuevo', 'kind' => 'new']]])->assertStatus(422);
    $list = atp($this->recruiter, 'GET', '/recruitment-pipelines')->assertOk();
    $this->assertMatchesOpenApi($list, 'get', '/recruitment-pipelines', 200);
    expect(collect($list->json('data'))->pluck('name')->all())->toContain('Proceso estándar', 'Operaciones');

    $id = atpOpenRequisition($this, 'Supervisor de almacén', ['career_site'], ['recruitment_pipeline_id' => $pipeline->json('data.id')]);
    $created = atpApply(atpSlug($id), ['answers' => []])->assertCreated();
    $appId = (string) TenancyScope::runAs(ATP_TENANT, fn () => DB::table('applications')->value('id'));

    $board = atp($this->recruiter, 'GET', "/job-requisitions/{$id}/board")->assertOk();
    $this->assertMatchesOpenApi($board, 'get', '/job-requisitions/{id}/board', 200);
    expect(collect($board->json('data.columns'))->pluck('stage.name')->all())->toBe(['Nuevo', 'Filtro telefónico', 'Entrevista', 'Oferta', 'Contratado'])
        ->and($board->json('data.columns.0.cards.0.application_id'))->toBe($appId);

    // Mover una postulación nueva sin iniciar la revisión: transición inválida.
    $stages = collect($board->json('data.columns'))->pluck('stage.id')->all();
    $invalid = atp($this->recruiter, 'POST', "/applications/{$appId}/move-stage", ['stage_id' => $stages[2]]);
    $invalid->assertStatus(409);
    $this->assertMatchesOpenApi($invalid, 'post', '/applications/{id}/move-stage', 409);
    $started = atp($this->recruiter, 'POST', "/applications/{$appId}/start-review")->assertOk();
    $this->assertMatchesOpenApi($started, 'post', '/applications/{id}/start-review', 200);
    expect($started->json('data.stage.name'))->toBe('Filtro telefónico')->and($started->json('data.status'))->toBe('active');
    // La etapa automática: mensaje al candidato y tarea para el reclutador.
    atpDispatch(DomainEventTypes::CANDIDATE_MESSAGE_REQUESTED);
    atpDispatch(DomainEventTypes::APPLICATION_STAGE_CHANGED);
    expect(collect($this->mail->getSent())->pluck('body')->all())->toContain('Te llamaremos esta semana.')
        ->and(TenancyScope::runAs(ATP_TENANT, fn () => DB::table('notifications')->where('recipient_user_id', $this->recruiter->id)->where('category', 'recruiting.stage_task')->exists()))->toBeTrue();
    // A oferta se llega con la oferta (M-ENT), no moviendo la tarjeta.
    expect(atp($this->recruiter, 'POST', "/applications/{$appId}/move-stage", ['stage_id' => $stages[3]])->assertStatus(422)->json('error.code'))->toBe('stage_requires_offer');
    $moved = atp($this->recruiter, 'POST', "/applications/{$appId}/move-stage", ['stage_id' => $stages[2], 'note' => 'Buen perfil']);
    $moved->assertOk();
    $this->assertMatchesOpenApi($moved, 'post', '/applications/{id}/move-stage', 200);
    // El movimiento queda en la actividad de la ficha.
    $candidateId = (string) $moved->json('data.candidate_id');
    $file = atp($this->recruiter, 'GET', "/candidates/{$candidateId}")->assertOk();
    expect(collect($file->json('data.activity'))->pluck('to_stage')->all())->toContain('Entrevista', 'Filtro telefónico')
        ->and(collect($file->json('data.activity'))->pluck('note')->all())->toContain('Buen perfil');

    // Descartar exige un motivo del catálogo (RN-ATS-06).
    $reasons = atp($this->recruiter, 'GET', '/recruiting-rejection-reasons')->assertOk();
    $this->assertMatchesOpenApi($reasons, 'get', '/recruiting-rejection-reasons', 200);
    $noReason = atp($this->recruiter, 'POST', "/applications/{$appId}/reject", ['reason_code' => 'porque_si']);
    $noReason->assertStatus(422);
    $this->assertMatchesOpenApi($noReason, 'post', '/applications/{id}/reject', 422);
    $rejected = atp($this->recruiter, 'POST', "/applications/{$appId}/reject", ['reason_code' => 'experience', 'message' => 'Gracias por tu interés.']);
    $rejected->assertOk();
    $this->assertMatchesOpenApi($rejected, 'post', '/applications/{id}/reject', 200);
    expect($rejected->json('data.status'))->toBe('rejected')->and($rejected->json('data.rejection_reason_code'))->toBe('experience');
    // Una etapa con postulaciones abiertas no se quita; sin ellas, sí.
    $list = atp($this->recruiter, 'GET', '/applications?requisition_id='.$id)->assertOk();
    $this->assertMatchesOpenApi($list, 'get', '/applications', 200);
    $this->assertMatchesOpenApi(atp($this->recruiter, 'GET', "/applications/{$appId}")->assertOk(), 'get', '/applications/{id}', 200);
    $upd = atp($this->recruiter, 'PATCH', '/recruitment-pipelines/'.$pipeline->json('data.id'), ['name' => 'Operaciones y almacén']);
    $upd->assertOk();
    $this->assertMatchesOpenApi($upd, 'patch', '/recruitment-pipelines/{id}', 200);

    // Permiso, aislamiento y módulo.
    atp($this->employee, 'POST', "/applications/{$appId}/withdraw")->assertForbidden();
    atp($this->other, 'GET', "/job-requisitions/{$id}/board")->assertNotFound();
    atp($this->other, 'POST', "/applications/{$appId}/withdraw")->assertNotFound();
    IdentityFixtures::disableModule(ATP_TENANT, 'recruiting');
    expect(atp($this->recruiter, 'GET', "/job-requisitions/{$id}/board")->assertForbidden()->json('error.code'))->toBe('module_not_enabled');
});

test('ATS-6 · una sola ficha por candidato aunque postule a varias vacantes; las notas internas no llegan al candidato y lo sensible viaja con permiso', function (): void {
    $a = atpOpenRequisition($this, 'Analista contable');
    $b = atpOpenRequisition($this, 'Asistente contable');
    atpApply(atpSlug($a), ['document_number' => '40000001', 'salary_expectation' => '3000.00', 'accommodation_needs' => 'Intérprete de señas', 'answers' => []])->assertCreated();
    // Mismo documento con otro correo: se une a la misma ficha.
    $second = atpApply(atpSlug($b), ['document_number' => '40000001', 'email' => 'otra@correo.test', 'answers' => []])->assertCreated();
    expect(TenancyScope::runAs(ATP_TENANT, fn () => DB::table('candidates')->count()))->toBe(1)
        ->and(TenancyScope::runAs(ATP_TENANT, fn () => DB::table('applications')->count()))->toBe(2);
    $candidateId = (string) TenancyScope::runAs(ATP_TENANT, fn () => DB::table('candidates')->value('id'));

    $note = atp($this->recruiter, 'POST', "/candidates/{$candidateId}/notes", ['body' => 'Referencias pendientes.']);
    $note->assertCreated();
    $this->assertMatchesOpenApi($note, 'post', '/candidates/{id}/notes', 201);
    atp($this->admin, 'POST', "/candidates/{$candidateId}/notes", ['body' => 'Solo para mí.', 'is_private' => true])->assertCreated();
    $file = atp($this->recruiter, 'GET', "/candidates/{$candidateId}")->assertOk();
    $this->assertMatchesOpenApi($file, 'get', '/candidates/{id}', 200);
    expect($file->json('data.applications'))->toHaveCount(2)
        ->and(collect($file->json('data.notes'))->pluck('body')->all())->toBe(['Referencias pendientes.'])
        ->and($file->json('data.salary_expectation.amount'))->toBe('3000.00')
        // RN-ATS-11 · El equipo evaluador no ve los ajustes razonables; solo que se pidieron.
        ->and($file->json('data'))->not->toHaveKey('accommodation_needs')->and($file->json('data.has_accommodation_request'))->toBeTrue();
    expect(atp($this->admin, 'GET', "/candidates/{$candidateId}")->json('data.accommodation_needs'))->toBe('Intérprete de señas');
    // El seguimiento del candidato nunca muestra notas.
    $token = (string) $second->json('data.tracking_token');
    expect(json_encode(atp(null, 'GET', "/public/careers/applications/{$token}")->json()))->not->toContain('Referencias pendientes');

    // Alta manual: duplicado por correo, 409 con la ficha existente; nuevo, 201.
    $dup = atp($this->recruiter, 'POST', '/candidates', ['first_name' => 'Lucía', 'last_name' => 'Ramos', 'email' => 'OTRA@correo.test']);
    $dup->assertStatus(409);
    $this->assertMatchesOpenApi($dup, 'post', '/candidates', 409);
    $new = atp($this->recruiter, 'POST', '/candidates', ['first_name' => 'Pedro', 'last_name' => 'Soto', 'email' => 'pedro@correo.test', 'skills' => ['Excel', 'SAP'],
        'experiences' => [['employer' => 'Andes SAC', 'job_title' => 'Contador', 'started_on' => '2020-01']], 'tags' => ['contabilidad']]);
    $new->assertCreated();
    $this->assertMatchesOpenApi($new, 'post', '/candidates', 201);
    expect($new->json('data.skills'))->toBe(['Excel', 'SAP'])->and($new->json('data.tags'))->toBe(['contabilidad']);
    atp($this->recruiter, 'POST', '/candidates', ['first_name' => 'Sin', 'last_name' => 'Contacto'])->assertStatus(422);
    $patched = atp($this->recruiter, 'PATCH', '/candidates/'.$new->json('data.id'), ['summary' => 'Contador senior', 'anonymized' => true]);
    $patched->assertOk();
    $this->assertMatchesOpenApi($patched, 'patch', '/candidates/{id}', 200);
    expect($patched->json('data.anonymized'))->toBeFalse();
    $list = atp($this->recruiter, 'GET', '/candidates?q=Soto')->assertOk();
    $this->assertMatchesOpenApi($list, 'get', '/candidates', 200);
    expect($list->json('data'))->toHaveCount(1);

    // Permiso, aislamiento y anonimizar.
    atp($this->employee, 'GET', "/candidates/{$candidateId}")->assertForbidden();
    atp($this->other, 'GET', "/candidates/{$candidateId}")->assertNotFound();
    atp($this->recruiter, 'POST', "/candidates/{$candidateId}/anonymize", ['reason' => 'Pedido del titular'])->assertForbidden();
    $anon = atp($this->admin, 'POST', "/candidates/{$candidateId}/anonymize", ['reason' => 'Pedido del titular']);
    $anon->assertOk();
    $this->assertMatchesOpenApi($anon, 'post', '/candidates/{id}/anonymize', 200);
    expect($anon->json('data'))->toMatchArray(['anonymized' => true, 'email' => null, 'first_name' => 'Candidato anónimo']);
    expect(atp($this->admin, 'POST', "/candidates/{$candidateId}/anonymize", ['reason' => 'Otra vez'])->assertStatus(409)->json('error.code'))->toBe('already_anonymized');
});

test('ATS-7 · base de talento: búsqueda de texto completo, grupos, reutilizar sin volver a postular y conservación consentida', function (): void {
    $a = atpOpenRequisition($this, 'Desarrollador PHP');
    atpApply(atpSlug($a), ['talent_pool_consent' => true, 'answers' => []])->assertCreated();
    atpApply(atpSlug($a), ['email' => 'sinbase@correo.test', 'first_name' => 'Mario', 'answers' => []])->assertCreated();
    $lucia = (string) TenancyScope::runAs(ATP_TENANT, fn () => DB::table('candidates')->where('email', 'lucia.ramos@correo.test')->value('id'));
    $mario = (string) TenancyScope::runAs(ATP_TENANT, fn () => DB::table('candidates')->where('email', 'sinbase@correo.test')->value('id'));
    atp($this->recruiter, 'PATCH', "/candidates/{$lucia}", ['cv_text' => 'Desarrolladora con experiencia en Laravel y PostgreSQL', 'skills' => ['PHP', 'Laravel'], 'tags' => ['backend']])->assertOk();

    $search = atp($this->recruiter, 'GET', '/talent-search?q=laravel');
    $search->assertOk();
    $this->assertMatchesOpenApi($search, 'get', '/talent-search', 200);
    expect(collect($search->json('data'))->pluck('id')->all())->toBe([$lucia]);
    expect(atp($this->recruiter, 'GET', '/talent-search?skills=php&tags=backend')->json('data'))->toHaveCount(1)
        // Quien no aceptó la base de talento no aparece.
        ->and(collect(atp($this->recruiter, 'GET', '/talent-search')->json('data'))->pluck('id')->all())->not->toContain($mario);

    $pool = atp($this->recruiter, 'POST', '/talent-pools', ['name' => 'Backend', 'candidate_ids' => [$lucia]]);
    $pool->assertCreated();
    $this->assertMatchesOpenApi($pool, 'post', '/talent-pools', 201);
    $poolId = (string) $pool->json('data.id');
    $noBase = atp($this->recruiter, 'POST', "/talent-pools/{$poolId}/members", ['candidate_ids' => [$mario]]);
    $noBase->assertStatus(422);
    $this->assertMatchesOpenApi($noBase, 'post', '/talent-pools/{id}/members', 422);
    $this->assertMatchesOpenApi(atp($this->recruiter, 'GET', "/talent-pools/{$poolId}")->assertOk(), 'get', '/talent-pools/{id}', 200);
    $this->assertMatchesOpenApi(atp($this->recruiter, 'GET', '/talent-pools')->assertOk(), 'get', '/talent-pools', 200);
    $this->assertMatchesOpenApi(atp($this->recruiter, 'PATCH', "/talent-pools/{$poolId}", ['description' => 'Perfiles de backend'])->assertOk(), 'patch', '/talent-pools/{id}', 200);
    $this->assertMatchesOpenApi(atp($this->recruiter, 'DELETE', "/talent-pools/{$poolId}/members/{$lucia}")->assertOk(), 'delete', '/talent-pools/{id}/members/{candidate_id}', 200);

    // Reutilizar en otra vacante sin volver a postular.
    $b = atpOpenRequisition($this, 'Desarrollador senior');
    $added = atp($this->recruiter, 'POST', '/applications', ['candidate_id' => $lucia, 'requisition_id' => $b]);
    $added->assertCreated();
    $this->assertMatchesOpenApi($added, 'post', '/applications', 201);
    expect($added->json('data'))->toMatchArray(['status' => 'new', 'source' => 'talent_pool', 'requisition_id' => $b]);
    atp($this->recruiter, 'POST', '/applications', ['candidate_id' => $lucia, 'requisition_id' => $b])->assertStatus(409);

    // Vencido el plazo consentido, sale de la base y no se reutiliza; la tarea diaria lo anonimiza sin postulaciones abiertas.
    $this->travelTo(CarbonImmutable::parse('2029-01-10 10:00:00'));
    expect(atp($this->recruiter, 'GET', '/talent-search')->json('data'))->toBe([]);
    $c = atpOpenRequisition($this, 'Desarrollador junior');
    expect(atp($this->recruiter, 'POST', '/applications', ['candidate_id' => $mario, 'requisition_id' => $c])->assertStatus(422)->json('error.code'))->toBe('retention_expired');
    // Con una postulación abierta la ficha se conserva; cerrada, la tarea la anonimiza.
    $marioApp = (string) TenancyScope::runAs(ATP_TENANT, fn () => DB::table('applications')->where('candidate_id', $mario)->value('id'));
    Artisan::call('recruiting:anonymize-expired');
    expect(TenancyScope::runAs(ATP_TENANT, fn () => DB::table('candidates')->where('id', $mario)->value('anonymized_at')))->toBeNull();
    atp($this->recruiter, 'POST', "/applications/{$marioApp}/reject", ['reason_code' => 'no_response'])->assertOk();
    Artisan::call('recruiting:anonymize-expired');
    expect(TenancyScope::runAs(ATP_TENANT, fn () => DB::table('candidates')->where('id', $mario)->value('anonymized_at')))->not->toBeNull()
        // Lucía tiene una postulación abierta: se conserva.
        ->and(TenancyScope::runAs(ATP_TENANT, fn () => DB::table('candidates')->where('id', $lucia)->value('anonymized_at')))->toBeNull();
    $this->assertMatchesOpenApi(atp($this->recruiter, 'DELETE', "/talent-pools/{$poolId}"), 'delete', '/talent-pools/{id}', 204);
    atp($this->employee, 'GET', '/talent-search')->assertForbidden();
    atp($this->other, 'GET', "/talent-pools/{$poolId}")->assertNotFound();
});

test('ATS-8 · vacantes internas y referidos: el referente ve solo el estado general y el jefe se entera en la etapa de la política', function (): void {
    // Jefa y colaborador con relación laboral; el colaborador reporta a la jefa.
    [$bossPerson, $bossEmployment] = atpEmployment($this, 'Marta', '41000001');
    [$empPerson, $empEmployment] = atpEmployment($this, 'Diego', '41000002', $bossEmployment);
    $boss = atpUser(ATP_TENANT, 'manager', $bossPerson);
    $staff = atpUser(ATP_TENANT, 'empleado', $empPerson);
    $id = atpOpenRequisition($this, 'Coordinador de proyectos', ['career_site', 'internal']);

    $jobs = atp($staff, 'GET', '/me/internal-jobs');
    $jobs->assertOk();
    $this->assertMatchesOpenApi($jobs, 'get', '/me/internal-jobs', 200);
    expect(collect($jobs->json('data.jobs'))->pluck('requisition_id')->all())->toBe([$id]);
    $version = (string) $jobs->json('data.privacy.version');
    atp($staff, 'POST', "/me/internal-jobs/{$id}/apply", ['consent' => false])->assertStatus(422);
    $applied = atp($staff, 'POST', "/me/internal-jobs/{$id}/apply", ['consent' => true, 'consent_version' => $version, 'message' => 'Me interesa crecer.']);
    $applied->assertCreated();
    $this->assertMatchesOpenApi($applied, 'post', '/me/internal-jobs/{requisition_id}/apply', 201);
    expect(atp($staff, 'POST', "/me/internal-jobs/{$id}/apply", ['consent' => true, 'consent_version' => $version])->assertStatus(409)->json('error.code'))->toBe('already_applied');
    $appId = (string) $applied->json('data.application_id');
    expect(TenancyScope::runAs(ATP_TENANT, fn () => DB::table('candidates')->where('person_id', $empPerson)->value('source')))->toBe('internal');

    // Confidencial: en preselección el jefe no recibe aviso; al llegar a oferta (política por defecto) sí, una vez.
    atp($this->recruiter, 'POST', "/applications/{$appId}/start-review")->assertOk();
    atpDispatch(DomainEventTypes::APPLICATION_STAGE_CHANGED);
    $notices = fn () => TenancyScope::runAs(ATP_TENANT, fn () => DB::table('notifications')->where('recipient_user_id', $boss->id)->where('category', 'recruiting.internal_application')->count());
    expect($notices())->toBe(0);
    // Con la política en «entrevista», el aviso llega al pasar a entrevista.
    TenancyScope::runAs(ATP_TENANT, fn () => DB::table('tenant_settings')->insert(['tenant_id' => ATP_TENANT, 'scope_kind' => 'organization',
        'parameter_code' => 'reclutamiento.aviso_jefe_postulacion_interna', 'value' => json_encode('interview'), 'valid_from' => '2026-01-01']));
    $interview = collect(atp($this->recruiter, 'GET', "/job-requisitions/{$id}/board")->json('data.columns'))->firstWhere('stage.kind', 'interview')['stage']['id'];
    atp($this->recruiter, 'POST', "/applications/{$appId}/move-stage", ['stage_id' => $interview])->assertOk();
    atpDispatch(DomainEventTypes::APPLICATION_STAGE_CHANGED);
    expect($notices())->toBe(1);

    // Referido: queda con fuente «referido» y el referente ve el estado general.
    $ref = atp($staff, 'POST', '/me/referrals', ['requisition_id' => $id, 'first_name' => 'Rosa', 'last_name' => 'Quispe', 'email' => 'rosa.quispe@correo.test', 'relationship' => 'Excompañera']);
    $ref->assertCreated();
    $this->assertMatchesOpenApi($ref, 'post', '/me/referrals', 201);
    expect($ref->json('data.status'))->toBe('received');
    atp($staff, 'POST', '/me/referrals', ['requisition_id' => $id, 'first_name' => 'Rosa', 'last_name' => 'Quispe', 'email' => 'rosa.quispe@correo.test'])->assertStatus(409);
    $refApp = (string) TenancyScope::runAs(ATP_TENANT, fn () => DB::table('applications')->where('source', 'referral')->value('id'));
    atp($this->recruiter, 'POST', "/applications/{$refApp}/start-review")->assertOk();
    $mine = atp($staff, 'GET', '/me/referrals')->assertOk();
    $this->assertMatchesOpenApi($mine, 'get', '/me/referrals', 200);
    expect($mine->json('data.0'))->toMatchArray(['referred_name' => 'Rosa Quispe', 'status' => 'in_review'])->and($mine->json('data.0'))->not->toHaveKey('stage');
    atp($this->recruiter, 'POST', "/applications/{$refApp}/reject", ['reason_code' => 'profile_mismatch'])->assertOk();
    expect(atp($staff, 'GET', '/me/referrals')->json('data.0.status'))->toBe('closed');

    atp($this->admin, 'GET', '/me/internal-jobs')->assertForbidden();
    IdentityFixtures::disableModule(ATP_TENANT, 'recruiting');
    expect(atp($staff, 'GET', '/me/referrals')->assertForbidden()->json('error.code'))->toBe('module_not_enabled');
});

test('ATS-9 · los indicadores salen de los movimientos reales del tablero y cada uno trae su definición', function (): void {
    $id = atpOpenRequisition($this, 'Analista de datos');
    atpApply(atpSlug($id), ['answers' => []])->assertCreated();
    atpApply(atpSlug($id), ['email' => 'otro@correo.test', 'source' => 'job_board', 'answers' => []])->assertCreated();
    $apps = TenancyScope::runAs(ATP_TENANT, fn () => DB::table('applications')->orderBy('created_at')->pluck('id')->all());
    atp($this->recruiter, 'POST', "/applications/{$apps[0]}/start-review")->assertOk();
    $cost = atp($this->recruiter, 'POST', "/job-requisitions/{$id}/costs", ['concept' => 'Aviso destacado', 'category' => 'job_board', 'amount' => '350.00', 'incurred_on' => '2026-12-09']);
    $cost->assertCreated();
    $this->assertMatchesOpenApi($cost, 'post', '/job-requisitions/{id}/costs', 201);
    atp($this->recruiter, 'POST', "/job-requisitions/{$id}/costs", ['concept' => 'x', 'amount' => '-1', 'incurred_on' => '2026-12-09'])->assertStatus(422);
    $this->assertMatchesOpenApi(atp($this->recruiter, 'GET', "/job-requisitions/{$id}/costs")->assertOk(), 'get', '/job-requisitions/{id}/costs', 200);
    // Una contratación (la registra la oferta en M-ENT) para el costo por contratación y el tiempo de cobertura.
    TenancyScope::runAs(ATP_TENANT, function () use ($apps, $id): void {
        DB::table('applications')->where('id', $apps[0])->update(['status' => 'hired']);
        DB::table('job_requisitions')->where('id', $id)->update(['status' => 'filled', 'closed_at' => '2026-12-19 10:00:00']);
    });

    $m = atp($this->recruiter, 'GET', '/recruiting-metrics?requisition_id='.$id);
    $m->assertOk();
    $this->assertMatchesOpenApi($m, 'get', '/recruiting-metrics', 200);
    $ind = collect($m->json('data.indicators'))->keyBy('code');
    expect($ind['applications']['value'])->toBe('2')->and($ind['hires']['value'])->toBe('1')
        ->and($ind['cost_per_hire']['value'])->toBe('350.00')->and($ind['time_to_fill']['value'])->toBe('10.0')
        ->and($ind->every(fn ($i) => is_string($i['definition']) && $i['definition'] !== ''))->toBeTrue()
        ->and($m->json('funnel_definition') ?? $m->json('data.funnel_definition'))->not->toBe('');
    $funnel = collect($m->json('data.funnel'))->keyBy('stage_kind');
    expect($funnel['new']['applications'])->toBe(2)->and($funnel['screening']['applications'])->toBe(1)
        ->and(collect($m->json('data.sources'))->firstWhere('source', 'job_board')['applications'])->toBe(1);
    atp($this->recruiter, 'GET', '/recruiting-metrics?requisition_id=nada')->assertStatus(422);
    atp($this->employee, 'GET', '/recruiting-metrics')->assertForbidden();
    expect(atp($this->other, 'GET', '/recruiting-metrics')->assertOk()->json('data.indicators.1.value'))->toBe('0');
    atp($this->other, 'GET', "/job-requisitions/{$id}/costs")->assertNotFound();
});

/**
 * Relación laboral activa mínima (persona y asignación vigente con su jefe).
 *
 * @return array{0: string, 1: string}
 */
function atpEmployment(object $t, string $name, string $doc, ?string $managerEmployment = null): array
{
    return TenancyScope::runAs(ATP_TENANT, function () use ($t, $name, $doc, $managerEmployment): array {
        $person = (string) DB::table('people')->insertGetId(['tenant_id' => ATP_TENANT, 'first_names' => $name, 'paternal_surname' => 'Prueba']);
        $employment = (string) DB::table('employments')->insertGetId(['tenant_id' => ATP_TENANT, 'person_id' => $person, 'legal_entity_id' => $t->entity,
            'employee_code' => 'E'.$doc, 'status' => 'active', 'hire_date' => '2024-01-02']);
        DB::table('employment_assignments')->insert(['tenant_id' => ATP_TENANT, 'employment_id' => $employment,
            'job_profile_id' => $t->profile, 'org_unit_id' => $t->unit, 'site_id' => $t->site, 'manager_employment_id' => $managerEmployment,
            'work_modality' => 'onsite', 'valid_from' => '2024-01-02']);

        return [$person, $employment];
    });
}
