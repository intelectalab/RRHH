<?php

/**
 * ENC-1 a ENC-8 · Encuestas, anonimato real, eNPS, mapa de calor, planes de acción y encuestas automáticas.
 *
 * «Hoy» es el jueves 10 de diciembre de 2026. La organización tiene Operaciones (Juan, Marta y tres personas más),
 * Almacén (hija de Operaciones, dos personas: no llega al umbral y se agrupa con Operaciones) y Ventas (cuatro
 * personas). El umbral mínimo por segmento es 3.
 */

use App\Modules\Surveys\Infrastructure\Subscribers\ExitSurveyOnOffboarding;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\Models\OutboxEvent;
use App\Shared\Tenancy\TenancyScope;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\AttendanceFixtures as F;
use Tests\Support\IdentityFixtures;

uses(DatabaseTransactions::class);

const ENC_TENANT = 'aaaaaaaa-e0c1-4000-8000-00000000000a';
const ENC_OTHER = 'bbbbbbbb-e0c1-4000-8000-00000000000b';

beforeEach(function (): void {
    if (DB::getDriverName() !== 'pgsql') {
        test()->markTestSkipped('Requiere PostgreSQL.');
    }
    $this->travelTo(CarbonImmutable::parse('2026-12-10 10:00:00'));
    TenancyScope::clear();
    F::tenant(ENC_TENANT, 'enc-org');
    F::tenant(ENC_OTHER, 'enc-otra');
    $this->org = F::organization(ENC_TENANT);
    $this->hr = F::user(ENC_TENANT, 'rrhh');
    $this->boss = F::user(ENC_TENANT, 'manager', $this->org['bossPerson']);
    $this->employee = F::user(ENC_TENANT, 'empleado', $this->org['person']);
    $this->outsider = F::user(ENC_OTHER, 'rrhh');

    TenancyScope::runAs(ENC_TENANT, function (): void {
        $this->ope = (string) DB::table('org_units')->where('code', 'OPE')->value('id');
        $this->alm = (string) DB::table('org_units')->insertGetId(['tenant_id' => ENC_TENANT, 'code' => 'ALM', 'name' => 'Almacén', 'parent_id' => $this->ope]);
        $this->ven = (string) DB::table('org_units')->insertGetId(['tenant_id' => ENC_TENANT, 'code' => 'VEN', 'name' => 'Ventas']);
    });
    // Respondentes: Juan y Marta (Operaciones) más los demás, cada uno con su usuario.
    $this->people = ['ope' => [$this->employee, $this->boss], 'alm' => [], 'ven' => []];
    foreach (['ope' => 3, 'alm' => 2, 'ven' => 4] as $unit => $n) {
        for ($i = 1; $i <= $n; $i++) {
            [$person] = encEmployee($this, $this->{$unit}, strtoupper($unit).$i);
            $this->people[$unit][] = F::user(ENC_TENANT, 'empleado', $person);
        }
    }
});

afterEach(function (): void {
    TenancyScope::clear();
});

/**
 * @param  array<string, mixed>  $body
 */
function enc($user, string $method, string $path, array $body = []): TestResponse
{
    return F::call($user, $user === null ? ENC_TENANT : (string) $user->tenant_id, $method, $path, $body);
}

/**
 * Persona activa con asignación vigente en la unidad.
 *
 * @return array{0: string, 1: string}
 */
function encEmployee(object $t, string $unit, string $code, string $hireDate = '2024-01-01'): array
{
    return TenancyScope::runAs(ENC_TENANT, function () use ($t, $unit, $code, $hireDate): array {
        $person = (string) Str::uuid();
        $employment = (string) Str::uuid();
        DB::table('people')->insert(['id' => $person, 'tenant_id' => ENC_TENANT, 'first_names' => 'Persona '.$code, 'paternal_surname' => 'Prueba']);
        DB::table('employments')->insert(['id' => $employment, 'tenant_id' => ENC_TENANT, 'person_id' => $person, 'legal_entity_id' => $t->org['entity'],
            'employee_code' => $code, 'hire_date' => $hireDate, 'status' => 'active']);
        DB::table('employment_assignments')->insert(['tenant_id' => ENC_TENANT, 'employment_id' => $employment, 'org_unit_id' => $unit,
            'job_profile_id' => DB::table('job_profiles')->where('code', 'OPE')->value('id'), 'site_id' => $t->org['site'], 'valid_from' => $hireDate]);

        return [$person, $employment];
    });
}

/** Encuesta de clima anónima desde la plantilla de fábrica, lanzada a toda la organización. */
function encLaunchedClimate(object $t, string $title = 'Clima 2026'): string
{
    $created = enc($t->hr, 'POST', '/surveys', ['template_code' => 'climate', 'title' => $title, 'is_anonymous' => true, 'min_responses_per_segment' => 3,
        'closes_at' => '2026-12-20T23:00:00Z', 'audiences' => [['include_all' => true]]]);
    $created->assertCreated();
    $id = (string) $created->json('data.id');
    enc($t->hr, 'POST', "/surveys/{$id}/launch")->assertOk();

    return $id;
}

/**
 * Respuestas completas a partir del formulario: escala con el valor dado, eNPS y comentario.
 *
 * @return array<string, mixed>
 */
function encAnswers(object $t, $user, string $survey, int $scale, int $enps, ?string $comment = null): array
{
    $form = enc($user, 'GET', "/me/surveys/{$survey}");
    $form->assertOk();
    $answers = [];
    foreach ($form->json('data.questions') as $q) {
        $answers[$q['question_code']] = match ($q['kind']) {
            'scale' => $scale,
            'enps' => $enps,
            'text' => $comment,
            default => null,
        };
    }

    return ['answers' => array_filter($answers, fn ($v) => $v !== null)];
}

function encRespondAll(object $t, string $survey, int $scaleOpe = 4, int $scaleVen = 2): void
{
    foreach ($t->people as $unit => $users) {
        foreach ($users as $i => $u) {
            $scale = $unit === 'ven' ? $scaleVen : $scaleOpe;
            $enps = $unit === 'ven' ? 5 : ($unit === 'ope' && $i === 0 ? 7 : 10);
            enc($u, 'POST', "/surveys/{$survey}/responses", encAnswers($t, $u, $survey, $scale, $enps, "Comentario {$unit} {$i}"))->assertCreated();
        }
    }
}

test('ENC-1 · ENC-2 · constructor desde plantilla, vista previa traducida, plantilla propia y versión nueva al publicar', function (): void {
    $templates = enc($this->hr, 'GET', '/survey-templates');
    $this->assertMatchesOpenApi($templates, 'get', '/survey-templates', 200);
    $codes = collect($templates->json('data'))->pluck('template_code')->filter()->values()->all();
    expect($codes)->toEqual(['climate', 'engagement', 'onboarding', 'exit', 'pulse', 'enps', 'custom']);

    $created = enc($this->hr, 'POST', '/surveys', ['template_code' => 'climate', 'title' => 'Clima 2026', 'audiences' => [['org_unit_id' => $this->ope]]]);
    $this->assertMatchesOpenApi($created, 'post', '/surveys', 201);
    $id = (string) $created->json('data.id');
    expect($created->json('data.status'))->toBe('draft')->and($created->json('data.is_anonymous'))->toBeTrue()
        ->and($created->json('data.dimensions'))->toContain('leadership')
        ->and(collect($created->json('data.questions'))->pluck('kind')->unique()->values()->all())->toEqual(['scale', 'enps', 'text']);

    // Lógica de salto y traducción por pregunta en borrador.
    $questions = [
        ['question_code' => 'enps', 'kind' => 'enps', 'text' => '¿Nos recomendarías?', 'translations' => ['en' => ['text' => 'Would you recommend us?']]],
        ['question_code' => 'why_low', 'kind' => 'text', 'text' => '¿Qué falta?', 'is_required' => false, 'logic' => ['question_code' => 'enps', 'in' => ['0', '1', '2', '3', '4', '5', '6']]],
        ['question_code' => 'areas', 'kind' => 'multiple_choice', 'text' => 'Áreas a mejorar', 'options' => ['Liderazgo', 'Carga'], 'dimension' => 'leadership'],
        ['question_code' => 'grid', 'kind' => 'matrix', 'text' => 'Valora', 'options' => ['Herramientas', 'Espacio'], 'scale_min' => 1, 'scale_max' => 5, 'dimension' => 'tools'],
    ];
    $updated = enc($this->hr, 'PATCH', "/surveys/{$id}", ['questions' => $questions, 'languages' => ['es', 'en']]);
    $this->assertMatchesOpenApi($updated, 'patch', '/surveys/{id}', 200);
    expect($updated->json('data.questions'))->toHaveCount(4)->and($updated->json('data.dimensions'))->toContain('tools');

    $preview = enc($this->hr, 'GET', "/surveys/{$id}/preview?language=en");
    $this->assertMatchesOpenApi($preview, 'get', '/surveys/{id}/preview', 200);
    expect($preview->json('data.questions.0.text'))->toBe('Would you recommend us?')->and($preview->json('data.anonymity_notice'))->not->toBe('');

    // 422: lógica que apunta a una pregunta posterior y umbral bajo el mínimo de plataforma.
    $bad = enc($this->hr, 'PATCH', "/surveys/{$id}", ['questions' => [['question_code' => 'a', 'kind' => 'text', 'text' => 'A', 'logic' => ['question_code' => 'b', 'in' => ['x']]]]]);
    $this->assertMatchesOpenApi($bad, 'patch', '/surveys/{id}', 422);
    $low = enc($this->hr, 'PATCH', "/surveys/{$id}", ['min_responses_per_segment' => 2]);
    $this->assertMatchesOpenApi($low, 'patch', '/surveys/{id}', 422);
    expect($low->json('error.details.0.field'))->toBe('min_responses_per_segment');

    // Una versión de un borrador no tiene sentido (409); lanzada, no se edita: se versiona.
    $this->assertMatchesOpenApi(enc($this->hr, 'POST', "/surveys/{$id}/new-version"), 'post', '/surveys/{id}/new-version', 409);
    enc($this->hr, 'POST', "/surveys/{$id}/launch")->assertOk();
    $locked = enc($this->hr, 'PATCH', "/surveys/{$id}", ['title' => 'Otro']);
    $this->assertMatchesOpenApi($locked, 'patch', '/surveys/{id}', 409);
    expect($locked->json('error.code'))->toBe('survey_locked');
    $version = enc($this->hr, 'POST', "/surveys/{$id}/new-version");
    $this->assertMatchesOpenApi($version, 'post', '/surveys/{id}/new-version', 201);
    expect($version->json('data.version'))->toBe(2)->and($version->json('data.previous_version_id'))->toBe($id)
        ->and($version->json('data.status'))->toBe('draft')->and($version->json('data.questions'))->toHaveCount(4);

    // Plantilla propia de la organización.
    $own = enc($this->hr, 'POST', '/survey-templates', ['name' => 'Pulso de planta', 'kind' => 'pulse', 'questions' => $questions]);
    $this->assertMatchesOpenApi($own, 'post', '/survey-templates', 201);
    $fromOwn = enc($this->hr, 'POST', '/surveys', ['survey_template_id' => $own->json('data.id'), 'title' => 'Pulso enero']);
    $fromOwn->assertCreated();
    expect($fromOwn->json('data.kind'))->toBe('pulse')->and($fromOwn->json('data.questions'))->toHaveCount(4);
    $this->assertMatchesOpenApi(enc($this->hr, 'POST', '/survey-templates', ['name' => '', 'kind' => 'pulse', 'questions' => []]), 'post', '/survey-templates', 422);

    // Auditoría de la creación.
    expect(TenancyScope::runAs(ENC_TENANT, fn () => DB::table('audit_events')->where('action', 'survey.created')->where('entity_id', $id)->exists()))->toBeTrue();
});

test('ENC-3 · lanzar congela la población y su segmento, recuerda a quien falta y el código sirve una sola vez', function (): void {
    $id = encLaunchedClimate($this);
    $survey = enc($this->hr, 'GET', "/surveys/{$id}");
    $this->assertMatchesOpenApi($survey, 'get', '/surveys/{id}', 200);
    expect($survey->json('data.status'))->toBe('open')->and($survey->json('data.participation.invited'))->toBe(11);

    // El segmento es el del lanzamiento aunque la persona cambie de área después.
    $juanEmployment = $this->org['employment'];
    TenancyScope::runAs(ENC_TENANT, fn () => DB::table('employment_assignments')->where('employment_id', $juanEmployment)->update(['org_unit_id' => $this->ven]));
    expect(TenancyScope::runAs(ENC_TENANT, fn () => DB::table('survey_participations')->where('employment_id', $juanEmployment)->value('segment_org_unit_id')))->toBe($this->ope);

    // Invitación por aviso a quien tiene usuario.
    expect(TenancyScope::runAs(ENC_TENANT, fn () => DB::table('notifications')->where('category', 'surveys.invited')->count()))->toBe(11);

    $mine = enc($this->employee, 'GET', '/me/surveys');
    $this->assertMatchesOpenApi($mine, 'get', '/me/surveys', 200);
    expect($mine->json('data.0'))->toMatchArray(['id' => $id, 'has_responded' => false, 'is_anonymous' => true]);
    $form = enc($this->employee, 'GET', "/me/surveys/{$id}");
    $this->assertMatchesOpenApi($form, 'get', '/me/surveys/{id}', 200);

    $answered = enc($this->employee, 'POST', "/surveys/{$id}/responses", encAnswers($this, $this->employee, $id, 4, 9));
    $this->assertMatchesOpenApi($answered, 'post', '/surveys/{id}/responses', 201);
    $again = enc($this->employee, 'POST', "/surveys/{$id}/responses", encAnswers($this, $this->employee, $id, 4, 9));
    $this->assertMatchesOpenApi($again, 'post', '/surveys/{id}/responses', 409);
    expect($again->json('error.code'))->toBe('already_responded');
    $missing = enc($this->boss, 'POST', "/surveys/{$id}/responses", ['answers' => ['enps' => 11]]);
    $this->assertMatchesOpenApi($missing, 'post', '/surveys/{id}/responses', 422);

    // Participación por segmento: Almacén (2 invitados) no llega al umbral y se agrupa con Operaciones.
    $participation = enc($this->hr, 'GET', "/surveys/{$id}/participation");
    $this->assertMatchesOpenApi($participation, 'get', '/surveys/{id}/participation', 200);
    $segments = collect($participation->json('data.segments'))->keyBy('name');
    expect($participation->json('data.responded'))->toBe(1)
        ->and($segments->keys()->all())->toEqual(['Operaciones', 'Ventas'])
        ->and($segments['Operaciones'])->toMatchArray(['invited' => 7, 'grouped' => true]);

    // Recordatorio manual solo a quienes faltan.
    $remind = enc($this->hr, 'POST', "/surveys/{$id}/remind");
    $this->assertMatchesOpenApi($remind, 'post', '/surveys/{id}/remind', 200);
    expect($remind->json('data.reminded'))->toBe(10);

    // Enlace o kiosko: código de un solo uso para quien no tiene usuario.
    $codes = enc($this->hr, 'GET', "/surveys/{$id}/access-codes");
    $this->assertMatchesOpenApi($codes, 'get', '/surveys/{id}/access-codes', 200);
    $ven = collect($codes->json('data'))->firstWhere('employee_code', 'VEN1');
    expect($ven['code'])->toHaveLength(8);
    $public = enc(null, 'GET', "/public/surveys/{$ven['code']}");
    $this->assertMatchesOpenApi($public, 'get', '/public/surveys/{code}', 200);
    $answers = ['answers' => collect($public->json('data.questions'))->mapWithKeys(fn ($q) => [$q['question_code'] => match ($q['kind']) {
        'scale' => 3, 'enps' => 8, default => null
    }])->filter()->all()];
    $this->assertMatchesOpenApi(enc(null, 'POST', "/public/surveys/{$ven['code']}/responses", $answers), 'post', '/public/surveys/{code}/responses', 201);
    $this->assertMatchesOpenApi(enc(null, 'POST', "/public/surveys/{$ven['code']}/responses", $answers), 'post', '/public/surveys/{code}/responses', 409);
    $this->assertMatchesOpenApi(enc(null, 'GET', '/public/surveys/ZZZZZZZZ'), 'get', '/public/surveys/{code}', 404);

    // Sin el módulo, el enlace público no existe.
    IdentityFixtures::disableModule(ENC_TENANT, 'engagement');
    enc(null, 'GET', "/public/surveys/{$ven['code']}")->assertNotFound();
});

test('ENC-3 · ciclo de vida por acciones: programar, abrir con la tarea diaria, cerrar al vencer, transiciones inválidas', function (): void {
    $created = enc($this->hr, 'POST', '/surveys', ['template_code' => 'pulse', 'title' => 'Pulso diciembre', 'audiences' => [['org_unit_id' => $this->ven]],
        'opens_at' => '2026-12-12T13:00:00Z', 'closes_at' => '2026-12-15T23:00:00Z']);
    $id = (string) $created->json('data.id');
    $this->assertMatchesOpenApi(enc($this->hr, 'POST', "/surveys/{$id}/close"), 'post', '/surveys/{id}/close', 409);
    $past = enc($this->hr, 'POST', "/surveys/{$id}/schedule", ['opens_at' => '2026-12-01T10:00:00Z']);
    $this->assertMatchesOpenApi($past, 'post', '/surveys/{id}/schedule', 422);
    $scheduled = enc($this->hr, 'POST', "/surveys/{$id}/schedule");
    $this->assertMatchesOpenApi($scheduled, 'post', '/surveys/{id}/schedule', 200);
    expect($scheduled->json('data.status'))->toBe('scheduled');
    expect(enc($this->hr, 'PATCH', "/surveys/{$id}", ['status' => 'open'])->status())->toBe(409);

    $this->travelTo(CarbonImmutable::parse('2026-12-12 13:30:00'));
    Artisan::call('surveys:sweep');
    expect(enc($this->hr, 'GET', "/surveys/{$id}")->json('data.status'))->toBe('open');

    $this->travelTo(CarbonImmutable::parse('2026-12-16 08:00:00'));
    Artisan::call('surveys:sweep');
    $closed = enc($this->hr, 'GET', "/surveys/{$id}");
    expect($closed->json('data.status'))->toBe('closed')->and($closed->json('data.allowed_actions'))->toEqual(['publish', 'archive']);

    // RN-ENC-09: nadie respondió; publicar exige confirmar con nota.
    $low = enc($this->hr, 'POST', "/surveys/{$id}/publish");
    $this->assertMatchesOpenApi($low, 'post', '/surveys/{id}/publish', 422);
    expect($low->json('error.code'))->toBe('low_participation');
    $published = enc($this->hr, 'POST', "/surveys/{$id}/publish", ['confirm_low_participation' => true, 'note' => 'Medición de prueba']);
    $this->assertMatchesOpenApi($published, 'post', '/surveys/{id}/publish', 200);
    $archived = enc($this->hr, 'POST', "/surveys/{$id}/archive");
    $this->assertMatchesOpenApi($archived, 'post', '/surveys/{id}/archive', 200);
    $this->assertMatchesOpenApi(enc($this->hr, 'POST', "/surveys/{$id}/launch"), 'post', '/surveys/{id}/launch', 409);
    $this->assertMatchesOpenApi(enc($this->hr, 'POST', "/surveys/{$id}/archive"), 'post', '/surveys/{id}/archive', 409);

    // Población vacía: 422.
    TenancyScope::runAs(ENC_TENANT, fn () => DB::table('org_units')->insert(['tenant_id' => ENC_TENANT, 'code' => 'VAC', 'name' => 'Vacía']));
    $empty = enc($this->hr, 'POST', '/surveys', ['template_code' => 'pulse', 'title' => 'Sin gente', 'audiences' => [['org_unit_id' => TenancyScope::runAs(ENC_TENANT, fn () => (string) DB::table('org_units')->where('code', 'VAC')->value('id'))]]]);
    $this->assertMatchesOpenApi(enc($this->hr, 'POST', '/surveys/'.$empty->json('data.id').'/launch'), 'post', '/surveys/{id}/launch', 422);
});

test('ENC-4 · las tablas de respuestas anónimas no guardan identidad, IP ni hora, y sus identificadores son aleatorios', function (): void {
    $forbidden = ['user_id', 'employment_id', 'person_id', 'participation_id', 'survey_participation_id', 'ip', 'ip_address', 'user_agent', 'device_id',
        'created_at', 'updated_at', 'submitted_at', 'created_by', 'created_by_user_id'];
    foreach (['survey_responses', 'survey_answers'] as $table) {
        $columns = collect(DB::select('select column_name from information_schema.columns where table_schema = current_schema() and table_name = ?', [$table]))->pluck('column_name')->all();
        expect(array_intersect($columns, $forbidden))->toBe([], "{$table} tiene columnas de identidad");
        $default = DB::selectOne("select column_default from information_schema.columns where table_schema = current_schema() and table_name = ? and column_name = 'id'", [$table])->column_default;
        expect($default)->toContain('gen_random_uuid');
    }

    $id = encLaunchedClimate($this);
    enc($this->employee, 'POST', "/surveys/{$id}/responses", encAnswers($this, $this->employee, $id, 5, 10, 'Todo bien'))->assertCreated();
    TenancyScope::runAs(ENC_TENANT, function () use ($id): void {
        $response = DB::table('survey_responses')->where('survey_id', $id)->first();
        // UUID v4: la versión no codifica la hora de envío (un v7 permitiría cruzarla con la participación).
        expect(substr((string) $response->id, 14, 1))->toBe('4')
            ->and($response->submitted_on)->toBe('2026-12-10')
            ->and(DB::table('survey_response_identities')->count())->toBe(0)
            ->and(DB::table('audit_events')->where('entity_type', 'survey_response')->exists())->toBeFalse();
        $event = DB::table('outbox_events')->where('event_type', DomainEventTypes::SURVEY_RESPONSE_SUBMITTED)->first();
        expect(array_keys(json_decode((string) $event->payload, true)))->toEqual(['survey_id', 'is_anonymous']);
    });
});

test('ENC-4 · ENC-6 · umbral por segmento: Almacén se agrupa, un filtro que aísla personas no procede y los comentarios exigen permiso', function (): void {
    $id = encLaunchedClimate($this);
    // Abierta: aún no hay resultados.
    $this->assertMatchesOpenApi(enc($this->hr, 'GET', "/surveys/{$id}/results"), 'get', '/surveys/{id}/results', 409);
    encRespondAll($this, $id);
    enc($this->hr, 'POST', "/surveys/{$id}/close")->assertOk();

    $results = enc($this->hr, 'GET', "/surveys/{$id}/results");
    $this->assertMatchesOpenApi($results, 'get', '/surveys/{id}/results', 200);
    $leadership = collect($results->json('data.dimensions'))->firstWhere('dimension', 'leadership');
    // 7 respuestas con 4 (75) y 4 con 2 (25) en escala 1-5 → (7·75 + 4·25) / 11 = 56,8.
    expect($results->json('data.responses'))->toBe(11)->and($leadership['score'])->toBe('56.8');

    $heatmap = enc($this->hr, 'GET', "/surveys/{$id}/heatmap");
    $this->assertMatchesOpenApi($heatmap, 'get', '/surveys/{id}/heatmap', 200);
    $rows = collect($heatmap->json('data.rows'))->keyBy('name');
    expect($rows->keys()->all())->toEqual(['Operaciones', 'Ventas'])
        ->and($rows['Operaciones'])->toMatchArray(['responses' => 7, 'grouped' => true, 'insufficient' => false])
        ->and($rows['Ventas']['cells'][0])->toMatchArray(['score' => '25.0', 'delta' => '-31.8']);

    // Filtrar por Almacén (2 respuestas) dejaría ver a dos personas: insuficiente.
    $alm = enc($this->hr, 'GET', "/surveys/{$id}/results?org_unit_id={$this->alm}");
    expect($alm->json('data.insufficient'))->toBeTrue()->and($alm->json('data.responses'))->toBeNull()->and($alm->json('data.dimensions'))->toBe([]);
    // Operaciones (7) deja 4 fuera: procede.
    expect(enc($this->hr, 'GET', "/surveys/{$id}/results?org_unit_id={$this->ope}")->json('data.responses'))->toBe(7);
    $this->assertMatchesOpenApi(enc($this->hr, 'GET', "/surveys/{$id}/results?org_unit_id=x"), 'get', '/surveys/{id}/results', 422);

    $comments = enc($this->hr, 'GET', "/surveys/{$id}/comments");
    $this->assertMatchesOpenApi($comments, 'get', '/surveys/{id}/comments', 200);
    expect($comments->json('data.questions.0.comments'))->toHaveCount(11);
    // El jefe ve resultados pero no los comentarios abiertos (permiso sensible).
    $this->assertMatchesOpenApi(enc($this->boss, 'GET', "/surveys/{$id}/comments"), 'get', '/surveys/{id}/comments', 403);
    // Un colaborador no ve resultados.
    $this->assertMatchesOpenApi(enc($this->employee, 'GET', "/surveys/{$id}/results"), 'get', '/surveys/{id}/results', 403);
    // El jefe solo ve resultados publicados.
    expect(enc($this->boss, 'GET', "/surveys/{$id}/results")->status())->toBe(404);
});

test('ENC-5 · eNPS con promotores, pasivos y detractores, por segmento y con tendencia entre mediciones', function (): void {
    $first = encLaunchedClimate($this, 'Clima 2025');
    encRespondAll($this, $first);
    enc($this->hr, 'POST', "/surveys/{$first}/close")->assertOk();

    // Operaciones+Almacén: 1 pasivo (7) y 6 promotores (10); Ventas: 4 detractores (5).
    $enps = enc($this->hr, 'GET', "/surveys/{$first}/enps");
    $this->assertMatchesOpenApi($enps, 'get', '/surveys/{id}/enps', 200);
    expect($enps->json('data.enps'))->toMatchArray(['responses' => 11, 'promoters' => 6, 'passives' => 1, 'detractors' => 4, 'score' => '18.2']);
    $byUnit = collect($enps->json('data.segments'))->keyBy('name');
    expect($byUnit['Ventas']['enps']['score'])->toBe('-100.0')->and($byUnit->has('Almacén'))->toBeFalse();
    $this->assertMatchesOpenApi(enc($this->hr, 'GET', "/surveys/{$first}/enps?by=salary"), 'get', '/surveys/{id}/enps', 422);

    $this->travelTo(CarbonImmutable::parse('2026-12-11 10:00:00'));
    $second = encLaunchedClimate($this, 'Clima 2026');
    foreach ($this->people as $users) {
        foreach ($users as $u) {
            enc($u, 'POST', "/surveys/{$second}/responses", encAnswers($this, $u, $second, 4, 10))->assertCreated();
        }
    }
    enc($this->hr, 'POST', "/surveys/{$second}/close")->assertOk();

    $trend = enc($this->hr, 'GET', '/enps-trend?kind=climate');
    $this->assertMatchesOpenApi($trend, 'get', '/enps-trend', 200);
    expect(collect($trend->json('data.points'))->pluck('score')->all())->toEqual(['18.2', '100.0'])
        ->and($trend->json('data.points.1.change'))->toBe('81.8');
    $this->assertMatchesOpenApi(enc($this->hr, 'GET', '/enps-trend?kind=otro'), 'get', '/enps-trend', 422);

    // La segunda medición se compara con la anterior en resultados.
    $results = enc($this->hr, 'GET', "/surveys/{$second}/results");
    expect($results->json('data.previous.survey_id'))->toBe($first)
        ->and(collect($results->json('data.dimensions'))->firstWhere('dimension', 'leadership')['previous_score'])->toBe('56.8');
});

test('ENC-7 · plan de acción por dimensión con tareas, tablero por unidad y alerta por vencimiento', function (): void {
    $id = encLaunchedClimate($this);
    encRespondAll($this, $id);
    enc($this->hr, 'POST', "/surveys/{$id}/close")->assertOk();
    enc($this->hr, 'POST', "/surveys/{$id}/publish")->assertOk();

    $bad = enc($this->boss, 'POST', '/action-plans', ['survey_id' => $id, 'title' => 'Mejorar liderazgo', 'dimension' => 'salario', 'org_unit_id' => $this->ope]);
    $this->assertMatchesOpenApi($bad, 'post', '/action-plans', 422);
    $created = enc($this->boss, 'POST', '/action-plans', ['survey_id' => $id, 'title' => 'Mejorar liderazgo', 'dimension' => 'leadership', 'org_unit_id' => $this->ope,
        'owner_user_id' => (string) $this->boss->id, 'due_on' => '2027-01-31']);
    $this->assertMatchesOpenApi($created, 'post', '/action-plans', 201);
    $plan = (string) $created->json('data.id');
    expect($created->json('data.status'))->toBe('draft')->and($created->json('data.baseline_score'))->toBe('75.00');

    $item = enc($this->boss, 'POST', "/action-plans/{$plan}/items", ['description' => 'Reunión 1:1 quincenal', 'owner_user_id' => (string) $this->boss->id, 'due_on' => '2027-01-15']);
    $this->assertMatchesOpenApi($item, 'post', '/action-plans/{id}/items', 201);
    $itemId = (string) $item->json('data.items.0.id');
    expect(TenancyScope::runAs(ENC_TENANT, fn () => DB::table('hr_tasks')->where('id', $item->json('data.items.0.hr_task_id'))->value('status')))->toBe('pending');

    $this->assertMatchesOpenApi(enc($this->boss, 'POST', "/action-plans/{$plan}/complete"), 'post', '/action-plans/{id}/complete', 409);
    $active = enc($this->boss, 'POST', "/action-plans/{$plan}/activate");
    $this->assertMatchesOpenApi($active, 'post', '/action-plans/{id}/activate', 200);
    $patched = enc($this->boss, 'PATCH', "/action-plans/{$plan}/items/{$itemId}", ['status' => 'done', 'progress_note' => 'Hecho']);
    $this->assertMatchesOpenApi($patched, 'patch', '/action-plans/{id}/items/{item_id}', 200);
    expect($patched->json('data.progress'))->toBe(100)
        ->and(TenancyScope::runAs(ENC_TENANT, fn () => DB::table('hr_tasks')->where('id', $item->json('data.items.0.hr_task_id'))->value('status')))->toBe('done');

    $list = enc($this->boss, 'GET', '/action-plans');
    $this->assertMatchesOpenApi($list, 'get', '/action-plans', 200);
    $this->assertMatchesOpenApi(enc($this->boss, 'GET', "/action-plans/{$plan}"), 'get', '/action-plans/{id}', 200);
    $this->assertMatchesOpenApi(enc($this->boss, 'PATCH', "/action-plans/{$plan}", ['title' => 'Liderazgo cercano']), 'patch', '/action-plans/{id}', 200);
    $dashboard = enc($this->hr, 'GET', '/action-plans-dashboard');
    $this->assertMatchesOpenApi($dashboard, 'get', '/action-plans-dashboard', 200);

    // Otro plan vencido sin avance: alerta al responsable y a RRHH una sola vez.
    $late = enc($this->hr, 'POST', '/action-plans', ['survey_id' => $id, 'title' => 'Carga', 'dimension' => 'workload', 'org_unit_id' => $this->ven, 'due_on' => '2026-12-20']);
    enc($this->hr, 'POST', '/action-plans/'.$late->json('data.id').'/activate')->assertOk();
    $this->travelTo(CarbonImmutable::parse('2026-12-21 08:00:00'));
    Artisan::call('surveys:sweep');
    Artisan::call('surveys:sweep');
    expect(TenancyScope::runAs(ENC_TENANT, fn () => DB::table('notifications')->where('category', 'surveys.action_plan_overdue')->count()))->toBeGreaterThanOrEqual(1)
        ->and(TenancyScope::runAs(ENC_TENANT, fn () => DB::table('outbox_events')->where('event_type', DomainEventTypes::ACTION_PLAN_OVERDUE)->count()))->toBe(1);

    $cancel = enc($this->hr, 'POST', '/action-plans/'.$late->json('data.id').'/cancel');
    $this->assertMatchesOpenApi($cancel, 'post', '/action-plans/{id}/cancel', 422);
    $cancelled = enc($this->hr, 'POST', '/action-plans/'.$late->json('data.id').'/cancel', ['reason' => 'Se reorganizó el área']);
    $this->assertMatchesOpenApi($cancelled, 'post', '/action-plans/{id}/cancel', 200);
    $this->assertMatchesOpenApi(enc($this->boss, 'POST', "/action-plans/{$plan}/complete"), 'post', '/action-plans/{id}/complete', 200);
    // El colaborador no gestiona planes.
    $this->assertMatchesOpenApi(enc($this->employee, 'GET', '/action-plans'), 'get', '/action-plans', 403);
});

test('ENC-8 · encuesta automática por hito de ingreso, de salida desde el proceso de salida y pulso recurrente', function (): void {
    // Hito: a los 30 días del ingreso.
    $onb = enc($this->hr, 'POST', '/surveys', ['template_code' => 'onboarding', 'title' => 'Mis primeros 30 días', 'delivery' => 'automatic',
        'trigger' => 'hire_milestone', 'trigger_day_offset' => 30]);
    $onb->assertCreated();
    enc($this->hr, 'POST', '/surveys/'.$onb->json('data.id').'/launch')->assertOk();
    [$newPerson, $newEmployment] = encEmployee($this, $this->ven, 'NUEVO', '2026-11-10');
    $newUser = F::user(ENC_TENANT, 'empleado', $newPerson);
    Artisan::call('surveys:sweep');
    Artisan::call('surveys:sweep');
    expect(TenancyScope::runAs(ENC_TENANT, fn () => DB::table('survey_participations')->where('survey_id', $onb->json('data.id'))->pluck('employment_id')->all()))->toBe([$newEmployment])
        ->and(enc($newUser, 'GET', '/me/surveys')->json('data.0.id'))->toBe($onb->json('data.id'));

    // Salida: consume offboarding.exit_survey_requested (OFF-3) y es idempotente.
    $exit = enc($this->hr, 'POST', '/surveys', ['template_code' => 'exit', 'title' => 'Encuesta de salida', 'delivery' => 'automatic', 'trigger' => 'exit']);
    enc($this->hr, 'POST', '/surveys/'.$exit->json('data.id').'/launch')->assertOk();
    $event = new OutboxEvent;
    $event->forceFill(['id' => (string) Str::uuid(), 'tenant_id' => ENC_TENANT, 'event_type' => DomainEventTypes::OFFBOARDING_EXIT_SURVEY_REQUESTED,
        'aggregate_type' => 'offboarding_case', 'aggregate_id' => (string) Str::uuid(), 'payload' => ['employment_id' => $this->org['employment']]]);
    $subscriber = app(ExitSurveyOnOffboarding::class);
    expect($subscriber->handles())->toBe([DomainEventTypes::OFFBOARDING_EXIT_SURVEY_REQUESTED]);
    $subscriber->handle($event);
    $subscriber->handle($event);
    expect(TenancyScope::runAs(ENC_TENANT, fn () => DB::table('survey_participations')->where('survey_id', $exit->json('data.id'))->count()))->toBe(1)
        ->and(TenancyScope::runAs(ENC_TENANT, fn () => DB::table('outbox_events')->where('event_type', DomainEventTypes::SURVEY_INVITATION_SENT)->where('payload->reason', 'exit')->count()))->toBe(1);

    // Pulso mensual: al cumplirse el mes se lanza la siguiente medición como nueva versión.
    $pulse = enc($this->hr, 'POST', '/surveys', ['template_code' => 'pulse', 'title' => 'Pulso', 'recurrence' => 'monthly', 'audiences' => [['org_unit_id' => $this->ven]],
        'closes_at' => '2026-12-17T23:00:00Z']);
    $pulseId = (string) $pulse->json('data.id');
    enc($this->hr, 'POST', "/surveys/{$pulseId}/launch")->assertOk();
    $this->travelTo(CarbonImmutable::parse('2027-01-11 08:00:00'));
    Artisan::call('surveys:sweep');
    Artisan::call('surveys:sweep');
    $next = TenancyScope::runAs(ENC_TENANT, fn () => DB::table('surveys')->where('previous_version_id', $pulseId)->get());
    expect($next)->toHaveCount(1)->and($next[0]->status)->toBe('open')->and((int) $next[0]->version)->toBe(2);
});

test('permisos, módulo apagado y aislamiento entre organizaciones', function (): void {
    $id = encLaunchedClimate($this);
    // 403 sin permiso: el colaborador no crea ni lanza.
    $this->assertMatchesOpenApi(enc($this->employee, 'POST', '/surveys', ['template_code' => 'pulse', 'title' => 'X']), 'post', '/surveys', 403);
    $this->assertMatchesOpenApi(enc($this->employee, 'GET', '/surveys'), 'get', '/surveys', 403);
    $this->assertMatchesOpenApi(enc($this->boss, 'POST', "/surveys/{$id}/launch"), 'post', '/surveys/{id}/launch', 403);
    // 422 con datos inválidos.
    $this->assertMatchesOpenApi(enc($this->hr, 'POST', '/surveys', ['title' => '', 'kind' => 'otro']), 'post', '/surveys', 422);
    // Aislamiento: la encuesta de A no existe para B.
    $this->assertMatchesOpenApi(enc($this->outsider, 'GET', "/surveys/{$id}"), 'get', '/surveys/{id}', 404);
    expect(enc($this->outsider, 'GET', '/surveys')->json('data'))->toBe([]);
    $outsiderEmployee = F::user(ENC_OTHER, 'empleado');
    expect(enc($outsiderEmployee, 'GET', "/me/surveys/{$id}")->status())->toBe(404);
    // Módulo apagado.
    IdentityFixtures::disableModule(ENC_TENANT, 'engagement');
    $off = enc($this->hr, 'GET', '/surveys');
    $this->assertMatchesOpenApi($off, 'get', '/surveys', 403);
    expect($off->json('error.code'))->toBe('module_not_enabled');
    expect(enc($this->employee, 'GET', '/me/surveys')->json('error.code'))->toBe('module_not_enabled');
});
