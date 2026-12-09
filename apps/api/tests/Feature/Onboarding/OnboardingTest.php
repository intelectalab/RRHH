<?php

/**
 * ONB-1 a ONB-4 · Pre-ingreso, validación y alta, plantillas de onboarding y ejecución del proceso.
 * Hoy (travelTo): martes 8 de diciembre de 2026. El ingreso de prueba es el martes 15.
 */

use App\Modules\Identity\Infrastructure\Models\Role;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Onboarding\Application\TemplateService;
use App\Modules\Onboarding\Infrastructure\Models\OnboardingProcess;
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

const ONB_TENANT = 'aaaaaaaa-0b27-4000-8000-00000000000a';
const ONB_OTHER = 'bbbbbbbb-0b27-4000-8000-00000000000b';

beforeEach(function (): void {
    if (DB::getDriverName() !== 'pgsql') {
        test()->markTestSkipped('Requiere PostgreSQL.');
    }
    $this->travelTo(CarbonImmutable::parse('2026-12-08 10:00:00'));
    Storage::fake((string) config('files.disk', 's3'));
    TenancyScope::clear();
    foreach ([ONB_TENANT => 'onb-org', ONB_OTHER => 'onb-otra'] as $id => $slug) {
        DB::table('tenants')->insertOrIgnore(['id' => $id, 'slug' => $slug, 'name' => 'Grupo '.$slug, 'status' => 'active', 'country_code' => 'PE', 'default_currency' => 'PEN']);
        DB::select('SELECT seed_tenant_defaults(?)', [$id]);
        TenancyScope::runAs($id, fn () => IdentityFixtures::enableAllModules());
    }
    $this->admin = onbUser(ONB_TENANT, 'admin_empresa');
    $this->hr = onbUser(ONB_TENANT, 'rrhh');
    $this->outsider = onbUser(ONB_OTHER, 'rrhh');
    TenancyScope::runAs(ONB_TENANT, function (): void {
        $entity = LegalEntity::factory()->create();
        DB::table('legal_entity_regimes')->where('legal_entity_id', $entity->id)->update(['valid_from' => '2020-01-01']);
        $this->entity = $entity->id;
        $this->profile = JobProfile::factory()->create()->id;
        $this->unit = OrgUnit::factory()->create(['legal_entity_id' => $this->entity])->id;
        $this->site = Site::factory()->create(['legal_entity_id' => $this->entity])->id;
        $this->itRole = (string) Role::query()->where('system_role_code', 'admin_empresa')->value('id');
    });
    $options = onb($this->admin, 'get', '/employment-options')->assertOk();
    $this->contractType = collect($options->json('data.contract_types'))->firstWhere('code', 'indeterminado')['id'];
    // Jefa con cuenta, para resolver las tareas del jefe.
    $boss = onb($this->admin, 'post', '/employments', onbHireBody(['person' => ['first_names' => 'Marta', 'paternal_surname' => 'Jefa',
        'document_type' => 'dni', 'document_number' => '41000001'], 'hire_date' => '2024-01-02']))->assertCreated();
    $this->bossEmployment = (string) $boss->json('data.id');
    $this->boss = onbUser(ONB_TENANT, 'manager', (string) $boss->json('data.person_id'));
    $this->fake = new FakeEmailAdapter;
    app(IntegrationManager::class)->setEmailAdapter($this->fake);
});

afterEach(fn () => TenancyScope::clear());

function onbUser(string $tenant, string $role, ?string $personId = null): User
{
    return TenancyScope::runAs($tenant, function () use ($role, $personId): User {
        $u = User::factory()->create(['person_id' => $personId]);
        $u->roleAssignments()->create(['role_id' => Role::query()->where('system_role_code', $role)->value('id')]);

        return $u;
    });
}

/**
 * @param  array<string, mixed>  $body
 * @param  array<string, string>  $headers
 */
function onb(?User $user, string $method, string $path, array $body = [], array $headers = [], ?string $tenant = null): TestResponse
{
    TenancyScope::clear();
    app('auth')->forgetGuards();
    app(PermissionResolver::class)->forget();
    app(ModuleGate::class)->forget();
    $t = test();
    if ($user !== null) {
        $t = $t->actingAs($user, 'ayni');
    }

    return $t->withHeaders($headers + ['X-Tenant-Id' => $tenant ?? $user?->tenant_id ?? ONB_TENANT, 'Idempotency-Key' => (string) Str::uuid()])
        ->json($method, '/api/v1'.$path, $body);
}

/**
 * @param  array<string, mixed>  $extra
 * @return array<string, mixed>
 */
function onbHireBody(array $extra = []): array
{
    $t = test();

    return array_replace(['legal_entity_id' => $t->entity, 'hire_date' => '2026-12-15', 'job_profile_id' => $t->profile, 'org_unit_id' => $t->unit,
        'site_id' => $t->site, 'contract_type_id' => $t->contractType], $extra);
}

/** Corre los suscriptores de los eventos pendientes de un tipo (como el despachador del outbox). */
function onbDispatch(string $type): int
{
    $events = TenancyScope::runAs(ONB_TENANT, fn () => OutboxEvent::query()->where('event_type', $type)->orderBy('created_at')->get());
    foreach ($events as $event) {
        foreach (app(OutboxService::class)->getSubscribersFor($event->event_type) as $subscriber) {
            $subscriber->handle($event);
        }
    }
    TenancyScope::clear();

    return $events->count();
}

/** Plantilla activa con tareas de RRHH, jefe, TI y del colaborador. */
function onbTemplate(User $hr): string
{
    $t = test();
    $created = onb($hr, 'post', '/onboarding-templates', ['name' => 'Ingreso general', 'legal_entity_id' => $t->entity, 'tasks' => [
        ['title' => 'Preparar puesto y accesos', 'milestone' => 'pre_start', 'assignee_kind' => 'it', 'assignee_role_id' => $t->itRole, 'task_kind' => 'access_grant'],
        ['title' => 'Bienvenida del jefe', 'milestone' => 'day_1', 'assignee_kind' => 'manager', 'task_kind' => 'meeting', 'weight' => 2],
        ['title' => 'Firmar contrato', 'milestone' => 'day_1', 'assignee_kind' => 'hr', 'task_kind' => 'document_signature'],
        ['title' => 'Completar perfil', 'milestone' => 'week_1', 'assignee_kind' => 'new_hire', 'task_kind' => 'form', 'is_required' => false],
    ]])->assertCreated();
    $id = (string) $created->json('data.id');
    onb($hr, 'post', "/onboarding-templates/{$id}/publish")->assertOk();

    return $id;
}

test('ONB-3 · plantilla versionada por hitos y responsables; se prueba con un ingreso de ejemplo y se asigna sola', function (): void {
    $created = onb($this->hr, 'post', '/onboarding-templates', ['name' => 'Ingreso planta', 'legal_entity_id' => $this->entity, 'site_id' => $this->site, 'tasks' => [
        ['title' => 'Entrega de EPP', 'milestone' => 'day_1', 'assignee_kind' => 'hr', 'task_kind' => 'asset_delivery'],
        ['title' => 'Reunión de 30 días', 'milestone' => 'day_30', 'assignee_kind' => 'manager', 'task_kind' => 'meeting'],
        ['title' => 'Cuentas de sistemas', 'milestone' => 'pre_start', 'assignee_kind' => 'it', 'assignee_role_id' => $this->itRole, 'task_kind' => 'access_grant'],
        ['title' => 'Encuesta de la primera semana', 'milestone' => 'week_1', 'assignee_kind' => 'new_hire', 'task_kind' => 'survey'],
    ]]);
    $this->assertMatchesOpenApi($created, 'post', '/onboarding-templates', 201);
    $id = (string) $created->json('data.id');
    expect($created->json('data.status'))->toBe('draft')->and($created->json('data.version'))->toBe(1)
        ->and(array_column($created->json('data.tasks'), 'offset_days'))->toBe([0, 30, -7, 6])
        ->and($created->json('data.allowed_actions'))->toBe(['publish', 'retire']);

    $this->assertMatchesOpenApi(onb($this->hr, 'post', '/onboarding-templates', ['name' => '']), 'post', '/onboarding-templates', 422);
    $badRole = onb($this->hr, 'post', '/onboarding-templates', ['name' => 'Sin rol', 'tasks' => [['title' => 'X', 'milestone' => 'day_1', 'assignee_kind' => 'it']]]);
    expect($badRole->status())->toBe(422)->and($badRole->json('error.details.0.field') ?? json_encode($badRole->json()))->toContain('assignee_role_id');

    $preview = onb($this->hr, 'post', "/onboarding-templates/{$id}/preview", ['hire_date' => '2026-12-15', 'manager_employment_id' => $this->bossEmployment]);
    $this->assertMatchesOpenApi($preview, 'post', '/onboarding-templates/{id}/preview', 200);
    expect(array_column($preview->json('data.tasks'), 'due_on'))->toBe(['2026-12-08', '2026-12-15', '2026-12-21', '2027-01-14'])
        ->and(collect($preview->json('data.tasks'))->firstWhere('assignee_kind', 'manager')['assignee_name'])->toBe($this->boss->display_name)
        ->and(collect($preview->json('data.tasks'))->firstWhere('assignee_kind', 'hr')['assignee_name'])->not->toBeNull();

    $pub = onb($this->hr, 'post', "/onboarding-templates/{$id}/publish");
    $this->assertMatchesOpenApi($pub, 'post', '/onboarding-templates/{id}/publish', 200);
    expect($pub->json('data.status'))->toBe('active')->and($pub->json('data.allowed_actions'))->toBe(['retire', 'new_version']);
    // Activa: no se edita; el estado no se cambia por PATCH.
    $this->assertMatchesOpenApi(onb($this->hr, 'patch', "/onboarding-templates/{$id}", ['name' => 'Otro']), 'patch', '/onboarding-templates/{id}', 409);
    expect(onb($this->hr, 'patch', "/onboarding-templates/{$id}", ['status' => 'draft'])->status())->toBe(422);
    $this->assertMatchesOpenApi(onb($this->hr, 'post', "/onboarding-templates/{$id}/publish"), 'post', '/onboarding-templates/{id}/publish', 409);

    $v2 = onb($this->hr, 'post', "/onboarding-templates/{$id}/new-version");
    $this->assertMatchesOpenApi($v2, 'post', '/onboarding-templates/{id}/new-version', 201);
    $v2id = (string) $v2->json('data.id');
    expect($v2->json('data.version'))->toBe(2)->and($v2->json('data.tasks_count'))->toBe(4);
    expect(onb($this->hr, 'post', "/onboarding-templates/{$id}/new-version")->status())->toBe(409);
    $edit = onb($this->hr, 'patch', "/onboarding-templates/{$v2id}", ['name' => 'Ingreso planta v2']);
    $this->assertMatchesOpenApi($edit, 'patch', '/onboarding-templates/{id}', 200);
    onb($this->hr, 'post', "/onboarding-templates/{$v2id}/publish")->assertOk();
    expect(onb($this->hr, 'get', "/onboarding-templates/{$id}")->json('data.status'))->toBe('inactive');

    $list = onb($this->hr, 'get', '/onboarding-templates?filter[status]=active');
    $this->assertMatchesOpenApi($list, 'get', '/onboarding-templates', 200);
    expect(array_column($list->json('data'), 'id'))->toBe([$v2id]);
    $this->assertMatchesOpenApi(onb($this->hr, 'get', '/onboarding-templates?filter[status]=x'), 'get', '/onboarding-templates', 400);

    // RN-ONB-01 · La de la sede gana a la por defecto de la empresa.
    TenancyScope::runAs(ONB_TENANT, function () use ($v2id): void {
        $svc = app(TemplateService::class);
        expect($svc->match(['legal_entity_id' => $this->entity, 'site_id' => $this->site])?->id)->toBe($v2id)
            ->and($svc->match(['legal_entity_id' => $this->entity, 'site_id' => (string) Str::uuid()]))->toBeNull();
    });

    // Sin permiso y aislamiento.
    $employee = onbUser(ONB_TENANT, 'empleado');
    $this->assertMatchesOpenApi(onb($employee, 'post', '/onboarding-templates', ['name' => 'X']), 'post', '/onboarding-templates', 403);
    $this->assertMatchesOpenApi(onb($this->outsider, 'get', "/onboarding-templates/{$v2id}"), 'get', '/onboarding-templates/{id}', 404);
});

test('RN-ONB-09 · la plantilla por defecto de una empresa peruana trae las tareas de cumplimiento; quitarlas exige motivo', function (): void {
    $created = onb($this->hr, 'post', '/onboarding-templates', ['name' => 'Por defecto', 'legal_entity_id' => $this->entity, 'is_default' => true, 'tasks' => [
        ['title' => 'Bienvenida', 'milestone' => 'day_1', 'assignee_kind' => 'manager', 'task_kind' => 'meeting'],
    ]])->assertCreated();
    $id = (string) $created->json('data.id');
    $compliance = collect($created->json('data.tasks'))->where('is_compliance', true);
    expect($compliance->pluck('compliance_code')->sort()->values()->all())->toBe(['capacitacion_hostigamiento', 'induccion_sst', 'politica_salarial', 'reglamento_interno', 't_registro', 'vida_ley']);

    $kept = collect($created->json('data.tasks'))->reject(fn ($t) => $t['compliance_code'] === 't_registro')->values()->all();
    $without = onb($this->hr, 'patch', "/onboarding-templates/{$id}", ['tasks' => $kept]);
    $this->assertMatchesOpenApi($without, 'patch', '/onboarding-templates/{id}', 422);
    $with = onb($this->hr, 'patch', "/onboarding-templates/{$id}", ['tasks' => $kept, 'compliance_removal_reason' => 'El alta en T-Registro la hace el estudio contable externo.']);
    $with->assertOk();
    expect($with->json('data.tasks_count'))->toBe(6);
    $audit = TenancyScope::runAs(ONB_TENANT, fn () => DB::table('audit_events')->where('action', 'onboarding.template.compliance_removed')->where('entity_id', $id)->first());
    expect($audit)->not->toBeNull()->and($audit->reason)->toContain('estudio contable');
});

test('ONB-1 · ONB-2 · pre-ingreso sin correo corporativo: enlace, documento y código; RRHH ve el avance, observa, aprueba y confirma el alta', function (): void {
    onbTemplate($this->hr);
    $invite = onb($this->hr, 'post', '/onboarding-processes', [
        'person' => ['first_names' => 'Lucía', 'paternal_surname' => 'Ramos', 'maternal_surname' => 'Torres', 'document_type' => 'dni', 'document_number' => '47120001',
            'personal_email' => 'lucia.ramos@correo.pe', 'mobile_phone' => '+51987654321'],
        'hire' => onbHireBody(['manager_employment_id' => $this->bossEmployment]),
        'documents' => [['code' => 'documento_identidad', 'title' => 'DNI por ambos lados'], ['code' => 'antecedentes', 'title' => 'Certificado de antecedentes']],
    ]);
    $this->assertMatchesOpenApi($invite, 'post', '/onboarding-processes', 201);
    $pid = (string) $invite->json('data.id');
    expect($invite->json('data.status'))->toBe('preboarding')->and($invite->json('data.person_name'))->toBe('Lucía Ramos Torres')
        ->and($invite->json('data.preboarding.status'))->toBe('invited')->and($invite->json('data.preboarding.completion'))->toBe(0);
    // Un segundo pre-ingreso del mismo documento: 409.
    expect(onb($this->hr, 'post', '/onboarding-processes', ['person' => ['first_names' => 'L', 'paternal_surname' => 'R', 'document_type' => 'dni',
        'document_number' => '47120001', 'personal_email' => 'x@correo.pe'], 'hire' => onbHireBody()])->status())->toBe(409);

    // El enlace llega al correo personal.
    onbDispatch(DomainEventTypes::PREBOARDING_INVITED);
    expect($this->fake->getSent())->toHaveCount(1)->and($this->fake->getSent()[0]['to'])->toBe('lucia.ramos@correo.pe');
    preg_match('#/preingreso/([A-Za-z0-9]+)#', $this->fake->getSent()[0]['body'], $m);
    $token = $m[1];

    $public = onb(null, 'get', "/preboarding/{$token}");
    $this->assertMatchesOpenApi($public, 'get', '/preboarding/{token}', 200);
    expect($public->json('data.first_name'))->toBe('Lucía')->and($public->json('data.hire_date'))->toBe('2026-12-15')->and($public->json('data'))->not->toHaveKey('personal');
    $this->assertMatchesOpenApi(onb(null, 'get', '/preboarding/otro-token'), 'get', '/preboarding/{token}', 404);
    // Otra organización (otro host) no encuentra el enlace.
    expect(onb(null, 'get', "/preboarding/{$token}", tenant: ONB_OTHER)->status())->toBe(404);

    $wrong = onb(null, 'post', "/preboarding/{$token}/verification-code", ['document_type' => 'dni', 'document_number' => '47120002']);
    $this->assertMatchesOpenApi($wrong, 'post', '/preboarding/{token}/verification-code', 422);
    $code = onb(null, 'post', "/preboarding/{$token}/verification-code", ['document_type' => 'dni', 'document_number' => '47120001']);
    $this->assertMatchesOpenApi($code, 'post', '/preboarding/{token}/verification-code', 200);
    onbDispatch(DomainEventTypes::PREBOARDING_CODE_REQUESTED);
    preg_match('/\b(\d{6})\b/', $this->fake->getSent()[1]['body'], $c);
    $this->assertMatchesOpenApi(onb(null, 'post', "/preboarding/{$token}/session", ['code' => $c[1] === '000000' ? '111111' : '000000']), 'post', '/preboarding/{token}/session', 422);
    $session = onb(null, 'post', "/preboarding/{$token}/session", ['code' => $c[1]]);
    $this->assertMatchesOpenApi($session, 'post', '/preboarding/{token}/session', 200);
    $h = ['X-Preboarding-Session' => (string) $session->json('data.session_token')];
    $this->assertMatchesOpenApi(onb(null, 'get', "/preboarding/{$token}/form"), 'get', '/preboarding/{token}/form', 401);

    $saved = onb(null, 'put', "/preboarding/{$token}/form", [
        'personal' => ['birth_date' => '1996-05-20', 'nationality_code' => 'PE', 'marital_status' => 'single', 'address' => ['address' => 'Av. Arequipa 1234, Lince', 'district_code' => '150116']],
        'emergency_contact' => ['full_name' => 'Rosa Torres', 'relationship' => 'madre', 'phone' => '+51912345678'],
    ], $h);
    $this->assertMatchesOpenApi($saved, 'put', '/preboarding/{token}/form', 200);
    $this->assertMatchesOpenApi(onb(null, 'put', "/preboarding/{$token}/form", ['personal' => ['birth_date' => '2030-01-01']], $h), 'put', '/preboarding/{token}/form', 422);
    $pdf = base64_encode('%PDF-1.4 documento de prueba');
    foreach (['documento_identidad', 'antecedentes'] as $doc) {
        $up = onb(null, 'post', "/preboarding/{$token}/documents/{$doc}", ['file_base64' => $pdf, 'file_name' => $doc.'.pdf', 'mime' => 'application/pdf'], $h);
        $this->assertMatchesOpenApi($up, 'post', '/preboarding/{token}/documents/{code}', 200);
    }
    // RRHH ve el avance de lo solicitado sin abrir datos sensibles.
    $progress = onb($this->hr, 'get', "/onboarding-processes/{$pid}");
    $this->assertMatchesOpenApi($progress, 'get', '/onboarding-processes/{id}', 200);
    expect($progress->json('data.preboarding.completion'))->toBe(80)->and($progress->json('data.preboarding.documents.uploaded'))->toBe(2)
        ->and(json_encode($progress->json('data')))->not->toContain('Arequipa');

    $sent = onb(null, 'post', "/preboarding/{$token}/submit", [], $h);
    $this->assertMatchesOpenApi($sent, 'post', '/preboarding/{token}/submit', 200);
    expect($sent->json('data.status'))->toBe('submitted');
    $this->assertMatchesOpenApi(onb(null, 'put', "/preboarding/{$token}/form", ['emergency_contact' => ['full_name' => 'Otro', 'phone' => '999999999']], $h), 'put', '/preboarding/{token}/form', 409);

    // RRHH revisa: la lectura de los datos sensibles queda registrada.
    $review = onb($this->hr, 'get', "/onboarding-processes/{$pid}/preboarding");
    $this->assertMatchesOpenApi($review, 'get', '/onboarding-processes/{id}/preboarding', 200);
    expect($review->json('data.personal.address.address'))->toBe('Av. Arequipa 1234, Lince')->and($review->json('data.identity.document_number'))->toBe('47120001');
    expect(TenancyScope::runAs(ONB_TENANT, fn () => DB::table('data_access_logs')->where('entity_type', 'PreboardingSubmission')->where('user_id', $this->hr->id)->count()))->toBe(1);
    $this->assertMatchesOpenApi(onb($this->boss, 'get', "/onboarding-processes/{$pid}/preboarding"), 'get', '/onboarding-processes/{id}/preboarding', 403);

    // Un documento observado vuelve al futuro colaborador con el motivo.
    $docs = collect($review->json('data.documents'));
    $antecedentes = (string) $docs->firstWhere('code', 'antecedentes')['id'];
    $observe = onb($this->hr, 'post', "/onboarding-processes/{$pid}/preboarding/documents/{$antecedentes}/review", ['decision' => 'observe', 'reason' => 'El certificado tiene más de tres meses.']);
    $this->assertMatchesOpenApi($observe, 'post', '/onboarding-processes/{id}/preboarding/documents/{document_id}/review', 200);
    expect(onb($this->hr, 'post', "/onboarding-processes/{$pid}/preboarding/documents/{$antecedentes}/review", ['decision' => 'observe'])->status())->toBe(422);
    onbDispatch(DomainEventTypes::PREBOARDING_OBSERVED);
    expect(collect($this->fake->getSent())->last()['body'])->toContain('más de tres meses');
    $form = onb(null, 'get', "/preboarding/{$token}/form", [], $h);
    $this->assertMatchesOpenApi($form, 'get', '/preboarding/{token}/form', 200);
    expect($form->json('data.status'))->toBe('rejected')
        ->and(collect($form->json('data.documents'))->firstWhere('code', 'antecedentes')['observation'])->toBe('El certificado tiene más de tres meses.');
    // Solo lo observado se corrige.
    expect(onb(null, 'post', "/preboarding/{$token}/documents/documento_identidad", ['file_base64' => $pdf, 'file_name' => 'x.pdf', 'mime' => 'application/pdf'], $h)->status())->toBe(409);
    onb(null, 'post', "/preboarding/{$token}/documents/antecedentes", ['file_base64' => $pdf, 'file_name' => 'antecedentes-nuevo.pdf', 'mime' => 'application/pdf'], $h)->assertOk();
    onb(null, 'post', "/preboarding/{$token}/submit", [], $h)->assertOk();

    // Sin todo aprobado no hay alta.
    $early = onb($this->hr, 'post', "/onboarding-processes/{$pid}/confirm-hire");
    $this->assertMatchesOpenApi($early, 'post', '/onboarding-processes/{id}/confirm-hire', 422);
    foreach (['personal', 'emergency_contact'] as $section) {
        $r = onb($this->hr, 'post', "/onboarding-processes/{$pid}/preboarding/review", ['section' => $section, 'decision' => 'approve']);
        $this->assertMatchesOpenApi($r, 'post', '/onboarding-processes/{id}/preboarding/review', 200);
    }
    foreach ($docs as $d) {
        onb($this->hr, 'post', "/onboarding-processes/{$pid}/preboarding/documents/{$d['id']}/review", ['decision' => 'approve'])->assertOk();
    }
    $file = onb($this->hr, 'get', "/onboarding-processes/{$pid}/preboarding/documents/{$antecedentes}/file");
    $file->assertOk();
    expect($file->getContent())->toContain('%PDF');
    $approved = onb($this->hr, 'get', "/onboarding-processes/{$pid}/preboarding")->json('data.review.personal');
    expect($approved['status'])->toBe('approved')->and($approved['by'])->toBe($this->hr->id);

    $hire = onb($this->hr, 'post', "/onboarding-processes/{$pid}/confirm-hire", ['employee_code' => 'LRAMOS']);
    $this->assertMatchesOpenApi($hire, 'post', '/onboarding-processes/{id}/confirm-hire', 200);
    $employment = (string) $hire->json('data.employment_id');
    expect($employment)->not->toBe('')->and($hire->json('data.applied'))->toBe(['address', 'emergency_contact']);
    // El alta emite employee.hired; los datos están en la ficha y los documentos en el legajo.
    TenancyScope::runAs(ONB_TENANT, function () use ($employment, $hire): void {
        expect(OutboxEvent::query()->where('event_type', DomainEventTypes::EMPLOYEE_HIRED)->where('aggregate_id', $employment)->count())->toBe(1)
            ->and(DB::table('employments')->where('id', $employment)->value('status'))->toBe('pending')
            ->and(DB::table('emergency_contacts')->where('person_id', $hire->json('data.person_id'))->value('full_name'))->toBe('Rosa Torres')
            ->and(DB::table('person_addresses')->where('person_id', $hire->json('data.person_id'))->where('is_current', true)->count())->toBe(1)
            ->and(DB::table('documents')->where('employment_id', $employment)->where('subject_type', 'preboarding_document')->count())->toBe(2);
    });
    // El enlace ya no vale.
    expect(onb(null, 'get', "/preboarding/{$token}")->status())->toBe(404);

    // employee.hired inicia el onboarding desde la plantilla (una sola vez).
    onbDispatch(DomainEventTypes::EMPLOYEE_HIRED);
    onbDispatch(DomainEventTypes::EMPLOYEE_HIRED);
    $started = onb($this->hr, 'get', "/onboarding-processes/{$pid}");
    expect($started->json('data.status'))->toBe('in_progress')->and($started->json('data.tasks_total'))->toBe(4)
        ->and($started->json('data.template_name'))->toBe('Ingreso general');
});

test('ONB-4 · el alta directa crea su proceso sin intervención y cada responsable ve y completa sus tareas', function (): void {
    onbTemplate($this->hr);
    $hire = onb($this->admin, 'post', '/employments', onbHireBody(['person' => ['first_names' => 'Pedro', 'paternal_surname' => 'Directo',
        'document_type' => 'dni', 'document_number' => '47220001'], 'manager_employment_id' => $this->bossEmployment]))->assertCreated();
    $employment = (string) $hire->json('data.id');
    onbDispatch(DomainEventTypes::EMPLOYEE_HIRED);
    $pid = (string) TenancyScope::runAs(ONB_TENANT, fn () => OnboardingProcess::query()->where('employment_id', $employment)->value('id'));
    expect($pid)->not->toBe('');

    $show = onb($this->hr, 'get', "/onboarding-processes/{$pid}");
    $this->assertMatchesOpenApi($show, 'get', '/onboarding-processes/{id}', 200);
    $tasks = collect($show->json('data.tasks'));
    expect($show->json('data.status'))->toBe('in_progress')->and($tasks->pluck('due_on')->all())->toBe(['2026-12-08', '2026-12-15', '2026-12-15', '2026-12-21'])
        ->and($tasks->firstWhere('assignee_kind', 'manager')['assignee_user_id'])->toBe($this->boss->id)
        ->and($show->json('data.allowed_actions'))->toBe(['pause', 'complete', 'cancel']);

    // La tarea del jefe aparece en su bandeja de pendientes.
    $inbox = onb($this->boss, 'get', '/inbox');
    $inbox->assertOk();
    // (La jefa también ve «Completar perfil» de su propio onboarding: su alta de prueba también emitió employee.hired.)
    expect(collect($inbox->json('data.items'))->where('kind', 'onboarding_task')->where('subtitle', 'Pedro Directo')->pluck('title')->all())->toBe(['Bienvenida del jefe']);
    $bossTask = (string) $tasks->firstWhere('assignee_kind', 'manager')['id'];
    $hrTask = (string) $tasks->firstWhere('assignee_kind', 'hr')['id'];

    // El jefe no completa la tarea de RRHH; sí la suya.
    $this->assertMatchesOpenApi(onb($this->boss, 'post', "/onboarding-processes/{$pid}/tasks/{$hrTask}/complete"), 'post', '/onboarding-processes/{id}/tasks/{task_id}/complete', 403);
    $done = onb($this->boss, 'post', "/onboarding-processes/{$pid}/tasks/{$bossTask}/complete", ['note' => 'Recorrido por la planta.']);
    $this->assertMatchesOpenApi($done, 'post', '/onboarding-processes/{id}/tasks/{task_id}/complete', 200);
    // Avance ponderado sobre las obligatorias (ONB-5): 2 de 4 («Completar perfil» es opcional).
    expect($done->json('data.progress'))->toBe(50);
    $this->assertMatchesOpenApi(onb($this->boss, 'post', "/onboarding-processes/{$pid}/tasks/{$bossTask}/complete"), 'post', '/onboarding-processes/{id}/tasks/{task_id}/complete', 409);

    // No se cierra con obligatorias pendientes.
    $this->assertMatchesOpenApi(onb($this->hr, 'post', "/onboarding-processes/{$pid}/complete"), 'post', '/onboarding-processes/{id}/complete', 422);
    $skip = onb($this->hr, 'post', "/onboarding-processes/{$pid}/tasks/{$hrTask}/skip", ['reason' => 'Firmado en el pre-ingreso.']);
    $this->assertMatchesOpenApi($skip, 'post', '/onboarding-processes/{id}/tasks/{task_id}/skip', 200);
    $itTask = (string) $tasks->firstWhere('assignee_kind', 'it')['id'];
    onb($this->admin, 'post', "/onboarding-processes/{$pid}/tasks/{$itTask}/complete")->assertOk();

    // Pausar y reanudar corren las fechas pendientes.
    $pause = onb($this->hr, 'post', "/onboarding-processes/{$pid}/pause", ['reason' => 'Licencia médica']);
    $this->assertMatchesOpenApi($pause, 'post', '/onboarding-processes/{id}/pause', 200);
    $this->assertMatchesOpenApi(onb($this->hr, 'post', "/onboarding-processes/{$pid}/pause", ['reason' => 'otra']), 'post', '/onboarding-processes/{id}/pause', 409);
    $this->travel(3)->days();
    $resume = onb($this->hr, 'post', "/onboarding-processes/{$pid}/resume");
    $this->assertMatchesOpenApi($resume, 'post', '/onboarding-processes/{id}/resume', 200);
    expect(collect($resume->json('data.tasks'))->firstWhere('assignee_kind', 'new_hire')['due_on'])->toBe('2026-12-24');

    $close = onb($this->hr, 'post', "/onboarding-processes/{$pid}/complete");
    $this->assertMatchesOpenApi($close, 'post', '/onboarding-processes/{id}/complete', 200);
    expect($close->json('data.status'))->toBe('completed');
    $this->assertMatchesOpenApi(onb($this->hr, 'post', "/onboarding-processes/{$pid}/cancel", ['reason' => 'x x x']), 'post', '/onboarding-processes/{id}/cancel', 409);

    $list = onb($this->hr, 'get', '/onboarding-processes?filter[status]=completed');
    $this->assertMatchesOpenApi($list, 'get', '/onboarding-processes', 200);
    expect(array_column($list->json('data'), 'id'))->toBe([$pid]);
    $this->assertMatchesOpenApi(onb($this->outsider, 'get', "/onboarding-processes/{$pid}"), 'get', '/onboarding-processes/{id}', 404);
});

test('RN-ONB-07 · el ingreso anulado cancela el proceso y anula sus tareas; con el módulo apagado no hay onboarding', function (): void {
    onbTemplate($this->hr);
    $hire = onb($this->admin, 'post', '/employments', onbHireBody(['person' => ['first_names' => 'Ana', 'paternal_surname' => 'Anulada',
        'document_type' => 'dni', 'document_number' => '47320001']]))->assertCreated();
    $employment = (string) $hire->json('data.id');
    onbDispatch(DomainEventTypes::EMPLOYEE_HIRED);
    onb($this->admin, 'post', "/employments/{$employment}/cancel", ['reason' => 'No se presentó'])->assertOk();
    onbDispatch(DomainEventTypes::EMPLOYEE_HIRE_CANCELLED);
    TenancyScope::runAs(ONB_TENANT, function () use ($employment): void {
        $p = OnboardingProcess::query()->where('employment_id', $employment)->sole();
        expect($p->status)->toBe('cancelled')
            ->and(DB::table('onboarding_tasks')->where('onboarding_process_id', $p->id)->where('status', '!=', 'skipped')->count())->toBe(0);
    });

    TenancyScope::runAs(ONB_TENANT, fn () => DB::table('tenant_modules')->where('module_code', 'onboarding')->update(['status' => 'inactive']));
    $this->assertMatchesOpenApi(onb($this->hr, 'get', '/onboarding-processes'), 'get', '/onboarding-processes', 403);
    expect(onb($this->hr, 'get', '/onboarding-processes')->json('error.code'))->toBe('module_not_enabled');
    $this->assertMatchesOpenApi(onb(null, 'get', '/preboarding/cualquiera'), 'get', '/preboarding/{token}', 403);
});

test('ONB-5 · avance sobre las obligatorias, tablero con atrasados y su causa, hitos 30/60/90 y avisos de tareas vencidas (RN-ONB-08)', function (): void {
    onbTemplate($this->hr);
    $hire = onb($this->admin, 'post', '/employments', onbHireBody(['person' => ['first_names' => 'Rosa', 'paternal_surname' => 'Nueva',
        'document_type' => 'dni', 'document_number' => '47420001'], 'manager_employment_id' => $this->bossEmployment]))->assertCreated();
    $employment = (string) $hire->json('data.id');
    $rosa = onbUser(ONB_TENANT, 'empleado', (string) $hire->json('data.person_id'));
    onbDispatch(DomainEventTypes::EMPLOYEE_HIRED);
    $pid = (string) TenancyScope::runAs(ONB_TENANT, fn () => OnboardingProcess::query()->where('employment_id', $employment)->value('id'));

    // Hitos desde el ingreso (15/12): 30, 60 y 90 días. El avance cuenta solo las obligatorias.
    $show = onb($this->hr, 'get', "/onboarding-processes/{$pid}");
    $this->assertMatchesOpenApi($show, 'get', '/onboarding-processes/{id}', 200);
    expect(array_column($show->json('data.checkpoints'), 'due_on'))->toBe(['2027-01-14', '2027-02-13', '2027-03-15'])
        ->and($show->json('data.required_total'))->toBe(3)->and($show->json('data.delayed'))->toBeFalse();

    // El 20/12 vencieron las tres obligatorias: tablero con la causa y avisos (una vez cada uno).
    $this->travelTo(CarbonImmutable::parse('2026-12-20 09:00:00'));
    $dash = onb($this->hr, 'get', '/onboarding-dashboard');
    $this->assertMatchesOpenApi($dash, 'get', '/onboarding-dashboard', 200);
    $row = collect($dash->json('data.delayed'))->firstWhere('id', $pid);
    expect($dash->json('data.counts.in_progress'))->toBeGreaterThanOrEqual(1)
        ->and(collect($row['delay_causes'])->pluck('title')->sort()->values()->all())->toBe(['Bienvenida del jefe', 'Firmar contrato', 'Preparar puesto y accesos'])
        ->and(collect($row['delay_causes'])->firstWhere('title', 'Bienvenida del jefe'))->toMatchArray(['kind' => 'task', 'days' => 5, 'assignee_name' => $this->boss->display_name]);
    $this->assertMatchesOpenApi(onb($rosa, 'get', '/onboarding-dashboard'), 'get', '/onboarding-dashboard', 403);

    Artisan::call('onboarding:remind-overdue', ['--date' => '2026-12-20']);
    Artisan::call('onboarding:remind-overdue', ['--date' => '2026-12-20']);
    TenancyScope::runAs(ONB_TENANT, function () use ($pid): void {
        $sent = fn (string $category, string $user): int => DB::table('notifications')->where('category', $category)->where('recipient_user_id', $user)
            ->where('subject_type', 'onboarding_process')->where('subject_id', $pid)->count();
        expect($sent('onboarding.task_overdue', $this->boss->id))->toBe(1)
            // Escalada al jefe del nuevo colaborador y a RRHH (5 y 12 días ≥ 3 de escalamiento): una vez por tarea.
            ->and($sent('onboarding.task_escalated', $this->hr->id))->toBe(3)->and($sent('onboarding.task_escalated', $this->boss->id))->toBe(3)
            ->and(DB::table('onboarding_tasks')->where('onboarding_process_id', $pid)->whereNotNull('escalated_at')->count())->toBe(3);
    });

    // El nuevo colaborador ve su propio avance, sus tareas y los hitos en el portal.
    $mine = onb($rosa, 'get', '/me/onboarding');
    $this->assertMatchesOpenApi($mine, 'get', '/me/onboarding', 200);
    expect($mine->json('data.id'))->toBe($pid)->and(array_column($mine->json('data.my_tasks'), 'title'))->toBe(['Completar perfil'])
        ->and(array_column($mine->json('data.checkpoints'), 'day_offset'))->toBe([30, 60, 90]);
    // Sin proceso propio (usuario de RRHH sin ficha): data null.
    expect(onb($this->hr, 'get', '/me/onboarding')->assertOk()->json('data'))->toBeNull();

    // Seguimiento formal del hito de 30 días: lo registra su jefe (no el propio colaborador); una sola vez.
    $this->travelTo(CarbonImmutable::parse('2027-01-20 09:00:00'));
    $first = (string) $show->json('data.checkpoints.0.id');
    $path = "/onboarding-processes/{$pid}/checkpoints/{$first}/hold";
    expect(onb($this->hr, 'get', "/onboarding-processes/{$pid}")->json('data.delay_causes'))->toContain(['kind' => 'checkpoint', 'day_offset' => 30, 'due_on' => '2027-01-14', 'days' => 6]);
    $this->assertMatchesOpenApi(onb($rosa, 'post', $path, ['notes' => 'Me siento bien']), 'post', '/onboarding-processes/{id}/checkpoints/{checkpoint_id}/hold', 403);
    $this->assertMatchesOpenApi(onb($this->boss, 'post', $path, []), 'post', '/onboarding-processes/{id}/checkpoints/{checkpoint_id}/hold', 422);
    $held = onb($this->boss, 'post', $path, ['notes' => 'Se adaptó bien; reforzar el uso del sistema de ventas.']);
    $this->assertMatchesOpenApi($held, 'post', '/onboarding-processes/{id}/checkpoints/{checkpoint_id}/hold', 200);
    expect($held->json('data'))->toMatchArray(['day_offset' => 30, 'status' => 'held', 'held_by_name' => $this->boss->display_name]);
    $this->assertMatchesOpenApi(onb($this->hr, 'post', $path, ['notes' => 'Otra vez']), 'post', '/onboarding-processes/{id}/checkpoints/{checkpoint_id}/hold', 409);
    $this->assertMatchesOpenApi(onb($this->outsider, 'post', $path, ['notes' => 'Ajeno']), 'post', '/onboarding-processes/{id}/checkpoints/{checkpoint_id}/hold', 404);
});

test('ONB-6 · evaluación del periodo de prueba: aviso al jefe con anticipación, formulario breve de DES-2, recomendación y decisión con autor (RN-ONB-10)', function (): void {
    $templateId = onbTemplate($this->hr);
    // Formulario breve (DES-2): escala 1 a 5, una calificación obligatoria y un comentario opcional.
    [$formId, $rating, $text] = TenancyScope::runAs(ONB_TENANT, function () use ($templateId): array {
        $scale = (string) DB::table('rating_scales')->insertGetId(['tenant_id' => ONB_TENANT, 'name' => 'Escala prueba', 'min_value' => 1, 'max_value' => 5]);
        foreach ([1 => 'Bajo', 3 => 'Esperado', 5 => 'Destacado'] as $v => $label) {
            DB::table('rating_scale_levels')->insert(['tenant_id' => ONB_TENANT, 'rating_scale_id' => $scale, 'value' => $v, 'label' => $label]);
        }
        $form = (string) DB::table('review_templates')->insertGetId(['tenant_id' => ONB_TENANT, 'name' => 'Periodo de prueba', 'rating_scale_id' => $scale, 'status' => 'published']);
        $section = (string) DB::table('review_template_sections')->insertGetId(['tenant_id' => ONB_TENANT, 'review_template_id' => $form, 'title' => 'Adaptación', 'kind' => 'questions', 'sort_order' => 1]);
        DB::table('review_template_sections')->insert(['tenant_id' => ONB_TENANT, 'review_template_id' => $form, 'title' => 'Objetivos', 'kind' => 'goals', 'sort_order' => 2]);
        $rating = (string) DB::table('review_template_questions')->insertGetId(['tenant_id' => ONB_TENANT, 'review_template_section_id' => $section, 'text' => '¿Se adaptó al puesto?', 'kind' => 'rating', 'is_required' => true, 'sort_order' => 1]);
        $text = (string) DB::table('review_template_questions')->insertGetId(['tenant_id' => ONB_TENANT, 'review_template_section_id' => $section, 'text' => 'Fortalezas', 'kind' => 'text', 'is_required' => false, 'sort_order' => 2]);
        DB::table('onboarding_templates')->where('id', $templateId)->update(['probation_review_template_id' => $form]);

        return [$form, $rating, $text];
    });
    $tpl = onb($this->hr, 'get', "/onboarding-templates/{$templateId}");
    $this->assertMatchesOpenApi($tpl, 'get', '/onboarding-templates/{id}', 200);
    expect($tpl->json('data.probation_review_template_name'))->toBe('Periodo de prueba');

    $hire = onb($this->admin, 'post', '/employments', onbHireBody(['person' => ['first_names' => 'Rosa', 'paternal_surname' => 'Prueba',
        'document_type' => 'dni', 'document_number' => '47520001'], 'manager_employment_id' => $this->bossEmployment]))->assertCreated();
    $employment = (string) $hire->json('data.id');
    $rosa = onbUser(ONB_TENANT, 'empleado', (string) $hire->json('data.person_id'));
    onbDispatch(DomainEventTypes::EMPLOYEE_HIRED);
    $pid = (string) TenancyScope::runAs(ONB_TENANT, fn () => OnboardingProcess::query()->where('employment_id', $employment)->value('id'));
    TenancyScope::runAs(ONB_TENANT, function () use ($employment): void {
        DB::table('employments')->where('id', $employment)->update(['probation_ends_on' => '2027-03-15', 'status' => 'active']);
        DB::table('contracts')->where('employment_id', $employment)->update(['trial_period_ends_on' => '2027-03-15']);
    });

    // Anticipación por defecto: 15 días. El 20/02 aún no; el 01/03 sí, una sola vez.
    Artisan::call('onboarding:probation-reviews', ['--date' => '2027-02-20']);
    expect(TenancyScope::runAs(ONB_TENANT, fn () => DB::table('probation_reviews')->where('employment_id', $employment)->count()))->toBe(0);
    $this->travelTo(CarbonImmutable::parse('2027-03-01 08:00:00'));
    Artisan::call('onboarding:probation-reviews', ['--date' => '2027-03-01']);
    Artisan::call('onboarding:probation-reviews', ['--date' => '2027-03-01']);
    $rid = TenancyScope::runAs(ONB_TENANT, function () use ($employment): string {
        $rows = DB::table('probation_reviews')->where('employment_id', $employment)->get();
        expect($rows)->toHaveCount(1)
            ->and(DB::table('notifications')->where('category', 'onboarding.probation_review')->where('recipient_user_id', $this->boss->id)->where('subject_id', $rows[0]->id)->count())->toBe(1)
            ->and(DB::table('outbox_events')->where('event_type', DomainEventTypes::PROBATION_REVIEW_REQUESTED)->where('aggregate_id', $rows[0]->id)->count())->toBe(1);

        return (string) $rows[0]->id;
    });

    // El jefe la ve con su formulario (sin la sección de objetivos); RRHH la ve en su alcance; la colaboradora, no.
    $list = onb($this->boss, 'get', '/probation-reviews?filter[status]=pending');
    $this->assertMatchesOpenApi($list, 'get', '/probation-reviews', 200);
    expect(collect($list->json('data'))->firstWhere('id', $rid))->toMatchArray(['probation_ends_on' => '2027-03-15', 'days_left' => 14, 'allowed_actions' => ['submit'], 'is_manager' => true]);
    $hrRow = collect(onb($this->hr, 'get', '/probation-reviews')->assertOk()->json('data'))->firstWhere('id', $rid);
    expect($hrRow['allowed_actions'])->toBe(['decide', 'cancel']);
    expect(onb($rosa, 'get', '/probation-reviews')->assertOk()->json('data'))->toBe([]);
    $this->assertMatchesOpenApi(onb($rosa, 'get', "/probation-reviews/{$rid}"), 'get', '/probation-reviews/{id}', 404);
    $show = onb($this->boss, 'get', "/probation-reviews/{$rid}");
    $this->assertMatchesOpenApi($show, 'get', '/probation-reviews/{id}', 200);
    expect($show->json('data.form.template_id'))->toBe($formId)->and(array_column($show->json('data.form.sections'), 'title'))->toBe(['Adaptación'])
        ->and($show->json('data.form.scale.max_value'))->toBe('5.00');

    // La tarea del onboarding se cierra con la evaluación, no a mano.
    $task = collect(onb($this->hr, 'get', "/onboarding-processes/{$pid}")->json('data.tasks'))->firstWhere('task_kind', 'probation_review');
    expect($task['assignee_user_id'])->toBe($this->boss->id);
    $this->assertMatchesOpenApi(onb($this->boss, 'post', "/onboarding-processes/{$pid}/tasks/{$task['id']}/complete"), 'post', '/onboarding-processes/{id}/tasks/{task_id}/complete', 409);

    $submit = "/probation-reviews/{$rid}/submit";
    $this->assertMatchesOpenApi(onb($this->hr, 'post', $submit, ['recommendation' => 'confirm', 'comment' => 'RRHH no evalúa', 'answers' => [['question_id' => $rating, 'value' => 4]]]), 'post', '/probation-reviews/{id}/submit', 403);
    $this->assertMatchesOpenApi(onb($this->boss, 'post', $submit, ['recommendation' => 'confirm', 'comment' => 'Sin calificación']), 'post', '/probation-reviews/{id}/submit', 422);
    expect(onb($this->boss, 'post', $submit, ['recommendation' => 'confirm', 'comment' => 'Fuera de escala', 'answers' => [['question_id' => $rating, 'value' => 9]]])->json('error.details.0.field'))->toBe("answers.{$rating}");
    $sent = onb($this->boss, 'post', $submit, ['recommendation' => 'confirm', 'comment' => 'Cumple y se integró bien al equipo.',
        'answers' => [['question_id' => $rating, 'value' => 4], ['question_id' => $text, 'value' => 'Proactiva']]]);
    $this->assertMatchesOpenApi($sent, 'post', '/probation-reviews/{id}/submit', 200);
    expect($sent->json('data'))->toMatchArray(['status' => 'submitted', 'score' => '4.000', 'recommendation' => 'confirm', 'submitted_by_name' => $this->boss->display_name]);
    $this->assertMatchesOpenApi(onb($this->boss, 'post', $submit, ['recommendation' => 'confirm', 'comment' => 'Otra vez', 'answers' => [['question_id' => $rating, 'value' => 4]]]), 'post', '/probation-reviews/{id}/submit', 409);
    TenancyScope::runAs(ONB_TENANT, function () use ($rid, $task): void {
        expect(DB::table('onboarding_tasks')->where('id', $task['id'])->value('status'))->toBe('done')
            ->and(DB::table('notifications')->where('category', 'onboarding.probation_to_decide')->where('recipient_user_id', $this->hr->id)->where('subject_id', $rid)->count())->toBe(1);
    });

    // La decisión la registra RRHH con su motivo y queda su autor; nada se decide solo.
    $decide = "/probation-reviews/{$rid}/decide";
    $this->assertMatchesOpenApi(onb($rosa, 'post', $decide, ['decision' => 'confirm', 'reason' => 'Yo decido']), 'post', '/probation-reviews/{id}/decide', 403);
    $this->assertMatchesOpenApi(onb($this->hr, 'post', $decide, ['decision' => 'confirm']), 'post', '/probation-reviews/{id}/decide', 422);
    $decided = onb($this->hr, 'post', $decide, ['decision' => 'confirm', 'reason' => 'Se confirma según la recomendación del jefe.']);
    $this->assertMatchesOpenApi($decided, 'post', '/probation-reviews/{id}/decide', 200);
    expect($decided->json('data'))->toMatchArray(['status' => 'decided', 'decision' => 'confirm', 'decided_by_name' => $this->hr->display_name, 'allowed_actions' => []]);
    $this->assertMatchesOpenApi(onb($this->hr, 'post', $decide, ['decision' => 'terminate', 'reason' => 'Cambio de opinión']), 'post', '/probation-reviews/{id}/decide', 409);
    $this->assertMatchesOpenApi(onb($this->hr, 'post', "/probation-reviews/{$rid}/cancel", ['reason' => 'Tarde']), 'post', '/probation-reviews/{id}/cancel', 409);
    TenancyScope::runAs(ONB_TENANT, function () use ($rid, $employment): void {
        expect(DB::table('audit_events')->where('action', 'onboarding.probation.decided')->where('entity_id', $rid)->count())->toBe(1)
            ->and(DB::table('outbox_events')->where('event_type', DomainEventTypes::PROBATION_DECIDED)->where('aggregate_id', $rid)->count())->toBe(1)
            ->and(DB::table('employments')->where('id', $employment)->value('status'))->toBe('active');
    });

    // Aislamiento y módulo apagado.
    $this->assertMatchesOpenApi(onb($this->outsider, 'get', "/probation-reviews/{$rid}"), 'get', '/probation-reviews/{id}', 404);
    TenancyScope::runAs(ONB_TENANT, fn () => DB::table('tenant_modules')->where('module_code', 'onboarding')->update(['status' => 'inactive']));
    $off = onb($this->boss, 'get', '/probation-reviews');
    $this->assertMatchesOpenApi($off, 'get', '/probation-reviews', 403);
    expect($off->json('error.code'))->toBe('module_not_enabled');
});
