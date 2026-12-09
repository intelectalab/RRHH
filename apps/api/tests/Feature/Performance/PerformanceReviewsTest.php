<?php

/**
 * DES-1 a DES-6 · Evaluación de desempeño: formularios y escalas versionados, campañas con población por filtros y
 * ajustes persona a persona, red de evaluadores con pares propuestos y jefe vigente a la fecha de corte, ejecución con
 * guardado parcial y bandeja, calibración con ajustes justificados y resultados publicados con anonimato, devolución,
 * acuse, informe en el legajo y pestaña de la ficha. Caso feliz, permiso, módulo apagado, 422, aislamiento,
 * transiciones inválidas y contrato.
 */

use App\Modules\Performance\Domain\ResultCalculator;
use App\Modules\Performance\Infrastructure\Subscribers\ReviewsOnTermination;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\Models\OutboxEvent;
use App\Shared\Outbox\OutboxService;
use App\Shared\Tenancy\TenancyScope;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\AttendanceFixtures as F;
use Tests\Support\IdentityFixtures;

uses(DatabaseTransactions::class);

const DES_TENANT = 'aaaaaaaa-0de5-4000-8000-00000000000a';
const DES_OTHER = 'bbbbbbbb-0de5-4000-8000-00000000000b';

beforeEach(function (): void {
    if (DB::getDriverName() !== 'pgsql') {
        test()->markTestSkipped('Requiere PostgreSQL.');
    }
    $this->travelTo(CarbonImmutable::parse('2026-12-01 10:00:00'));
    Storage::fake('s3');
    TenancyScope::clear();
    F::tenant(DES_TENANT, 'des-org');
    F::tenant(DES_OTHER, 'des-otra');

    $this->o = TenancyScope::runAs(DES_TENANT, function (): array {
        $t = DES_TENANT;
        $entity = (string) Str::uuid();
        DB::table('legal_entities')->insert(['id' => $entity, 'tenant_id' => $t, 'legal_name' => 'Desempeño Demo S.A.C.', 'country_code' => 'PE',
            'tax_id' => '20'.random_int(100000000, 999999999), 'currency' => 'PEN', 'timezone' => 'America/Lima', 'status' => 'active']);
        $site = (string) Str::uuid();
        DB::table('sites')->insert(['id' => $site, 'tenant_id' => $t, 'legal_entity_id' => $entity, 'code' => 'LIM', 'name' => 'Sede Lima', 'timezone' => 'America/Lima']);
        $com = (string) Str::uuid();
        $ven = (string) Str::uuid();
        $adm = (string) Str::uuid();
        DB::table('org_units')->insert(['id' => $com, 'tenant_id' => $t, 'code' => 'COM', 'name' => 'Comercial']);
        DB::table('org_units')->insert(['id' => $ven, 'tenant_id' => $t, 'code' => 'VEN', 'name' => 'Ventas', 'parent_id' => $com]);
        DB::table('org_units')->insert(['id' => $adm, 'tenant_id' => $t, 'code' => 'ADM', 'name' => 'Administración']);
        $lead = (string) Str::uuid();
        $staff = (string) Str::uuid();
        DB::table('job_levels')->insert(['id' => $lead, 'tenant_id' => $t, 'code' => 'L1', 'name' => 'Jefaturas', 'rank' => 2]);
        DB::table('job_levels')->insert(['id' => $staff, 'tenant_id' => $t, 'code' => 'L2', 'name' => 'Analistas', 'rank' => 1]);
        $jef = (string) Str::uuid();
        $ana = (string) Str::uuid();
        DB::table('job_profiles')->insert(['id' => $jef, 'tenant_id' => $t, 'code' => 'JEF', 'name' => 'Jefe comercial', 'job_level_id' => $lead]);
        DB::table('job_profiles')->insert(['id' => $ana, 'tenant_id' => $t, 'code' => 'ANA', 'name' => 'Analista comercial', 'job_level_id' => $staff]);
        $teamwork = (string) Str::uuid();
        $client = (string) Str::uuid();
        DB::table('competencies')->insert(['id' => $teamwork, 'tenant_id' => $t, 'code' => 'TEQ', 'name' => 'Trabajo en equipo']);
        DB::table('competencies')->insert(['id' => $client, 'tenant_id' => $t, 'code' => 'OCL', 'name' => 'Orientación al cliente']);
        DB::table('job_profile_competencies')->insert(['tenant_id' => $t, 'job_profile_id' => $ana, 'competency_id' => $teamwork, 'required_level' => 3]);
        DB::table('job_profile_competencies')->insert(['tenant_id' => $t, 'job_profile_id' => $ana, 'competency_id' => $client, 'required_level' => 2]);

        $people = [];
        $mk = function (string $name, string $unit, string $profile, array $managers) use ($t, $entity, $site, &$people): string {
            $person = (string) Str::uuid();
            $emp = (string) Str::uuid();
            DB::table('people')->insert(['id' => $person, 'tenant_id' => $t, 'first_names' => $name, 'paternal_surname' => 'Prueba']);
            DB::table('employments')->insert(['id' => $emp, 'tenant_id' => $t, 'person_id' => $person, 'legal_entity_id' => $entity,
                'employee_code' => strtoupper($name), 'hire_date' => '2024-01-01', 'status' => 'active']);
            foreach ($managers as [$from, $to, $manager]) {
                DB::table('employment_assignments')->insert(['tenant_id' => $t, 'employment_id' => $emp, 'job_profile_id' => $profile, 'org_unit_id' => $unit,
                    'site_id' => $site, 'manager_employment_id' => $manager, 'valid_from' => $from, 'valid_to' => $to]);
            }
            $people[$name] = $person;

            return $emp;
        };
        $nora = $mk('Nora', $com, $jef, [['2024-01-01', null, null]]);
        $marta = $mk('Marta', $com, $jef, [['2024-01-01', null, null]]);
        // Juan: su jefe fue Nora hasta setiembre; desde octubre es Marta (jefe reciente, RN-DES-10).
        $juan = $mk('Juan', $ven, $ana, [['2024-01-01', '2026-09-30', $nora], ['2026-10-01', null, $marta]]);
        $pedro = $mk('Pedro', $ven, $ana, [['2024-01-01', null, $juan]]);
        $lucia = $mk('Lucia', $ven, $ana, [['2024-01-01', null, $juan]]);
        $rosa = $mk('Rosa', $ven, $ana, [['2024-01-01', null, $marta]]);
        $leo = $mk('Leo', $adm, $ana, [['2024-01-01', null, null]]);

        return compact('entity', 'com', 'ven', 'adm', 'lead', 'staff', 'jef', 'ana', 'teamwork', 'client', 'nora', 'marta', 'juan', 'pedro', 'lucia', 'rosa', 'leo') + ['people' => $people];
    });
    $p = $this->o['people'];
    $this->admin = F::user(DES_TENANT, 'admin_empresa');
    $this->hr = F::user(DES_TENANT, 'rrhh');
    $this->marta = F::user(DES_TENANT, 'manager', $p['Marta']);
    $this->nora = F::user(DES_TENANT, 'manager', $p['Nora']);
    $this->juan = F::user(DES_TENANT, 'empleado', $p['Juan']);
    $this->pedro = F::user(DES_TENANT, 'empleado', $p['Pedro']);
    $this->lucia = F::user(DES_TENANT, 'empleado', $p['Lucia']);
    $this->rosa = F::user(DES_TENANT, 'empleado', $p['Rosa']);
    $this->other = F::user(DES_OTHER, 'admin_empresa');
});

afterEach(fn () => TenancyScope::clear());

/** @param array<string, mixed> $body */
function des($user, string $method, string $path, array $body = []): TestResponse
{
    return F::call($user, (string) $user->tenant_id, $method, $path, $body);
}

/** Escala 1 a 5 y formulario publicado con competencias del perfil (60), preguntas (40) y resumen. */
function desForm(object $t): array
{
    $scale = des($t->hr, 'POST', '/rating-scales', ['name' => 'Escala 1 a 5', 'min_value' => 1, 'max_value' => 5, 'levels' => [
        ['value' => 1, 'label' => 'No cumple'], ['value' => 2, 'label' => 'Cumple parcialmente'], ['value' => 3, 'label' => 'Cumple'],
        ['value' => 4, 'label' => 'Supera'], ['value' => 5, 'label' => 'Excepcional']]])->assertCreated()->json('data.id');
    $template = des($t->hr, 'POST', '/review-templates', ['name' => 'Evaluación anual', 'rating_scale_id' => $scale, 'sections' => [
        ['title' => 'Competencias del puesto', 'kind' => 'competencies', 'weight' => 60, 'competencies_from_job_profile' => true],
        ['title' => 'Resultados', 'kind' => 'questions', 'weight' => 40, 'questions' => [
            ['text' => '¿Cumplió sus metas del año?', 'kind' => 'rating'],
            ['text' => 'Logro principal según su jefe', 'kind' => 'text', 'applies_to' => ['manager']],
        ]],
        ['title' => 'Resumen', 'kind' => 'summary', 'questions' => [['text' => 'Comentario general', 'kind' => 'text', 'is_required' => false]]],
    ]])->assertCreated()->json('data.id');
    des($t->hr, 'POST', "/review-templates/{$template}/publish")->assertOk();

    return [$scale, $template];
}

/** Campaña lanzada con Juan como evaluado (360°, pesos jefe 50, auto 20, otros 30). */
function desLaunched(object $t, string $template, string $kind = 'd360'): array
{
    $cycle = des($t->hr, 'POST', '/review-cycles', ['name' => 'Evaluación 2026', 'kind' => $kind, 'period_start' => '2026-01-01', 'period_end' => '2026-11-30',
        'evaluation_due_on' => '2026-12-15', 'feedback_due_on' => '2026-12-31', 'review_template_id' => $template, 'legal_entity_id' => $t->o['entity'],
        'self_weight' => '20', 'manager_weight' => '50', 'peer_weight' => '10', 'report_weight' => '10', 'other_weight' => '10'])->assertCreated()->json('data.id');
    $participant = des($t->hr, 'POST', "/review-cycles/{$cycle}/participants", ['employment_id' => $t->o['juan']])->assertCreated()->json('data.id');
    des($t->hr, 'POST', "/review-cycles/{$cycle}/launch")->assertOk();

    return [$cycle, $participant];
}

/** @return array<string, string> relación (o nombre del evaluador) => id de la evaluación */
function desReviews(string $participant): array
{
    return TenancyScope::runAs(DES_TENANT, fn () => DB::table('reviews as r')->join('employments as e', 'e.id', '=', 'r.reviewer_employment_id')
        ->where('r.performance_cycle_participant_id', $participant)->get(['r.id', 'e.employee_code'])->pluck('id', 'employee_code')->map(fn ($v) => (string) $v)->all());
}

/** Respuestas completas de una evaluación según su formulario. */
function desAnswers(array $form, float $rating): array
{
    $out = [];
    foreach ($form['sections'] as $s) {
        foreach ($s['competencies'] as $c) {
            $out[] = ['section_id' => $s['id'], 'competency_id' => $c['competency_id'], 'rating' => $rating];
        }
        foreach ($s['questions'] as $q) {
            $out[] = $q['kind'] === 'text' ? ['question_id' => $q['id'], 'comment' => 'Comentario de '.$rating] : ['question_id' => $q['id'], 'rating' => $rating];
        }
    }

    return $out;
}

test('DES-2 · escalas y formularios versionados: el borrador se edita, publicado queda fijo y la versión nueva parte de la anterior', function (): void {
    expect(des($this->juan, 'POST', '/rating-scales', ['name' => 'X'])->assertForbidden()->json('error.code'))->toBe('forbidden');
    $bad = des($this->hr, 'POST', '/rating-scales', ['name' => 'Mala', 'min_value' => 1, 'max_value' => 5, 'levels' => [['value' => 9, 'label' => 'Fuera']]]);
    $this->assertMatchesOpenApi($bad, 'post', '/rating-scales', 422);

    $scale = des($this->hr, 'POST', '/rating-scales', ['name' => 'Escala 1 a 5', 'min_value' => 1, 'max_value' => 5, 'levels' => [
        ['value' => 1, 'label' => 'No cumple'], ['value' => 3, 'label' => 'Cumple'], ['value' => 5, 'label' => 'Excepcional', 'description' => 'Referente del área']]]);
    $this->assertMatchesOpenApi($scale, 'post', '/rating-scales', 201);
    $scaleId = $scale->json('data.id');
    $this->assertMatchesOpenApi(des($this->marta, 'GET', "/rating-scales/{$scaleId}")->assertOk(), 'get', '/rating-scales/{id}', 200);

    // Sin escala no se publica un formulario que califica; los pesos deben sumar 100.
    $noScale = des($this->hr, 'POST', '/review-templates', ['name' => 'Sin escala', 'sections' => [['title' => 'Metas', 'kind' => 'questions', 'questions' => [['text' => '¿Cumplió?']]]]]);
    $this->assertMatchesOpenApi($noScale, 'post', '/review-templates', 201);
    $this->assertMatchesOpenApi(des($this->hr, 'POST', '/review-templates/'.$noScale->json('data.id').'/publish'), 'post', '/review-templates/{id}/publish', 422);
    $weights = des($this->hr, 'POST', '/review-templates', ['name' => 'Pesos', 'rating_scale_id' => $scaleId, 'sections' => [
        ['title' => 'A', 'kind' => 'questions', 'weight' => 30, 'questions' => [['text' => 'P1']]], ['title' => 'B', 'kind' => 'questions', 'weight' => 30, 'questions' => [['text' => 'P2']]]]])->json('data.id');
    des($this->hr, 'POST', "/review-templates/{$weights}/publish")->assertStatus(422);
    des($this->hr, 'POST', '/review-templates', ['name' => 'Mal', 'sections' => [['title' => 'X', 'kind' => 'otro']]])->assertStatus(422);
    des($this->hr, 'POST', '/review-templates', ['name' => 'Mal', 'sections' => [['title' => 'X', 'kind' => 'questions', 'competencies_from_job_profile' => true]]])->assertStatus(422);

    $tpl = des($this->hr, 'POST', '/review-templates', ['name' => 'Anual', 'rating_scale_id' => $scaleId, 'sections' => [
        ['title' => 'Competencias', 'kind' => 'competencies', 'weight' => 60, 'competencies_from_job_profile' => true],
        ['title' => 'Metas', 'kind' => 'questions', 'weight' => 40, 'questions' => [['text' => '¿Cumplió?', 'kind' => 'rating', 'competency_id' => $this->o['client']]]]]]);
    $id = $tpl->json('data.id');
    $edit = des($this->hr, 'PATCH', "/review-templates/{$id}", ['name' => 'Evaluación anual']);
    $this->assertMatchesOpenApi($edit, 'patch', '/review-templates/{id}', 200);
    expect($edit->json('data'))->toMatchArray(['name' => 'Evaluación anual', 'status' => 'draft', 'version' => 1])->and($edit->json('data.sections'))->toHaveCount(2);
    $pub = des($this->hr, 'POST', "/review-templates/{$id}/publish");
    $this->assertMatchesOpenApi($pub, 'post', '/review-templates/{id}/publish', 200);
    expect($pub->json('data.status'))->toBe('published')->and($pub->json('data.allowed_actions'))->toBe(['archive', 'new-version']);
    $locked = des($this->hr, 'PATCH', "/review-templates/{$id}", ['name' => 'Otro']);
    $this->assertMatchesOpenApi($locked, 'patch', '/review-templates/{id}', 409);
    expect($locked->json('error.code'))->toBe('template_not_editable');
    // La escala ya la usa un formulario publicado: no cambia.
    $this->assertMatchesOpenApi(des($this->hr, 'PATCH', "/rating-scales/{$scaleId}", ['name' => 'Otra']), 'patch', '/rating-scales/{id}', 409);

    $v2 = des($this->hr, 'POST', "/review-templates/{$id}/new-version");
    $this->assertMatchesOpenApi($v2, 'post', '/review-templates/{id}/new-version', 201);
    expect($v2->json('data'))->toMatchArray(['status' => 'draft', 'version' => 2, 'previous_version_id' => $id])->and($v2->json('data.sections'))->toHaveCount(2);
    expect(des($this->hr, 'POST', "/review-templates/{$id}/new-version")->assertStatus(409)->json('error.code'))->toBe('draft_version_exists');
    $this->assertMatchesOpenApi(des($this->marta, 'GET', '/review-templates')->assertOk(), 'get', '/review-templates', 200);
    $this->assertMatchesOpenApi(des($this->hr, 'POST', "/review-templates/{$id}/archive"), 'post', '/review-templates/{id}/archive', 200);
    $this->assertMatchesOpenApi(des($this->hr, 'POST', "/review-templates/{$id}/archive"), 'post', '/review-templates/{id}/archive', 409);
    $this->assertMatchesOpenApi(des($this->hr, 'POST', "/rating-scales/{$scaleId}/archive"), 'post', '/rating-scales/{id}/archive', 200);

    // Otra organización no ve los formularios.
    $this->assertMatchesOpenApi(des($this->other, 'GET', "/review-templates/{$id}"), 'get', '/review-templates/{id}', 404);
    IdentityFixtures::disableModule(DES_TENANT, 'performance');
    expect(des($this->hr, 'GET', '/review-templates')->assertForbidden()->json('error.code'))->toBe('module_not_enabled');
});

test('DES-1 · la campaña arma su población con filtros, se ajusta persona a persona, se clona y sigue su máquina de estados', function (): void {
    [, $template] = desForm($this);
    $base = ['name' => 'Evaluación 2026', 'kind' => 'd270', 'period_start' => '2026-01-01', 'period_end' => '2026-11-30', 'review_template_id' => $template,
        'legal_entity_id' => $this->o['entity'], 'evaluation_due_on' => '2026-12-15', 'population_filters' => ['org_unit_ids' => [$this->o['com']]]];
    expect(des($this->juan, 'POST', '/review-cycles', $base)->assertForbidden()->json('error.code'))->toBe('forbidden');
    $this->assertMatchesOpenApi(des($this->hr, 'POST', '/review-cycles', $base + ['self_weight' => 20, 'manager_weight' => 50]), 'post', '/review-cycles', 422);
    des($this->hr, 'POST', '/review-cycles', ['period_end' => '2025-01-01'] + $base)->assertStatus(422);

    $created = des($this->hr, 'POST', '/review-cycles', $base + ['self_weight' => 20, 'manager_weight' => 50, 'report_weight' => 30,
        'level_templates' => [['job_level_id' => $this->o['staff'], 'review_template_id' => $template]]]);
    $this->assertMatchesOpenApi($created, 'post', '/review-cycles', 201);
    $id = $created->json('data.id');
    expect($created->json('data'))->toMatchArray(['status' => 'draft', 'kind' => 'd270', 'min_anonymous_responses' => 3, 'manager_weight' => '50.00'])
        ->and($created->json('data.level_templates.0.job_level_name'))->toBe('Analistas')
        ->and($created->json('data.allowed_actions'))->toBe(['launch', 'cancel']);

    // Población por filtros: Comercial con su unidad hija Ventas; Leo (Administración) queda fuera.
    $populated = des($this->hr, 'POST', "/review-cycles/{$id}/populate");
    $this->assertMatchesOpenApi($populated, 'post', '/review-cycles/{id}/populate', 200);
    expect($populated->json('data.counts.participants'))->toBe(6);
    $list = des($this->hr, 'GET', "/review-cycles/{$id}/participants");
    $this->assertMatchesOpenApi($list, 'get', '/review-cycles/{id}/participants', 200);
    expect(collect($list->json('data'))->pluck('employee_code')->sort()->values()->all())->toBe(['JUAN', 'LUCIA', 'MARTA', 'NORA', 'PEDRO', 'ROSA']);

    // Ajuste persona a persona: agregar a Leo y excluir a Nora con motivo.
    $leo = des($this->hr, 'POST', "/review-cycles/{$id}/participants", ['employment_id' => $this->o['leo']]);
    $this->assertMatchesOpenApi($leo, 'post', '/review-cycles/{id}/participants', 201);
    expect($leo->json('data.is_manual'))->toBeTrue();
    $this->assertMatchesOpenApi(des($this->hr, 'POST', "/review-cycles/{$id}/participants", ['employment_id' => $this->o['leo']]), 'post', '/review-cycles/{id}/participants', 409);
    $noraId = collect($list->json('data'))->firstWhere('employee_code', 'NORA')['id'];
    $this->assertMatchesOpenApi(des($this->hr, 'POST', "/review-cycle-participants/{$noraId}/exclude"), 'post', '/review-cycle-participants/{id}/exclude', 422);
    $excluded = des($this->hr, 'POST', "/review-cycle-participants/{$noraId}/exclude", ['reason' => 'Licencia prolongada']);
    $this->assertMatchesOpenApi($excluded, 'post', '/review-cycle-participants/{id}/exclude', 200);
    expect($excluded->json('data'))->toMatchArray(['status' => 'excluded', 'exclusion_reason' => 'Licencia prolongada']);
    // Sin el permiso de resultados (el jefe tampoco lo tiene sobre Nora), el resultado no viaja.
    expect(des($this->marta, 'GET', "/review-cycle-participants/{$noraId}")->assertNotFound()->status())->toBe(404);
    // Volver a armar la población conserva a Leo (a mano) y a Nora (excluida).
    expect(des($this->hr, 'POST', "/review-cycles/{$id}/populate")->json('data.counts'))->toMatchArray(['participants' => 6, 'excluded' => 1]);
    $this->assertMatchesOpenApi(des($this->hr, 'POST', "/review-cycle-participants/{$noraId}/include"), 'post', '/review-cycle-participants/{id}/include', 200);
    des($this->hr, 'POST', "/review-cycle-participants/{$noraId}/exclude", ['reason' => 'Licencia prolongada'])->assertOk();

    $edited = des($this->hr, 'PATCH', "/review-cycles/{$id}", ['name' => 'Evaluación anual 2026', 'status' => 'closed']);
    $this->assertMatchesOpenApi($edited, 'patch', '/review-cycles/{id}', 200);
    expect($edited->json('data'))->toMatchArray(['name' => 'Evaluación anual 2026', 'status' => 'draft']);

    // Transición inválida y clonación.
    $bad = des($this->hr, 'POST', "/review-cycles/{$id}/close");
    $this->assertMatchesOpenApi($bad, 'post', '/review-cycles/{id}/close', 409);
    expect($bad->json('error.code'))->toBe('invalid_transition');
    $clone = des($this->hr, 'POST', "/review-cycles/{$id}/clone", ['name' => 'Evaluación 2027', 'period_start' => '2027-01-01', 'period_end' => '2027-11-30']);
    $this->assertMatchesOpenApi($clone, 'post', '/review-cycles/{id}/clone', 201);
    expect($clone->json('data'))->toMatchArray(['name' => 'Evaluación 2027', 'status' => 'draft', 'cloned_from_cycle_id' => $id, 'report_weight' => '30.00'])
        ->and($clone->json('data.counts.participants'))->toBe(0)->and($clone->json('data.level_templates'))->toHaveCount(1);
    $cancel = des($this->hr, 'POST', '/review-cycles/'.$clone->json('data.id').'/cancel');
    $this->assertMatchesOpenApi($cancel, 'post', '/review-cycles/{id}/cancel', 422);
    $this->assertMatchesOpenApi(des($this->hr, 'POST', '/review-cycles/'.$clone->json('data.id').'/cancel', ['reason' => 'Duplicada']), 'post', '/review-cycles/{id}/cancel', 200);

    // Lanzar: población congelada con su jefe a la fecha de corte; 270° crea auto, jefe y subordinados.
    expect(des($this->marta, 'POST', "/review-cycles/{$id}/launch")->assertForbidden()->json('error.code'))->toBe('forbidden');
    $launched = des($this->hr, 'POST', "/review-cycles/{$id}/launch");
    $this->assertMatchesOpenApi($launched, 'post', '/review-cycles/{id}/launch', 200);
    expect($launched->json('data.status'))->toBe('in_progress')->and($launched->json('data.cutoff_date'))->toBe('2026-11-30');
    $juan = collect(des($this->hr, 'GET', "/review-cycles/{$id}/participants")->json('data'))->firstWhere('employee_code', 'JUAN');
    expect($juan)->toMatchArray(['manager_employment_id' => $this->o['marta'], 'org_unit_name' => 'Ventas', 'job_profile_name' => 'Analista comercial', 'status' => 'in_progress']);
    $rels = TenancyScope::runAs(DES_TENANT, fn () => DB::table('reviews')->where('performance_cycle_participant_id', $juan['id'])->orderBy('relationship')->pluck('relationship')->all());
    expect($rels)->toBe(['direct_report', 'direct_report', 'manager', 'other', 'self']);
    $this->assertMatchesOpenApi(des($this->hr, 'PATCH', "/review-cycles/{$id}", ['name' => 'X']), 'patch', '/review-cycles/{id}', 409);
    $show = des($this->marta, 'GET', "/review-cycles/{$id}");
    $this->assertMatchesOpenApi($show, 'get', '/review-cycles/{id}', 200);
    $this->assertMatchesOpenApi(des($this->hr, 'GET', '/review-cycles'), 'get', '/review-cycles', 200);
    expect(TenancyScope::runAs(DES_TENANT, fn () => OutboxEvent::query()->where('event_type', DomainEventTypes::REVIEW_CYCLE_LAUNCHED)->count()))->toBe(1);

    // Aislamiento y módulo apagado.
    $this->assertMatchesOpenApi(des($this->other, 'GET', "/review-cycles/{$id}"), 'get', '/review-cycles/{id}', 404);
    des($this->other, 'GET', "/review-cycle-participants/{$juan['id']}")->assertNotFound();
    IdentityFixtures::disableModule(DES_TENANT, 'performance');
    expect(des($this->hr, 'GET', '/review-cycles')->assertForbidden()->json('error.code'))->toBe('module_not_enabled');
});

test('DES-3 · DES-4 · la red se arma con el jefe vigente, el jefe anterior y los pares validados, y cada evaluador responde con guardado parcial', function (): void {
    [, $template] = desForm($this);
    [$cycle, $participant] = desLaunched($this, $template);
    $reviews = desReviews($participant);
    expect(array_keys($reviews))->toEqualCanonicalizing(['JUAN', 'MARTA', 'NORA', 'PEDRO', 'LUCIA']);
    // RN-DES-10 · Marta es jefa desde octubre: Nora (jefa anterior) queda propuesta como «otro».
    $nora = TenancyScope::runAs(DES_TENANT, fn () => DB::table('reviews')->where('id', $reviews['NORA'])->first());
    expect($nora)->relationship->toBe('other')->nomination_status->toBe('proposed');

    // Red: dos subordinados por debajo del mínimo de anonimato (3); el evaluado no ve quiénes son.
    $net = des($this->juan, 'GET', "/review-cycle-participants/{$participant}/reviewers");
    $this->assertMatchesOpenApi($net, 'get', '/review-cycle-participants/{id}/reviewers', 200);
    expect(collect($net->json('data.warnings'))->pluck('code')->all())->toContain('below_anonymity_minimum');
    expect(collect($net->json('data.reviewers'))->where('relationship', 'direct_report')->pluck('reviewer_name')->filter()->all())->toBe([]);
    des($this->rosa, 'GET', "/review-cycle-participants/{$participant}/reviewers")->assertNotFound();

    // Juan propone a Rosa como par (360°); Pedro no puede tocar la red de Juan; Marta valida a Rosa y RRHH a Nora.
    $proposed = des($this->juan, 'POST', "/review-cycle-participants/{$participant}/reviewers", ['employment_id' => $this->o['rosa'], 'relationship' => 'peer']);
    $this->assertMatchesOpenApi($proposed, 'post', '/review-cycle-participants/{id}/reviewers', 201);
    $rosa = collect($proposed->json('data.reviewers'))->firstWhere('reviewer_employment_id', $this->o['rosa']);
    expect($rosa['nomination_status'])->toBe('proposed');
    $this->assertMatchesOpenApi(des($this->juan, 'POST', "/review-cycle-participants/{$participant}/reviewers", ['employment_id' => $this->o['rosa'], 'relationship' => 'peer']),
        'post', '/review-cycle-participants/{id}/reviewers', 409);
    des($this->juan, 'POST', "/review-cycle-participants/{$participant}/reviewers", ['employment_id' => $this->o['juan'], 'relationship' => 'peer'])->assertStatus(422);
    des($this->pedro, 'POST', "/review-cycle-participants/{$participant}/reviewers", ['employment_id' => $this->o['leo'], 'relationship' => 'peer'])->assertNotFound();
    $inbox = des($this->marta, 'GET', '/inbox');
    expect(collect($inbox->json('data.items'))->pluck('type')->all())->toContain('peer_nomination');
    $this->assertMatchesOpenApi(des($this->marta, 'POST', "/reviews/{$rosa['id']}/reject-nomination"), 'post', '/reviews/{id}/reject-nomination', 422);
    $approved = des($this->marta, 'POST', "/reviews/{$rosa['id']}/approve-nomination");
    $this->assertMatchesOpenApi($approved, 'post', '/reviews/{id}/approve-nomination', 200);
    $this->assertMatchesOpenApi(des($this->marta, 'POST', "/reviews/{$rosa['id']}/approve-nomination"), 'post', '/reviews/{id}/approve-nomination', 409);
    des($this->hr, 'POST', "/reviews/{$reviews['NORA']}/approve-nomination")->assertOk();

    // Bandeja del evaluador y su formulario: competencias del perfil de Juan y solo las preguntas que le aplican.
    expect(collect(des($this->pedro, 'GET', '/inbox')->json('data.items'))->where('kind', 'performance_review')->count())->toBe(1);
    $mine = des($this->pedro, 'GET', '/me/reviews');
    $this->assertMatchesOpenApi($mine, 'get', '/me/reviews', 200);
    expect($mine->json('data.reviews.0'))->toMatchArray(['id' => $reviews['PEDRO'], 'relationship' => 'direct_report', 'status' => 'pending', 'person_name' => 'Juan Prueba']);
    $open = des($this->pedro, 'GET', "/reviews/{$reviews['PEDRO']}");
    $this->assertMatchesOpenApi($open, 'get', '/reviews/{id}', 200);
    $form = $open->json('data.form');
    expect(collect($form['sections'][0]['competencies'])->pluck('name')->all())->toBe(['Orientación al cliente', 'Trabajo en equipo'])
        ->and(collect($form['sections'][1]['questions'])->pluck('text')->all())->toBe(['¿Cumplió sus metas del año?']);
    // Nadie más lee sus respuestas: ni el evaluado ni otra organización.
    des($this->juan, 'GET', "/reviews/{$reviews['PEDRO']}")->assertNotFound();
    $this->assertMatchesOpenApi(des($this->other, 'GET', "/reviews/{$reviews['PEDRO']}"), 'get', '/reviews/{id}', 404);

    // Guardado parcial: empieza la evaluación; enviar incompleta no se puede; fuera de escala, 422.
    $partial = des($this->pedro, 'PATCH', "/reviews/{$reviews['PEDRO']}", ['answers' => [['section_id' => $form['sections'][0]['id'], 'competency_id' => $this->o['client'], 'rating' => 4]]]);
    $this->assertMatchesOpenApi($partial, 'patch', '/reviews/{id}', 200);
    expect($partial->json('data.status'))->toBe('in_progress')->and($partial->json('data.answers'))->toHaveCount(1);
    $this->assertMatchesOpenApi(des($this->pedro, 'PATCH', "/reviews/{$reviews['PEDRO']}", ['answers' => [['question_id' => $form['sections'][1]['questions'][0]['id'], 'rating' => 9]]]), 'patch', '/reviews/{id}', 422);
    $incomplete = des($this->pedro, 'POST', "/reviews/{$reviews['PEDRO']}/submit");
    $this->assertMatchesOpenApi($incomplete, 'post', '/reviews/{id}/submit', 422);
    $submitted = des($this->pedro, 'POST', "/reviews/{$reviews['PEDRO']}/submit", ['answers' => desAnswers($form, 4)]);
    $this->assertMatchesOpenApi($submitted, 'post', '/reviews/{id}/submit', 200);
    expect($submitted->json('data'))->toMatchArray(['status' => 'submitted', 'overall_score' => '4.000']);
    // RN-DES-03 · Enviada no se edita; RRHH la reabre con motivo.
    $this->assertMatchesOpenApi(des($this->pedro, 'PATCH', "/reviews/{$reviews['PEDRO']}", ['answers' => []]), 'patch', '/reviews/{id}', 409);
    expect(des($this->pedro, 'POST', "/reviews/{$reviews['PEDRO']}/reopen", ['reason' => 'x'])->assertForbidden()->json('error.code'))->toBe('forbidden');
    $this->assertMatchesOpenApi(des($this->hr, 'POST', "/reviews/{$reviews['PEDRO']}/reopen"), 'post', '/reviews/{id}/reopen', 422);
    $reopened = des($this->hr, 'POST', "/reviews/{$reviews['PEDRO']}/reopen", ['reason' => 'Corregir la competencia de cliente']);
    $this->assertMatchesOpenApi($reopened, 'post', '/reviews/{id}/reopen', 200);
    expect($reopened->json('data'))->toMatchArray(['status' => 'in_progress', 'reopen_reason' => 'Corregir la competencia de cliente']);
    $this->assertMatchesOpenApi(des($this->hr, 'POST', "/reviews/{$reviews['PEDRO']}/reopen", ['reason' => 'otra vez']), 'post', '/reviews/{id}/reopen', 409);
    des($this->pedro, 'POST', "/reviews/{$reviews['PEDRO']}/submit")->assertOk();
    $this->assertMatchesOpenApi(des($this->juan, 'POST', "/reviews/{$reviews['JUAN']}/start"), 'post', '/reviews/{id}/start', 200);

    // Avance por unidad y listado de RRHH (sin respuestas).
    $progress = des($this->hr, 'GET', "/review-cycles/{$cycle}/progress");
    $this->assertMatchesOpenApi($progress, 'get', '/review-cycles/{id}/progress', 200);
    expect($progress->json('data.by_org_unit.0'))->toMatchArray(['org_unit_name' => 'Ventas', 'participants' => 1, 'reviews' => 6, 'submitted' => 1]);
    $hrList = des($this->hr, 'GET', "/reviews?cycle_id={$cycle}");
    $this->assertMatchesOpenApi($hrList, 'get', '/reviews', 200);
    expect($hrList->json('data'))->toHaveCount(6)->and($hrList->json('data.0'))->not->toHaveKey('answers');
    $this->assertMatchesOpenApi(des($this->hr, 'POST', "/review-cycles/{$cycle}/remind"), 'post', '/review-cycles/{id}/remind', 200);
    $this->assertMatchesOpenApi(des($this->hr, 'POST', "/reviews/{$reviews['LUCIA']}/cancel"), 'post', '/reviews/{id}/cancel', 422);
    $this->assertMatchesOpenApi(des($this->hr, 'GET', "/review-cycle-participants/{$participant}"), 'get', '/review-cycle-participants/{id}', 200);
});

test('DES-5 · DES-6 · calibración justificada antes de publicar; resultados agregados con anonimato, devolución, acuse, informe y ficha', function (): void {
    [, $template] = desForm($this);
    [$cycle, $participant] = desLaunched($this, $template);
    $reviews = desReviews($participant);
    $rosaReview = des($this->juan, 'POST', "/review-cycle-participants/{$participant}/reviewers", ['employment_id' => $this->o['rosa'], 'relationship' => 'peer']);
    $rosaId = collect($rosaReview->json('data.reviewers'))->firstWhere('reviewer_employment_id', $this->o['rosa'])['id'];
    des($this->marta, 'POST', "/reviews/{$rosaId}/approve-nomination")->assertOk();
    des($this->hr, 'POST', "/reviews/{$reviews['NORA']}/approve-nomination")->assertOk();
    // Todos responden menos Lucía: auto 3, jefe 4, Pedro 2, Rosa 5, Nora 3.
    foreach ([[$this->juan, $reviews['JUAN'], 3.0], [$this->marta, $reviews['MARTA'], 4.0], [$this->pedro, $reviews['PEDRO'], 2.0], [$this->rosa, $rosaId, 5.0], [$this->nora, $reviews['NORA'], 3.0]] as [$u, $rid, $rating]) {
        $form = des($u, 'GET', "/reviews/{$rid}")->json('data.form');
        des($u, 'POST', "/reviews/{$rid}/submit", ['answers' => desAnswers($form, $rating)])->assertOk();
    }

    // RN-DES-08 · Con pendientes, a calibración solo vencidos la fecha límite y los días de gracia (15 + 7).
    $early = des($this->hr, 'POST', "/review-cycles/{$cycle}/start-calibration");
    $this->assertMatchesOpenApi($early, 'post', '/review-cycles/{id}/start-calibration', 409);
    expect($early->json('error.code'))->toBe('evaluation_in_progress');
    $this->travelTo(CarbonImmutable::parse('2026-12-23 09:00:00'));
    $calibration = des($this->hr, 'POST', "/review-cycles/{$cycle}/start-calibration");
    $this->assertMatchesOpenApi($calibration, 'post', '/review-cycles/{id}/start-calibration', 200);
    expect($calibration->json('data.status'))->toBe('calibration');
    expect(TenancyScope::runAs(DES_TENANT, fn () => DB::table('reviews')->where('id', $reviews['LUCIA'])->value('status')))->toBe('cancelled');
    // RN-DES-04 · Pesos de la campaña: auto 20, jefe 50, par 10, subordinado 10, otro 10 → 3.6.
    $p = TenancyScope::runAs(DES_TENANT, fn () => DB::table('performance_cycle_participants')->where('id', $participant)->first());
    expect((string) $p->final_score)->toBe('3.600')->and($p->final_rating_label)->toBe('Cumple');
    expect(des($this->juan, 'POST', "/reviews/{$reviews['JUAN']}/reopen", ['reason' => 'x'])->assertForbidden()->json('error.code'))->toBe('forbidden');
    $this->assertMatchesOpenApi(des($this->hr, 'POST', "/reviews/{$reviews['JUAN']}/reopen", ['reason' => 'Tarde']), 'post', '/reviews/{id}/reopen', 409);

    // RN-DES-06 · El evaluado no ve resultados sin publicar; publicar exige la calibración registrada.
    $hidden = des($this->juan, 'GET', "/review-cycle-participants/{$participant}/results");
    $this->assertMatchesOpenApi($hidden, 'get', '/review-cycle-participants/{id}/results', 409);
    $this->assertMatchesOpenApi(des($this->hr, 'POST', "/review-cycles/{$cycle}/publish"), 'post', '/review-cycles/{id}/publish', 422);

    // DES-5 · Sesión de Comercial (con Ventas), ajuste con motivo y distribución por unidad y por jefe.
    $session = des($this->hr, 'POST', "/review-cycles/{$cycle}/calibration-sessions", ['name' => 'Comité comercial', 'org_unit_id' => $this->o['com']]);
    $this->assertMatchesOpenApi($session, 'post', '/review-cycles/{id}/calibration-sessions', 201);
    $sid = $session->json('data.id');
    expect($session->json('data.participants'))->toHaveCount(1)->and($session->json('data.distribution'))->toBe([['label' => 'Cumple', 'count' => 1]]);
    expect(des($this->marta, 'POST', "/review-cycles/{$cycle}/calibration-sessions", ['name' => 'X'])->assertForbidden()->json('error.code'))->toBe('forbidden');
    $noReason = des($this->hr, 'POST', "/calibration-sessions/{$sid}/adjustments", ['participant_id' => $participant, 'new_score' => 4.2]);
    $this->assertMatchesOpenApi($noReason, 'post', '/calibration-sessions/{id}/adjustments', 422);
    des($this->hr, 'POST', "/calibration-sessions/{$sid}/adjustments", ['participant_id' => $participant, 'new_score' => 7, 'justification' => 'x'])->assertStatus(422);
    $adjusted = des($this->hr, 'POST', "/calibration-sessions/{$sid}/adjustments", ['participant_id' => $participant, 'new_score' => 4.2, 'justification' => 'Lideró la apertura del canal mayorista']);
    $this->assertMatchesOpenApi($adjusted, 'post', '/calibration-sessions/{id}/adjustments', 201);
    expect($adjusted->json('data.adjustments.0'))->toMatchArray(['previous_score' => '3.600', 'new_score' => '4.200', 'justification' => 'Lideró la apertura del canal mayorista'])
        ->and($adjusted->json('data.participants.0'))->toMatchArray(['final_score' => '3.600', 'calibrated_score' => '4.200', 'calibrated_rating_label' => 'Supera']);
    $this->assertMatchesOpenApi(des($this->hr, 'GET', "/review-cycles/{$cycle}/calibration-sessions"), 'get', '/review-cycles/{id}/calibration-sessions', 200);
    $this->assertMatchesOpenApi(des($this->hr, 'GET', "/calibration-sessions/{$sid}"), 'get', '/calibration-sessions/{id}', 200);
    $byManager = des($this->hr, 'GET', "/review-cycles/{$cycle}/distribution?group_by=manager");
    $this->assertMatchesOpenApi($byManager, 'get', '/review-cycles/{id}/distribution', 200);
    expect($byManager->json('data.groups.0'))->toMatchArray(['name' => 'Marta Prueba', 'participants' => 1, 'distribution' => [['label' => 'Supera', 'count' => 1]]]);
    expect(des($this->hr, 'GET', "/review-cycles/{$cycle}/distribution")->json('data.groups.0.name'))->toBe('Ventas');
    $closed = des($this->hr, 'POST', "/calibration-sessions/{$sid}/close");
    $this->assertMatchesOpenApi($closed, 'post', '/calibration-sessions/{id}/close', 200);
    $this->assertMatchesOpenApi(des($this->hr, 'POST', "/calibration-sessions/{$sid}/close"), 'post', '/calibration-sessions/{id}/close', 409);
    des($this->hr, 'POST', "/calibration-sessions/{$sid}/adjustments", ['participant_id' => $participant, 'new_score' => 4, 'justification' => 'x'])->assertStatus(409);
    expect(TenancyScope::runAs(DES_TENANT, fn () => DB::table('calibration_adjustments')->count()))->toBe(1);

    // DES-6 · Publicar: informe PDF en el legajo, evaluaciones publicadas y aviso.
    $published = des($this->hr, 'POST', "/review-cycles/{$cycle}/publish");
    $this->assertMatchesOpenApi($published, 'post', '/review-cycles/{id}/publish', 200);
    expect($published->json('data.status'))->toBe('results_published');
    $doc = TenancyScope::runAs(DES_TENANT, fn () => DB::table('documents')->where('subject_type', 'performance_cycle_participant')->where('subject_id', $participant)->first());
    expect($doc)->not->toBeNull()->and($doc->employment_id)->toBe($this->o['juan'])->and((bool) $doc->visible_to_employee)->toBeTrue();

    // Resultado propio: pares y subordinados (1 + 1) se juntan con «otros» (Nora) al llegar al mínimo de 3.
    $mine = des($this->juan, 'GET', "/review-cycle-participants/{$participant}/results");
    $this->assertMatchesOpenApi($mine, 'get', '/review-cycle-participants/{id}/results', 200);
    expect($mine->json('data'))->toMatchArray(['score' => '4.200', 'rating_label' => 'Supera', 'final_score' => '3.600'])
        ->and(collect($mine->json('data.by_relationship'))->pluck('responses', 'relationship')->all())->toBe(['self' => 1, 'manager' => 1, 'other' => 3])
        ->and($mine->json('data.hidden_relationships'))->toEqualCanonicalizing(['peer', 'direct_report'])
        ->and(collect($mine->json('data.by_competency'))->pluck('name')->sort()->values()->all())->toBe(['Orientación al cliente', 'Trabajo en equipo'])
        ->and(collect($mine->json('data.comments'))->pluck('relationship')->all())->not->toContain('peer')
        ->and($mine->json('data.explanation'))->not->toBe('');
    // Resultado ajeno: RRHH sí (queda en el registro de accesos); una colega no.
    $before = TenancyScope::runAs(DES_TENANT, fn () => DB::table('data_access_logs')->where('entity_type', 'ReviewCycleParticipant')->count());
    des($this->hr, 'GET', "/review-cycle-participants/{$participant}/results")->assertOk();
    expect(TenancyScope::runAs(DES_TENANT, fn () => DB::table('data_access_logs')->where('entity_type', 'ReviewCycleParticipant')->count()))->toBe($before + 1);
    des($this->rosa, 'GET', "/review-cycle-participants/{$participant}/results")->assertNotFound();
    $this->assertMatchesOpenApi(des($this->other, 'GET', "/review-cycle-participants/{$participant}/results"), 'get', '/review-cycle-participants/{id}/results', 404);
    // El jefe sin el permiso de resultados no los ve en el listado; RRHH sí.
    expect(des($this->hr, 'GET', "/review-cycles/{$cycle}/participants")->json('data.0.calibrated_score'))->toBe('4.200');

    // Devolución y acuse.
    $meeting = des($this->marta, 'POST', "/review-cycle-participants/{$participant}/feedback-meeting", ['held_at' => '2026-12-23T09:00:00-05:00', 'notes' => 'Plan de desarrollo en negociación']);
    $this->assertMatchesOpenApi($meeting, 'post', '/review-cycle-participants/{id}/feedback-meeting', 200);
    des($this->rosa, 'POST', "/review-cycle-participants/{$participant}/feedback-meeting", ['held_at' => '2026-12-23T09:00:00-05:00'])->assertForbidden();
    $ack = des($this->juan, 'POST', "/review-cycle-participants/{$participant}/acknowledge", ['comment' => 'Conforme con la devolución']);
    $this->assertMatchesOpenApi($ack, 'post', '/review-cycle-participants/{id}/acknowledge', 200);
    expect($ack->json('data.acknowledgement_comment'))->toBe('Conforme con la devolución');
    $this->assertMatchesOpenApi(des($this->juan, 'POST', "/review-cycle-participants/{$participant}/acknowledge"), 'post', '/review-cycle-participants/{id}/acknowledge', 409);
    expect(TenancyScope::runAs(DES_TENANT, fn () => DB::table('reviews')->where('performance_cycle_participant_id', $participant)->where('status', 'acknowledged')->count()))->toBe(5);

    // Pestaña de desempeño de la ficha.
    $tab = des($this->juan, 'GET', "/employments/{$this->o['juan']}/performance-results");
    $this->assertMatchesOpenApi($tab, 'get', '/employments/{employment_id}/performance-results', 200);
    expect($tab->json('data.0'))->toMatchArray(['cycle_name' => 'Evaluación 2026', 'score' => '4.200', 'rating_label' => 'Supera', 'calibrated' => true]);
    des($this->rosa, 'GET', "/employments/{$this->o['juan']}/performance-results")->assertNotFound();
    $this->assertMatchesOpenApi(des($this->other, 'GET', "/employments/{$this->o['juan']}/performance-results"), 'get', '/employments/{employment_id}/performance-results', 404);

    $close = des($this->hr, 'POST', "/review-cycles/{$cycle}/close");
    $this->assertMatchesOpenApi($close, 'post', '/review-cycles/{id}/close', 200);
    expect($close->json('data.status'))->toBe('closed')->and($close->json('data.counts.acknowledged'))->toBe(1);
});

test('RN-DES-07 · si el evaluado cesa, se excluye y sus evaluaciones se cancelan; las que él debía responder también', function (): void {
    [, $template] = desForm($this);
    [, $participant] = desLaunched($this, $template, 'd270');
    $reviews = desReviews($participant);
    TenancyScope::runAs(DES_TENANT, function (): void {
        app(OutboxService::class)->record(DomainEventTypes::EMPLOYEE_TERMINATED, 'employment', $this->o['pedro'],
            ['employee_id' => $this->o['pedro'], 'employment_id' => $this->o['pedro'], 'termination_date' => '2026-12-01', 'reason' => 'renuncia']);
    });
    $handler = app(ReviewsOnTermination::class);
    TenancyScope::runAs(DES_TENANT, function () use ($handler): void {
        foreach (OutboxEvent::query()->where('event_type', DomainEventTypes::EMPLOYEE_TERMINATED)->get() as $e) {
            $handler->handle($e);
            $handler->handle($e);
        }
    });
    expect(TenancyScope::runAs(DES_TENANT, fn () => DB::table('reviews')->where('id', $reviews['PEDRO'])->value('status')))->toBe('cancelled')
        ->and(TenancyScope::runAs(DES_TENANT, fn () => DB::table('reviews')->where('id', $reviews['LUCIA'])->value('status')))->toBe('pending');
});

test('RN-DES-02 · RN-DES-04 · el cálculo pondera secciones y evaluadores y agrupa a los anónimos por debajo del mínimo', function (): void {
    $calc = new ResultCalculator;
    $sections = [['id' => 's1', 'kind' => 'competencies', 'weight' => '60'], ['id' => 's2', 'kind' => 'questions', 'weight' => '40'], ['id' => 's3', 'kind' => 'summary', 'weight' => null]];
    $review = fn (string $rel, float $a, float $b): array => ['relationship' => $rel, 'answers' => [
        ['section_id' => 's1', 'competency_id' => 'c1', 'rating' => $a], ['section_id' => 's2', 'competency_id' => null, 'rating' => $b], ['section_id' => 's3', 'competency_id' => null, 'rating' => null]]];
    $levels = [['value' => '1', 'label' => 'Bajo'], ['value' => '3', 'label' => 'Medio'], ['value' => '5', 'label' => 'Alto']];
    // Jefe: 0.6·5 + 0.4·3 = 4.2; auto: 3; un par: 1 (debajo del mínimo 2, sin otros: se omite del desglose).
    $r = $calc->calculate($sections, [$review('manager', 5, 3), $review('self', 3, 3), $review('peer', 1, 1)], ['manager' => '50', 'self' => '25', 'peer' => '25'], 2, $levels);
    expect($r['score'])->toBe('3.100')->and($r['label'])->toBe('Medio')
        ->and(array_column($r['by_relationship'], 'relationship'))->toBe(['self', 'manager'])->and($r['hidden'])->toBe(['peer'])
        ->and($r['by_competency'][0]['by_relationship'])->toBe(['manager' => '5.000', 'self' => '3.000']);
    // Con dos pares llegan al mínimo y se muestran; sin pesos, cada tipo pesa igual.
    $r2 = $calc->calculate($sections, [$review('peer', 4, 4), $review('peer', 2, 2), $review('manager', 4, 4)], [], 2, $levels);
    expect($r2['score'])->toBe('3.500')->and(array_column($r2['by_relationship'], 'responses', 'relationship'))->toBe(['manager' => 1, 'peer' => 2]);
});
