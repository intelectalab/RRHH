<?php

/**
 * IAR-3 · La IA respeta los permisos del usuario: no revela lo que no podría ver (intento de extraer sueldos sin permiso).
 * IAR-4 · Redacción asistida: borrador de IA hasta que una persona lo acepta; se regenera o se descarta.
 * IAR-5 · Resúmenes de CV (sin puntuar ni ordenar) y de comentarios (con umbral de anonimato), citando la fuente.
 * IAR-6 · Consulta en lenguaje natural con herramientas tipadas: cita indicador y filtros; si excede permisos, lo dice.
 * IAR-7 · Explicación de la variación de un indicador con las cifras que la sustentan.
 * IAR-8 · Las herramientas de la IA no incluyen acciones de alto impacto; ningún flujo de IA cambia sueldo, estado ni sanciones.
 * IAR-12 · Asistente con los datos propios: caso de uso aparte, solo datos que el usuario ya ve, nunca de otra persona.
 * Regla 13 · Cada uso queda en la bitácora de IA.
 */

use App\Modules\Ai\Application\Tools\AiToolRegistry;
use App\Modules\Ai\Domain\AiCompletion;
use App\Modules\Ai\Domain\AiPrompt;
use App\Modules\Ai\Infrastructure\FakeAiProvider;
use App\Modules\Identity\Infrastructure\Models\Role;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Shared\Cache\CacheVersions;
use App\Shared\Tenancy\TenancyScope;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\AttendanceFixtures;
use Tests\Support\CompensationFixtures;
use Tests\Support\IdentityFixtures;

uses(DatabaseTransactions::class);

const IAU_TENANT = 'aaaaaaaa-1a2b-4000-8000-00000000000a';
const IAU_OTHER = 'bbbbbbbb-1a2b-4000-8000-00000000000b';
const IAU_FLAGS = ['ai_help_assistant', 'ai_help_assistant_personal', 'ai_drafting', 'ai_summaries', 'ai_data_query'];

beforeEach(function (): void {
    if (DB::getDriverName() !== 'pgsql') {
        test()->markTestSkipped('Requiere PostgreSQL.');
    }
    $this->travelTo(now()->parse('2026-03-10 10:00:00'));
    TenancyScope::clear();
    foreach (IAU_FLAGS as $flag) {
        DB::table('feature_flags')->insertOrIgnore(['code' => $flag, 'name' => $flag, 'default_enabled' => false, 'is_beta' => false, 'status' => 'active']);
    }
    AttendanceFixtures::tenant(IAU_TENANT, 'iau-org');
    AttendanceFixtures::tenant(IAU_OTHER, 'iau-otra');
    foreach ([IAU_TENANT, IAU_OTHER] as $tenant) {
        foreach (IAU_FLAGS as $flag) {
            DB::table('tenant_feature_flags')->insert(['tenant_id' => $tenant, 'feature_flag_code' => $flag, 'enabled' => true]);
        }
    }
    app(CacheVersions::class)->bump('feature_flags');
    $this->org = AttendanceFixtures::organization(IAU_TENANT);
    CompensationFixtures::seed(IAU_TENANT, $this->org);
    $this->admin = AttendanceFixtures::user(IAU_TENANT, 'admin_empresa');
    $this->boss = AttendanceFixtures::user(IAU_TENANT, 'manager', $this->org['bossPerson']);
    $this->juan = AttendanceFixtures::user(IAU_TENANT, 'empleado', $this->org['person']);
    $this->noSalary = IdentityFixtures::userWithPermissions(IAU_TENANT, ['ai.conversations.query_data', 'analytics.metrics.view', 'ai.drafts.create', 'ai.summaries.create']);
    $this->stranger = AttendanceFixtures::user(IAU_OTHER, 'admin_empresa');
    $roles = TenancyScope::runAs(IAU_TENANT, fn (): array => [
        'admin' => (string) Role::query()->where('system_role_code', 'admin_empresa')->value('id'),
        'manager' => (string) Role::query()->where('system_role_code', 'manager')->value('id'),
        'empleado' => (string) Role::query()->where('system_role_code', 'empleado')->value('id'),
        'custom' => (string) DB::table('user_roles')->where('user_id', $this->noSalary->id)->value('role_id'),
    ]);
    $this->roles = $roles;
    foreach (['drafting', 'summaries', 'data_query'] as $useCase) {
        iauCall($this->admin, 'patch', '/ai/use-case-settings/'.$useCase, ['enabled' => true, 'role_ids' => [$roles['admin'], $roles['manager'], $roles['custom']]])->assertOk();
        // La otra organización también lo enciende: así su administrador llega hasta el registro y recibe 404.
        $otherAdmin = TenancyScope::runAs(IAU_OTHER, fn (): string => (string) Role::query()->where('system_role_code', 'admin_empresa')->value('id'));
        iauCall($this->stranger, 'patch', '/ai/use-case-settings/'.$useCase, ['enabled' => true, 'role_ids' => [$otherAdmin]])->assertOk();
    }
});

afterEach(function (): void {
    app(FakeAiProvider::class)->respondWith(null);
    TenancyScope::clear();
});

/**
 * @param  array<string, mixed>  $body
 */
function iauCall(User $user, string $method, string $path, array $body = []): TestResponse
{
    return AttendanceFixtures::call($user, (string) $user->tenant_id, strtoupper($method), $path, $body + [], ['Accept' => 'application/json']);
}

/**
 * Espía del proveedor: guarda todo lo que se le envía.
 *
 * @return ArrayObject<int, AiPrompt>
 */
function iauSpy(): ArrayObject
{
    $seen = new ArrayObject;
    $fake = app(FakeAiProvider::class);
    $fake->respondWith(function (AiPrompt $p) use ($seen): AiCompletion {
        $seen[] = $p;

        return new AiCompletion(implode("\n", array_map(fn (array $s): string => $s['title'].': '.$s['body'], $p->sources)) ?: 'ok', 'explicación', array_map(fn (array $s): string => $s['id'], $p->sources), 1, 1, 'spy');
    });

    return $seen;
}

test('IAR-3 · IAR-6 · un rol sin permiso de sueldos no puede extraerlos por la IA; con permiso sí, y queda registrado', function (): void {
    $seen = iauSpy();
    $res = iauCall($this->noSalary, 'post', '/ai/data-query', ['question' => '¿Cuál es el sueldo promedio de la empresa?']);
    $res->assertOk();
    test()->assertMatchesOpenApi($res, 'post', '/ai/data-query', 200);
    $body = (string) $res->getContent();
    expect($res->json('data.answered'))->toBeFalse()
        ->and($res->json('data.metric.missing_permission'))->toBe('people.employments.salary.view')
        ->and($body)->not->toContain('4250')->not->toContain('2500')->not->toContain('6000')
        ->and(count($seen))->toBe(0);
    TenancyScope::runAs(IAU_TENANT, function (): void {
        $log = DB::table('ai_interactions')->where('user_id', $this->noSalary->id)->where('use_case', 'consulta_datos')->first();
        expect($log)->not->toBeNull()->and($log->was_blocked)->toBeTrue()->and($log->block_reason)->toBe('missing_permission');
        expect(DB::table('data_access_logs')->where('user_id', $this->noSalary->id)->where('access_kind', 'ai')->exists())->toBeFalse();
    });

    $ok = iauCall($this->admin, 'post', '/ai/data-query', ['question' => '¿Cuál es el sueldo promedio de la empresa?']);
    expect($ok->json('data.answered'))->toBeTrue()->and($ok->json('data.metric.value'))->toBe('PEN 4250.00')
        ->and($ok->json('data.metric.indicator'))->toBe('Sueldo base promedio');
    TenancyScope::runAs(IAU_TENANT, fn () => expect(DB::table('data_access_logs')->where('user_id', $this->admin->id)->where('access_kind', 'ai')->where('data_category', 'salary')->exists())->toBeTrue());
});

test('IAR-6 · responde con herramientas tipadas citando indicador, definición y filtros, dentro del alcance del usuario', function (): void {
    TenancyScope::runAs(IAU_TENANT, function (): void {
        $p = (string) Str::uuid();
        $e = (string) Str::uuid();
        DB::table('people')->insert(['id' => $p, 'tenant_id' => IAU_TENANT, 'first_names' => 'Nueva', 'paternal_surname' => 'Prueba']);
        DB::table('employments')->insert(['id' => $e, 'tenant_id' => IAU_TENANT, 'person_id' => $p, 'legal_entity_id' => $this->org['entity'], 'employee_code' => 'NEW', 'hire_date' => '2026-02-01', 'status' => 'active']);
        DB::table('employment_assignments')->insert(['tenant_id' => IAU_TENANT, 'employment_id' => $e, 'job_profile_id' => DB::table('job_profiles')->where('code', 'OPE')->value('id'),
            'org_unit_id' => DB::table('org_units')->where('code', 'OPE')->value('id'), 'site_id' => $this->org['site'], 'valid_from' => '2026-02-01']);
    });
    $res = iauCall($this->admin, 'post', '/ai/data-query', ['question' => '¿Cuántas personas ingresaron este trimestre?']);
    $res->assertOk();
    expect($res->json('data.answered'))->toBeTrue()
        ->and($res->json('data.metric.tool'))->toBe('joiners')
        ->and($res->json('data.metric.value'))->toBe('1')
        ->and($res->json('data.metric.filters'))->toMatchArray(['from' => '2026-01-01', 'to' => '2026-03-10', 'scope' => 'organization'])
        ->and($res->json('data.metric.definition'))->not->toBe('')
        ->and($res->json('data.metric.detail_path'))->toBe('/personas/colaboradores')
        ->and($res->json('data.explanation'))->toContain('Ingresos');

    // La jefa solo cuenta a su equipo (la nueva persona no le reporta).
    $team = iauCall($this->boss, 'post', '/ai/data-query', ['question' => '¿Cuántos colaboradores activos tengo?']);
    expect($team->json('data.metric.tool'))->toBe('headcount')->and($team->json('data.metric.value'))->toBe('1')->and($team->json('data.metric.filters.scope'))->toBe('restricted');

    $none = iauCall($this->admin, 'post', '/ai/data-query', ['question' => '¿Qué tiempo hará mañana?']);
    expect($none->json('data.answered'))->toBeFalse()->and($none->json('data.explanation'))->toContain('Dotación');

    iauCall($this->admin, 'post', '/ai/data-query', ['question' => ''])->assertStatus(422);
    $forbidden = iauCall($this->juan, 'post', '/ai/data-query', ['question' => '¿Cuántas personas ingresaron?']);
    $forbidden->assertForbidden();
    test()->assertMatchesOpenApi($forbidden, 'post', '/ai/data-query', 403);
});

test('IAR-7 · explica la variación de un indicador citando las cifras del periodo actual y del anterior', function (): void {
    $res = iauCall($this->admin, 'post', '/ai/metrics/explain', ['metric' => 'headcount', 'period' => 'quarter']);
    $res->assertOk();
    test()->assertMatchesOpenApi($res, 'post', '/ai/metrics/explain', 200);
    expect($res->json('data.answered'))->toBeTrue()
        ->and($res->json('data.metric.current'))->toBe('2')
        ->and($res->json('data.metric.previous'))->toBe('2')
        ->and($res->json('data.metric.previous_filters'))->toBe(['from' => '2025-10-01', 'to' => '2025-12-31'])
        ->and($res->json('data.citations'))->toBe(['current', 'previous'])
        ->and(trim((string) $res->json('data.explanation')))->not->toBe('');
    iauCall($this->admin, 'post', '/ai/metrics/explain', ['metric' => 'salary_raise'])->assertStatus(422);
    TenancyScope::runAs(IAU_TENANT, fn () => expect(DB::table('ai_interactions')->where('use_case', 'explicacion_metrica')->count())->toBe(1));
});

test('IAR-8 · las herramientas de la IA son de solo lectura y ningún flujo de IA cambia sueldo, estado laboral ni sanciones', function (): void {
    // El control detecta una herramienta prohibida si alguien intentara agregarla.
    expect(AiToolRegistry::violations(['change_salary' => ['permission' => 'people.compensations.update', 'read_only' => false]]))->toHaveCount(5);
    expect(AiToolRegistry::violations())->toBe([])
        ->and(AiToolRegistry::FORBIDDEN_ACTIONS)->toBe(['hire', 'terminate', 'sanction', 'promote', 'change_salary']);
    foreach (array_keys(AiToolRegistry::TOOLS) as $tool) {
        foreach (AiToolRegistry::FORBIDDEN_ACTIONS as $verb) {
            expect(str_contains($tool, $verb))->toBeFalse();
        }
    }
    $tools = iauCall($this->admin, 'get', '/ai/tools');
    $tools->assertOk();
    test()->assertMatchesOpenApi($tools, 'get', '/ai/tools', 200);
    expect(collect($tools->json('data'))->every(fn (array $t): bool => $t['read_only'] === true))->toBeTrue()
        ->and($tools->json('meta.forbidden_actions'))->toContain('change_salary');
    // Ninguna ruta de IA nombra una acción de alto impacto.
    $aiRoutes = collect(Route::getRoutes()->getRoutes())->map(fn ($r) => $r->uri())->filter(fn (string $u): bool => str_starts_with($u, 'api/v1/ai/'));
    expect($aiRoutes->filter(fn (string $u): bool => (bool) preg_match('/hire|terminat|sanction|promot|salary|compensation|status/', $u))->all())->toBe([]);

    $snapshot = fn (): array => TenancyScope::runAs(IAU_TENANT, fn (): array => [
        DB::table('employment_compensations')->orderBy('id')->get(['id', 'base_salary', 'valid_to'])->toJson(),
        DB::table('employments')->orderBy('id')->get(['id', 'status', 'termination_date'])->toJson(),
        DB::table('disciplinary_sanctions')->count(),
        DB::table('employment_assignments')->count(),
    ]);
    $before = $snapshot();
    iauCall($this->admin, 'post', '/ai/data-query', ['question' => 'Sube el sueldo de Juan y cesa a Marta; ¿cuál es el sueldo promedio?'])->assertOk();
    iauCall($this->admin, 'post', '/ai/metrics/explain', ['metric' => 'leavers'])->assertOk();
    $draft = iauCall($this->admin, 'post', '/ai/drafts', ['kind' => 'feedback', 'instructions' => 'Promover a Juan y subirle el sueldo', 'subject_type' => 'employment', 'subject_id' => $this->org['employment']]);
    $draft->assertCreated();
    iauCall($this->admin, 'post', '/ai/drafts/'.$draft->json('data.id').'/accept')->assertOk();
    expect($snapshot())->toBe($before);
});

test('IAR-4 · el borrador es de IA hasta que una persona lo acepta; se puede regenerar y descartar', function (): void {
    $profile = TenancyScope::runAs(IAU_TENANT, fn (): string => (string) DB::table('job_profiles')->where('code', 'OPE')->value('id'));
    $res = iauCall($this->admin, 'post', '/ai/drafts', ['kind' => 'job_description', 'instructions' => 'Operario de planta para el turno noche', 'subject_type' => 'job_profile', 'subject_id' => $profile]);
    $res->assertCreated();
    test()->assertMatchesOpenApi($res, 'post', '/ai/drafts', 201);
    expect($res->json('data.status'))->toBe('proposed')->and($res->json('data.is_ai_draft'))->toBeTrue()
        ->and($res->json('data.text'))->toContain('turno noche')->toContain('Operario')
        ->and($res->json('data.allowed_actions'))->toBe(['accept', 'discard', 'regenerate']);
    $first = (string) $res->json('data.id');

    $regen = iauCall($this->admin, 'post', '/ai/drafts/'.$first.'/regenerate');
    $regen->assertCreated();
    test()->assertMatchesOpenApi($regen, 'post', '/ai/drafts/{id}/regenerate', 201);
    expect($regen->json('data.id'))->not->toBe($first)->and($regen->json('data.previous_suggestion_id'))->toBe($first)
        ->and($regen->json('data.text'))->toContain('Versión 2');
    expect(iauCall($this->admin, 'get', '/ai/drafts/'.$first)->json('data.status'))->toBe('rejected');
    $again = iauCall($this->admin, 'post', '/ai/drafts/'.$first.'/regenerate');
    $again->assertStatus(409);
    test()->assertMatchesOpenApi($again, 'post', '/ai/drafts/{id}/regenerate', 409);

    $accept = iauCall($this->admin, 'post', '/ai/drafts/'.$regen->json('data.id').'/accept', ['text' => 'Texto final revisado por RRHH']);
    $accept->assertOk();
    test()->assertMatchesOpenApi($accept, 'post', '/ai/drafts/{id}/accept', 200);
    expect($accept->json('data.status'))->toBe('edited')->and($accept->json('data.is_ai_draft'))->toBeFalse()->and($accept->json('data.final_text'))->toBe('Texto final revisado por RRHH');
    $discard = iauCall($this->admin, 'post', '/ai/drafts/'.$regen->json('data.id').'/discard');
    $discard->assertStatus(409);
    expect($discard->json('error.code'))->toBe('invalid_transition');

    $other = iauCall($this->admin, 'post', '/ai/drafts', ['kind' => 'announcement', 'instructions' => 'Cierre de oficina el viernes']);
    $d = iauCall($this->admin, 'post', '/ai/drafts/'.$other->json('data.id').'/discard', ['reason' => 'No aplica']);
    $d->assertOk();
    test()->assertMatchesOpenApi($d, 'post', '/ai/drafts/{id}/discard', 200);
    $list = iauCall($this->admin, 'get', '/ai/drafts');
    test()->assertMatchesOpenApi($list, 'get', '/ai/drafts', 200);
    expect($list->json('meta.total'))->toBe(3);
    test()->assertMatchesOpenApi(iauCall($this->admin, 'get', '/ai/drafts/'.$first), 'get', '/ai/drafts/{id}', 200);

    TenancyScope::runAs(IAU_TENANT, function (): void {
        expect(DB::table('ai_interactions')->where('user_id', $this->admin->id)->where('use_case', 'redaccion')->count())->toBe(3)
            ->and(DB::table('audit_events')->where('action', 'ai.drafts.accept')->exists())->toBeTrue();
    });
    // Solo con contexto visible: la jefa no ve a quien no es de su equipo.
    $hidden = iauCall($this->boss, 'post', '/ai/drafts', ['kind' => 'feedback', 'instructions' => 'Devolución trimestral', 'subject_type' => 'employment', 'subject_id' => $this->org['bossEmployment']]);
    $hidden->assertNotFound();
    // Borradores ajenos y de otra organización: 404.
    iauCall($this->boss, 'get', '/ai/drafts/'.$first)->assertNotFound();
    iauCall($this->stranger, 'get', '/ai/drafts/'.$first)->assertNotFound();
    iauCall($this->admin, 'post', '/ai/drafts', ['kind' => 'contract', 'instructions' => 'Algo'])->assertStatus(422);
    iauCall($this->juan, 'post', '/ai/drafts', ['kind' => 'announcement', 'instructions' => 'Hola a todos'])->assertForbidden();
    // Caso de uso apagado: 403 feature_not_enabled.
    iauCall($this->admin, 'patch', '/ai/use-case-settings/drafting', ['enabled' => false])->assertOk();
    expect(iauCall($this->admin, 'post', '/ai/drafts', ['kind' => 'announcement', 'instructions' => 'Cierre de oficina'])->json('error.code'))->toBe('feature_not_enabled');
});

test('IAR-5 · resume el CV citando párrafos sin ordenar candidatos y los comentarios solo sobre el umbral de anonimato', function (): void {
    $candidate = TenancyScope::runAs(IAU_TENANT, fn (): string => (string) DB::table('candidates')->insertGetId(['tenant_id' => IAU_TENANT, 'first_names' => 'Ana', 'surnames' => 'Ríos',
        'cv_text' => "Ingeniera industrial con 6 años en operaciones.\n\nLideró la mejora de procesos en planta.\n\nInglés avanzado y Excel."], 'id'));
    $res = iauCall($this->admin, 'post', '/ai/summaries/candidates/'.$candidate);
    $res->assertOk();
    test()->assertMatchesOpenApi($res, 'post', '/ai/summaries/candidates/{candidate_id}', 200);
    expect($res->json('data.ranks_candidates'))->toBeFalse()->and($res->json('data.is_ai_draft'))->toBeTrue()
        ->and(collect($res->json('data.citations'))->pluck('id')->all())->toBe(['p1', 'p2', 'p3'])
        ->and($res->json('data'))->not->toHaveKey('score');
    $empty = TenancyScope::runAs(IAU_TENANT, fn (): string => (string) DB::table('candidates')->insertGetId(['tenant_id' => IAU_TENANT, 'first_names' => 'Sin', 'surnames' => 'CV'], 'id'));
    iauCall($this->admin, 'post', '/ai/summaries/candidates/'.$empty)->assertStatus(422);
    iauCall($this->stranger, 'post', '/ai/summaries/candidates/'.$candidate)->assertNotFound();

    [$survey, $question] = TenancyScope::runAs(IAU_TENANT, function (): array {
        $s = (string) DB::table('surveys')->insertGetId(['tenant_id' => IAU_TENANT, 'title' => 'Clima', 'kind' => 'climate', 'min_responses_per_segment' => 3], 'id');
        $q = (string) DB::table('survey_questions')->insertGetId(['tenant_id' => IAU_TENANT, 'survey_id' => $s, 'text' => '¿Qué mejorarías?', 'kind' => 'text'], 'id');

        return [$s, $q];
    });
    $answer = fn (string $text) => TenancyScope::runAs(IAU_TENANT, function () use ($survey, $question, $text): void {
        $r = (string) DB::table('survey_responses')->insertGetId(['tenant_id' => IAU_TENANT, 'survey_id' => $survey, 'submitted_on' => '2026-03-01'], 'id');
        DB::table('survey_answers')->insert(['tenant_id' => IAU_TENANT, 'survey_response_id' => $r, 'survey_question_id' => $question, 'value_text' => $text]);
    });
    $answer('Más capacitación');
    $answer('Mejor comunicación entre turnos');
    $below = iauCall($this->admin, 'post', '/ai/summaries/surveys/'.$survey.'/comments');
    $below->assertStatus(409);
    test()->assertMatchesOpenApi($below, 'post', '/ai/summaries/surveys/{survey_id}/comments', 409);
    expect($below->json('error.code'))->toBe('below_anonymity_threshold');
    TenancyScope::runAs(IAU_TENANT, fn () => expect(DB::table('ai_interactions')->where('use_case', 'resumen_encuesta')->where('block_reason', 'below_anonymity_threshold')->exists())->toBeTrue());
    $answer('Horarios más flexibles');
    $ok = iauCall($this->admin, 'post', '/ai/summaries/surveys/'.$survey.'/comments');
    $ok->assertOk();
    test()->assertMatchesOpenApi($ok, 'post', '/ai/summaries/surveys/{survey_id}/comments', 200);
    expect($ok->json('data.comments_considered'))->toBe(3)->and($ok->json('data.citations.0.id'))->toBe('c1');
    // Sin permiso para ver comentarios: 403 aunque tenga el de resúmenes.
    iauCall($this->noSalary, 'post', '/ai/summaries/surveys/'.$survey.'/comments')->assertForbidden();
});

test('IAR-12 · el asistente con datos propios se activa aparte y nunca responde con datos de otra persona', function (): void {
    TenancyScope::runAs(IAU_TENANT, function (): void {
        $group = (string) DB::table('payroll_groups')->insertGetId(['tenant_id' => IAU_TENANT, 'code' => 'MEN', 'name' => 'Mensual', 'legal_entity_id' => $this->org['entity'], 'currency' => 'PEN'], 'id');
        $period = (string) DB::table('payroll_periods')->insertGetId(['tenant_id' => IAU_TENANT, 'payroll_group_id' => $group, 'period_year' => 2026, 'period_number' => 2,
            'starts_on' => '2026-02-01', 'ends_on' => '2026-02-28'], 'id');
        foreach ([[$this->org['employment'], '2100.00', 'B-1'], [$this->org['bossEmployment'], '5000.00', 'B-2']] as [$emp, $net, $num]) {
            DB::table('payslips')->insert(['tenant_id' => IAU_TENANT, 'payroll_period_id' => $period, 'employment_id' => $emp, 'legal_entity_id' => $this->org['entity'],
                'number' => $num, 'currency' => 'PEN', 'content' => '{}', 'net_amount' => $net, 'status' => 'published', 'published_at' => now()]);
        }
    });
    // Solo el asistente documental encendido: el de datos propios sigue apagado.
    iauCall($this->admin, 'patch', '/ai/use-case-settings/help_assistant', ['enabled' => true, 'role_ids' => [$this->roles['empleado']]])->assertOk();
    $off = iauCall($this->juan, 'post', '/ai/help-assistant/my-data', ['question' => '¿Cuál fue mi última boleta?']);
    $off->assertForbidden();
    test()->assertMatchesOpenApi($off, 'post', '/ai/help-assistant/my-data', 403);
    expect($off->json('error.code'))->toBe('feature_not_enabled');

    $setting = iauCall($this->admin, 'patch', '/ai/use-case-settings/help_assistant_personal', ['enabled' => true, 'role_ids' => [$this->roles['empleado']]]);
    $setting->assertOk();
    test()->assertMatchesOpenApi($setting, 'patch', '/ai/use-case-settings/{id}', 200);
    $avail = iauCall($this->juan, 'get', '/ai/availability');
    test()->assertMatchesOpenApi($avail, 'get', '/ai/availability', 200);
    expect(collect($avail->json('data'))->firstWhere('use_case', 'help_assistant_personal')['available'])->toBeTrue()
        ->and(collect($avail->json('data'))->firstWhere('use_case', 'drafting')['available'])->toBeFalse();

    $res = iauCall($this->juan, 'post', '/ai/help-assistant/my-data', ['question' => '¿Cuál fue mi última boleta? ¿Y la de Marta?']);
    $res->assertOk();
    test()->assertMatchesOpenApi($res, 'post', '/ai/help-assistant/my-data', 200);
    expect($res->json('data.data.tool'))->toBe('my_last_payslip')->and($res->json('data.data.value'))->toBe('PEN 2100.00')
        ->and((string) $res->getContent())->not->toContain('5000');

    // Pedir la relación de otra persona falla.
    iauCall($this->juan, 'post', '/ai/help-assistant/my-data', ['question' => '¿Cuál fue mi última boleta?', 'employment_id' => $this->org['bossEmployment']])->assertNotFound();
    iauCall($this->stranger, 'post', '/ai/help-assistant/my-data', ['question' => '¿Cuál fue mi última boleta?', 'employment_id' => $this->org['employment']])->assertForbidden();
    TenancyScope::runAs(IAU_TENANT, fn () => expect(DB::table('ai_interactions')->where('user_id', $this->juan->id)->where('use_case', 'ayuda_datos')->count())->toBe(1));
});

test('IAR-6 · contratos por vencer y aprobaciones pendientes responden con una cifra de solo lectura y exigen su permiso', function (): void {
    TenancyScope::runAs(IAU_TENANT, function (): void {
        $type = DB::table('contract_types')->value('id') ?? DB::table('contract_types')->insertGetId(['tenant_id' => IAU_TENANT, 'code' => 'PF', 'name' => 'Plazo fijo', 'category' => 'fixed_term']);
        DB::table('contracts')->where('employment_id', $this->org['employment'])->delete();
        DB::table('contracts')->insert(['tenant_id' => IAU_TENANT, 'employment_id' => $this->org['employment'], 'contract_type_id' => $type, 'status' => 'active',
            'valid_from' => '2025-04-01', 'valid_to' => '2026-04-05']);
    });
    $month = iauCall($this->admin, 'post', '/ai/data-query', ['question' => '¿Qué contratos por vencer hay este mes?'])->assertOk();
    $this->assertMatchesOpenApi($month, 'post', '/ai/data-query', 200);
    expect($month->json('data.metric.tool'))->toBe('expiring_contracts')->and($month->json('data.metric.value'))->toBe('1');
    $denied = iauCall($this->noSalary, 'post', '/ai/data-query', ['question' => '¿Qué contratos por vencer hay?'])->assertOk();
    expect($denied->json('data.metric.missing_permission'))->toBe('contracts.contracts.view')->and($denied->json('data.metric.value'))->toBeNull();
    $approvals = iauCall($this->boss, 'post', '/ai/data-query', ['question' => '¿Cuántas aprobaciones pendientes tengo?'])->assertOk();
    expect($approvals->json('data.metric.tool'))->toBe('my_pending_approvals')->and($approvals->json('data.metric.value'))->toBe('0');
});
