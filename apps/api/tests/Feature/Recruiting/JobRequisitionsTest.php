<?php

/**
 * ATS-1 a ATS-3 · Vacantes ligadas a posiciones (política de dotación, rango salarial con permiso), aprobación por flujo
 * y publicación por canales con bolsas externas por adaptador, y portal público de empleos con dirección propia y
 * datos estructurados. Caso feliz, permiso, módulo apagado, 422, aislamiento, transiciones inválidas y contrato.
 */

use App\Modules\Identity\Infrastructure\Models\Role;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Organization\Infrastructure\Models\JobProfile;
use App\Modules\Organization\Infrastructure\Models\LegalEntity;
use App\Modules\Organization\Infrastructure\Models\OrgUnit;
use App\Modules\Organization\Infrastructure\Models\Site;
use App\Modules\Organization\Infrastructure\Subscribers\PositionRecruitmentFromRequisitions;
use App\Modules\Recruiting\Infrastructure\Subscribers\SyncJobBoardPosting;
use App\Shared\Integrations\Fake\FakeJobBoardAdapter;
use App\Shared\Integrations\IntegrationManager;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\Models\OutboxEvent;
use App\Shared\Permissions\ModuleGate;
use App\Shared\Permissions\PermissionResolver;
use App\Shared\Tenancy\TenancyScope;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\IdentityFixtures;

uses(DatabaseTransactions::class);

const ATS_TENANT = 'aaaaaaaa-0a75-4000-8000-00000000000a';
const ATS_OTHER = 'bbbbbbbb-0a75-4000-8000-00000000000b';

beforeEach(function (): void {
    if (DB::getDriverName() !== 'pgsql') {
        test()->markTestSkipped('Requiere PostgreSQL.');
    }
    $this->travelTo(CarbonImmutable::parse('2026-12-08 10:00:00'));
    TenancyScope::clear();
    foreach ([ATS_TENANT => 'ats-org', ATS_OTHER => 'ats-otra'] as $id => $slug) {
        DB::table('tenants')->insertOrIgnore(['id' => $id, 'slug' => $slug, 'name' => 'Grupo '.$slug, 'status' => 'active', 'country_code' => 'PE', 'default_currency' => 'PEN']);
        DB::select('SELECT seed_tenant_defaults(?)', [$id]);
        TenancyScope::runAs($id, fn () => IdentityFixtures::enableAllModules());
    }
    $this->admin = atsUser(ATS_TENANT, 'admin_empresa', 'Ana Admin');
    $this->recruiter = atsUser(ATS_TENANT, 'recruiter', 'Rosa Reclutadora');
    $this->employee = atsUser(ATS_TENANT, 'empleado', 'Eva Empleada');
    $this->other = atsUser(ATS_OTHER, 'admin_empresa', 'Otra Admin');
    TenancyScope::runAs(ATS_TENANT, function (): void {
        $this->entity = LegalEntity::factory()->create()->id;
        $this->profile = JobProfile::factory()->create()->id;
        $this->unit = OrgUnit::factory()->create(['legal_entity_id' => $this->entity])->id;
        $this->site = Site::factory()->create(['legal_entity_id' => $this->entity, 'name' => 'Sede Miraflores'])->id;
    });
    $this->boards = new FakeJobBoardAdapter;
    app(IntegrationManager::class)->setJobBoardAdapter($this->boards);
});

afterEach(fn () => TenancyScope::clear());

function atsUser(string $tenant, string $role, string $name): User
{
    return TenancyScope::runAs($tenant, function () use ($role, $name): User {
        $u = User::factory()->create(['display_name' => $name]);
        $u->roleAssignments()->create(['role_id' => Role::query()->where('system_role_code', $role)->value('id')]);

        return $u;
    });
}

/** @param array<string, mixed> $body */
function atsCall(?User $user, string $method, string $path, array $body = [], string $tenant = ATS_TENANT): TestResponse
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

function atsPosition(object $t, string $status = 'approved', int $seats = 1): string
{
    return TenancyScope::runAs(ATS_TENANT, fn () => (string) DB::table('positions')->insertGetId(['tenant_id' => ATS_TENANT, 'code' => 'POS-'.Str::upper(Str::random(5)),
        'title' => 'Analista de planillas', 'job_profile_id' => $t->profile, 'org_unit_id' => $t->unit, 'site_id' => $t->site, 'legal_entity_id' => $t->entity,
        'status' => $status, 'seats' => $seats, 'valid_from' => '2026-01-01']));
}

/** @return array<string, mixed> */
function atsBody(object $t, string $position, array $extra = []): array
{
    return array_merge(['position_id' => $position, 'title' => 'Analista de planillas', 'description' => 'Calcula y revisa la planilla mensual.',
        'requirements' => 'Dos años de experiencia en planillas.', 'benefits_text' => 'Seguro EPS y horario flexible.', 'work_modality' => 'hybrid',
        'salary_min' => '3000.00', 'salary_max' => '3800.00', 'selection_team' => [$t->recruiter->id], 'recruiter_user_id' => $t->recruiter->id], $extra);
}

function atsDispatch(string $type, object $handler): void
{
    TenancyScope::runAs(ATS_TENANT, function () use ($type, $handler): void {
        foreach (OutboxEvent::query()->where('event_type', $type)->get() as $e) {
            $handler->handle($e);
        }
    });
}

test('ATS-1 · la vacante nace de una posición libre, toma su estructura y el rango salarial solo viaja con permiso', function (): void {
    $position = atsPosition($this);
    $created = atsCall($this->recruiter, 'POST', '/job-requisitions', atsBody($this, $position));
    $created->assertCreated();
    $this->assertMatchesOpenApi($created, 'post', '/job-requisitions', 201);
    $id = (string) $created->json('data.id');
    expect($created->json('data'))->toMatchArray(['status' => 'draft', 'code' => 'VAC-0001', 'position_id' => $position, 'legal_entity_id' => $this->entity,
        'job_profile_id' => $this->profile, 'org_unit_id' => $this->unit, 'site_id' => $this->site, 'selection_team' => [$this->recruiter->id]])
        ->and($created->json('data'))->not->toHaveKey('salary_range')
        ->and($created->json('data.allowed_actions'))->toBe(['submit', 'cancel']);
    // Quien ve sueldos ve el rango; el reclutador no, ni en el listado.
    $full = atsCall($this->admin, 'GET', "/job-requisitions/{$id}")->assertOk();
    $this->assertMatchesOpenApi($full, 'get', '/job-requisitions/{id}', 200);
    expect($full->json('data.salary_range.min.amount'))->toBe('3000.00')->and($full->json('data.salary_range.max.amount'))->toBe('3800.00');
    $list = atsCall($this->recruiter, 'GET', '/job-requisitions')->assertOk();
    $this->assertMatchesOpenApi($list, 'get', '/job-requisitions', 200);
    expect($list->json('data.0'))->not->toHaveKey('salary_range');
    // El rango no queda en claro en la auditoría.
    expect(TenancyScope::runAs(ATS_TENANT, fn () => json_encode(DB::table('audit_events')->where('entity_id', $id)->value('after_data'))))->not->toContain('3800');

    // Una posición tiene a lo sumo una vacante abierta; una congelada u ocupada no admite vacante.
    expect(atsCall($this->recruiter, 'POST', '/job-requisitions', atsBody($this, $position))->assertStatus(409)->json('error.code'))->toBe('position_has_requisition');
    atsCall($this->recruiter, 'POST', '/job-requisitions', atsBody($this, atsPosition($this, 'frozen')))->assertStatus(422);
    // Política de dotación activa: sin posición no se crea la vacante.
    TenancyScope::runAs(ATS_TENANT, fn () => DB::table('tenant_settings')->insert(['tenant_id' => ATS_TENANT, 'scope_kind' => 'legal_entity', 'legal_entity_id' => $this->entity,
        'parameter_code' => 'posiciones.contratar_solo_con_posicion', 'value' => json_encode(true), 'valid_from' => '2026-01-01']));
    $noPos = atsCall($this->recruiter, 'POST', '/job-requisitions', ['title' => 'Sin posición', 'legal_entity_id' => $this->entity, 'job_profile_id' => $this->profile, 'org_unit_id' => $this->unit]);
    $noPos->assertStatus(422);
    $this->assertMatchesOpenApi($noPos, 'post', '/job-requisitions', 422);
    expect($noPos->json('error.details.0.field'))->toBe('position_id');

    // Edición solo en borrador, sin tocar el estado; rango inválido 422.
    $patched = atsCall($this->recruiter, 'PATCH', "/job-requisitions/{$id}", ['openings' => 2, 'status' => 'open']);
    $patched->assertOk();
    $this->assertMatchesOpenApi($patched, 'patch', '/job-requisitions/{id}', 200);
    expect($patched->json('data.openings'))->toBe(2)->and($patched->json('data.status'))->toBe('draft');
    atsCall($this->recruiter, 'PATCH', "/job-requisitions/{$id}", ['salary_min' => '5000.00'])->assertStatus(422);

    // Permisos, aislamiento y módulo.
    atsCall($this->employee, 'POST', '/job-requisitions', atsBody($this, atsPosition($this)))->assertForbidden();
    atsCall($this->other, 'GET', "/job-requisitions/{$id}")->assertNotFound();
    atsCall($this->other, 'PATCH', "/job-requisitions/{$id}", ['openings' => 3])->assertNotFound();
    IdentityFixtures::disableModule(ATS_TENANT, 'recruiting');
    expect(atsCall($this->recruiter, 'GET', '/job-requisitions')->assertForbidden()->json('error.code'))->toBe('module_not_enabled');
});

test('ATS-2 · con flujo la vacante no se publica sin aprobación; publicar abre canales y bolsas, pone la posición en reclutamiento y despublicar la retira', function (): void {
    $flow = atsCall($this->admin, 'POST', '/approval-flows', ['name' => 'Vacantes', 'subject_type' => 'job_requisition',
        'steps' => ['levels' => [['mode' => 'sequential', 'approvers' => [['kind' => 'user', 'user_id' => $this->admin->id]]]]]]);
    $flow->assertCreated();
    atsCall($this->admin, 'POST', '/approval-flows/'.$flow->json('data.id').'/publish')->assertOk();
    $position = atsPosition($this);
    $id = (string) atsCall($this->recruiter, 'POST', '/job-requisitions', atsBody($this, $position))->assertCreated()->json('data.id');

    // Sin aprobación no se publica (RN-ATS-02).
    $early = atsCall($this->recruiter, 'POST', "/job-requisitions/{$id}/publish");
    $early->assertStatus(409);
    $this->assertMatchesOpenApi($early, 'post', '/job-requisitions/{id}/publish', 409);
    expect($early->json('error.code'))->toBe('invalid_transition');
    $sent = atsCall($this->recruiter, 'POST', "/job-requisitions/{$id}/submit")->assertOk();
    $this->assertMatchesOpenApi($sent, 'post', '/job-requisitions/{id}/submit', 200);
    expect($sent->json('data.status'))->toBe('pending_approval')->and($sent->json('data.managed_by_flow'))->toBeTrue()
        ->and($sent->json('data.allowed_actions'))->toBe(['cancel']);
    // Con flujo, la decisión no se toma por fuera.
    expect(atsCall($this->admin, 'POST', "/job-requisitions/{$id}/approve")->assertStatus(409)->json('error.code'))->toBe('managed_by_flow');
    $approval = TenancyScope::runAs(ATS_TENANT, fn () => (string) DB::table('workflow_instances')->where('subject_id', $id)->value('id'));
    atsCall($this->admin, 'POST', "/approval-requests/{$approval}/approve")->assertOk();
    expect(atsCall($this->admin, 'GET', "/job-requisitions/{$id}")->json('data.status'))->toBe('approved');

    // Publicar: portal propio, interno y una bolsa externa, con fecha de cierre.
    $published = atsCall($this->recruiter, 'POST', "/job-requisitions/{$id}/publish", ['channels' => ['career_site', 'internal', 'job_board'], 'job_boards' => ['fake_board'], 'closes_on' => '2026-12-31']);
    $published->assertOk();
    $this->assertMatchesOpenApi($published, 'post', '/job-requisitions/{id}/publish', 200);
    $postings = collect($published->json('data.postings'));
    expect($published->json('data.status'))->toBe('open')->and($postings)->toHaveCount(3)
        ->and($postings->firstWhere('channel', 'career_site')['url_path'])->toBe('/empleos/analista-de-planillas-vac-0001')
        ->and($postings->firstWhere('channel', 'career_site')['expires_at'])->toStartWith('2026-12-31');
    atsDispatch(DomainEventTypes::REQUISITION_PUBLISHED, app(PositionRecruitmentFromRequisitions::class));
    atsDispatch(DomainEventTypes::JOB_POSTING_SYNC_REQUESTED, app(SyncJobBoardPosting::class));
    atsDispatch(DomainEventTypes::JOB_POSTING_SYNC_REQUESTED, app(SyncJobBoardPosting::class));
    expect(TenancyScope::runAs(ATS_TENANT, fn () => DB::table('positions')->where('id', $position)->value('status')))->toBe('recruiting')
        ->and($this->boards->live)->toHaveCount(1);
    expect(atsCall(null, 'GET', '/public/careers')->assertOk()->json('data.jobs'))->toHaveCount(1);

    // Despublicar (pausar) la retira del portal de inmediato y de la bolsa.
    $held = atsCall($this->recruiter, 'POST', "/job-requisitions/{$id}/hold")->assertOk();
    expect($held->json('data.status'))->toBe('on_hold')->and(collect($held->json('data.postings'))->pluck('status')->unique()->all())->toBe(['paused'])
        ->and(atsCall(null, 'GET', '/public/careers')->json('data.jobs'))->toBe([]);
    atsCall(null, 'GET', '/public/careers/jobs/analista-de-planillas-vac-0001')->assertNotFound();
    atsDispatch(DomainEventTypes::JOB_POSTING_SYNC_REQUESTED, app(SyncJobBoardPosting::class));
    expect($this->boards->live)->toBe([]);
    // Reabrir reactiva las mismas ofertas.
    atsCall($this->recruiter, 'POST', "/job-requisitions/{$id}/publish")->assertOk();
    expect(atsCall(null, 'GET', '/public/careers')->json('data.jobs'))->toHaveCount(1);

    // Cancelar exige motivo y devuelve la posición a vacante.
    atsCall($this->recruiter, 'POST', "/job-requisitions/{$id}/cancel")->assertStatus(422);
    atsCall($this->recruiter, 'POST', "/job-requisitions/{$id}/cancel", ['reason' => 'Se reorganizó el área'])->assertOk()->assertJsonPath('data.status', 'cancelled');
    atsDispatch(DomainEventTypes::REQUISITION_CLOSED, app(PositionRecruitmentFromRequisitions::class));
    expect(TenancyScope::runAs(ATS_TENANT, fn () => DB::table('positions')->where('id', $position)->value('status')))->toBe('open')
        ->and(atsCall(null, 'GET', '/public/careers')->json('data.jobs'))->toBe([]);
    atsCall($this->employee, 'POST', "/job-requisitions/{$id}/publish")->assertForbidden();
    atsCall($this->other, 'POST', "/job-requisitions/{$id}/publish")->assertNotFound();
});

test('ATS-2 · sin flujo aprueba quien tiene el permiso; devolver pide motivo y vuelve a borrador', function (): void {
    $id = (string) atsCall($this->recruiter, 'POST', '/job-requisitions', atsBody($this, atsPosition($this), ['requirements' => '']))->assertCreated()->json('data.id');
    // Sin requisitos no se envía.
    atsCall($this->recruiter, 'POST', "/job-requisitions/{$id}/submit")->assertStatus(422);
    atsCall($this->recruiter, 'PATCH', "/job-requisitions/{$id}", ['requirements' => 'Excel avanzado'])->assertOk();
    atsCall($this->recruiter, 'POST', "/job-requisitions/{$id}/submit")->assertOk();
    atsCall($this->recruiter, 'POST', "/job-requisitions/{$id}/approve")->assertForbidden();
    atsCall($this->admin, 'POST', "/job-requisitions/{$id}/return")->assertStatus(422);
    $back = atsCall($this->admin, 'POST', "/job-requisitions/{$id}/return", ['reason' => 'Ajusta el rango'])->assertOk();
    $this->assertMatchesOpenApi($back, 'post', '/job-requisitions/{id}/return', 200);
    expect($back->json('data.status'))->toBe('draft')->and($back->json('data.return_reason'))->toBe('Ajusta el rango');
    atsCall($this->recruiter, 'POST', "/job-requisitions/{$id}/submit")->assertOk();
    $ok = atsCall($this->admin, 'POST', "/job-requisitions/{$id}/approve")->assertOk();
    $this->assertMatchesOpenApi($ok, 'post', '/job-requisitions/{id}/approve', 200);
    expect($ok->json('data.status'))->toBe('approved')->and($ok->json('data.approved_at'))->not->toBeNull();
    // Una bolsa externa sin elegir bolsas no se publica; una fecha de cierre pasada tampoco.
    atsCall($this->recruiter, 'POST', "/job-requisitions/{$id}/publish", ['channels' => ['job_board']])->assertStatus(422);
    atsCall($this->recruiter, 'POST', "/job-requisitions/{$id}/publish", ['closes_on' => '2026-01-01'])->assertStatus(422);
});

test('ATS-3 · el portal público muestra solo lo publicado de su organización, con dirección propia, metadatos y datos estructurados', function (): void {
    atsCall($this->admin, 'PATCH', '/career-site', ['title' => 'Trabaja con nosotros', 'intro' => 'Buscamos talento.', 'branding' => ['primary_color' => '#0A3D62']])->assertOk();
    TenancyScope::runAs(ATS_TENANT, fn () => DB::table('tenant_settings')->insert(['tenant_id' => ATS_TENANT, 'scope_kind' => 'organization',
        'parameter_code' => 'reclutamiento.mostrar_rango_salarial', 'value' => json_encode(true), 'valid_from' => '2026-01-01']));
    $id = (string) atsCall($this->recruiter, 'POST', '/job-requisitions', atsBody($this, atsPosition($this)))->assertCreated()->json('data.id');
    atsCall($this->recruiter, 'POST', "/job-requisitions/{$id}/submit")->assertOk();
    atsCall($this->admin, 'POST', "/job-requisitions/{$id}/approve")->assertOk();
    // Una vacante aprobada y no publicada no aparece.
    expect(atsCall(null, 'GET', '/public/careers')->assertOk()->json('data.jobs'))->toBe([]);
    atsCall($this->recruiter, 'POST', "/job-requisitions/{$id}/publish", ['show_salary' => true, 'closes_on' => '2026-12-31'])->assertOk();
    // Otra vacante solo interna nunca sale en el portal.
    $internal = (string) atsCall($this->recruiter, 'POST', '/job-requisitions', atsBody($this, atsPosition($this), ['internal' => true, 'title' => 'Jefe interno']))->json('data.id');
    atsCall($this->recruiter, 'POST', "/job-requisitions/{$internal}/submit")->assertOk();
    atsCall($this->admin, 'POST', "/job-requisitions/{$internal}/approve")->assertOk();
    atsCall($this->recruiter, 'POST', "/job-requisitions/{$internal}/publish", ['channels' => ['career_site']])->assertOk();

    $portal = atsCall(null, 'GET', '/public/careers')->assertOk();
    $this->assertMatchesOpenApi($portal, 'get', '/public/careers', 200);
    expect($portal->json('data.site'))->toMatchArray(['title' => 'Trabaja con nosotros', 'intro' => 'Buscamos talento.'])
        ->and($portal->json('data.jobs'))->toHaveCount(1)
        ->and($portal->json('data.jobs.0'))->toMatchArray(['title' => 'Analista de planillas', 'location' => 'Sede Miraflores', 'modality' => 'hybrid'])
        ->and($portal->json('data.jobs.0.salary_range.min.amount'))->toBe('3000.00');
    expect(atsCall(null, 'GET', '/public/careers?modality=remote')->json('data.jobs'))->toBe([])
        ->and(atsCall(null, 'GET', '/public/careers?q=planillas')->json('data.jobs'))->toHaveCount(1);
    $job = atsCall(null, 'GET', '/public/careers/jobs/analista-de-planillas-vac-0001')->assertOk();
    $this->assertMatchesOpenApi($job, 'get', '/public/careers/jobs/{slug}', 200);
    expect($job->json('data.structured_data'))->toMatchArray(['@type' => 'JobPosting', 'title' => 'Analista de planillas', 'datePosted' => '2026-12-08'])
        ->and($job->json('data.structured_data.hiringOrganization.name'))->toBe('Grupo ats-org')
        ->and($job->json('data.structured_data.validThrough'))->toStartWith('2026-12-31')
        ->and($job->json('data.structured_data.baseSalary.value.minValue'))->toBe('3000.00')
        ->and($job->json('data.seo.title'))->toBe('Analista de planillas')->and($job->json('data.requirements'))->toContain('planillas');
    $this->assertMatchesOpenApi(atsCall($this->recruiter, 'GET', '/career-site')->assertOk(), 'get', '/career-site', 200);

    // La otra organización no ve estas ofertas; vencida la fecha de cierre, la oferta sale sola.
    expect(atsCall(null, 'GET', '/public/careers', [], ATS_OTHER)->assertOk()->json('data.jobs'))->toBe([]);
    atsCall(null, 'GET', '/public/careers/jobs/analista-de-planillas-vac-0001', [], ATS_OTHER)->assertNotFound();
    $this->travelTo(CarbonImmutable::parse('2027-01-01 08:00:00'));
    expect(atsCall(null, 'GET', '/public/careers')->json('data.jobs'))->toBe([]);
    // Configurar el portal exige su permiso; con el módulo apagado el portal no existe.
    atsCall($this->employee, 'PATCH', '/career-site', ['title' => 'x'])->assertForbidden();
    atsCall($this->admin, 'PATCH', '/career-site', ['branding' => ['primary_color' => 'rojo']])->assertStatus(422);
    IdentityFixtures::disableModule(ATS_TENANT, 'recruiting');
    atsCall(null, 'GET', '/public/careers')->assertNotFound();
});
