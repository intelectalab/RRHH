<?php

/**
 * CAR-1 a CAR-7 · Desarrollo, carrera, sucesión, 9-box y revisión de talento.
 *
 * «Hoy» es el jueves 10 de diciembre de 2026. Marta (jefa) y Juan (Operario, su reporte) trabajan en Operaciones.
 * El puesto Operario pide «Trabajo seguro» en nivel 3 y «Trabajo en equipo» en nivel 2; Juan tiene registrado 1 en
 * seguridad y nada en trabajo en equipo.
 */

use App\Modules\Careers\Infrastructure\Subscribers\SuccessionReviewOnChanges;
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

const CAR_TENANT = 'aaaaaaaa-ca12-4000-8000-00000000000a';
const CAR_OTHER = 'bbbbbbbb-ca12-4000-8000-00000000000b';

beforeEach(function (): void {
    if (DB::getDriverName() !== 'pgsql') {
        test()->markTestSkipped('Requiere PostgreSQL.');
    }
    $this->travelTo(CarbonImmutable::parse('2026-12-10 10:00:00'));
    Storage::fake('s3');
    TenancyScope::clear();
    F::tenant(CAR_TENANT, 'car-org');
    F::tenant(CAR_OTHER, 'car-otra');
    $this->org = F::organization(CAR_TENANT);
    $this->hr = F::user(CAR_TENANT, 'rrhh');
    $this->boss = F::user(CAR_TENANT, 'manager', $this->org['bossPerson']);
    $this->employee = F::user(CAR_TENANT, 'empleado', $this->org['person']);
    $this->emp = $this->org['employment'];
    $this->bossEmp = $this->org['bossEmployment'];

    TenancyScope::runAs(CAR_TENANT, function (): void {
        $this->unit = (string) DB::table('org_units')->where('code', 'OPE')->value('id');
        $this->profile = (string) DB::table('job_profiles')->where('code', 'OPE')->value('id');
        $this->leader = (string) DB::table('job_profiles')->insertGetId(['tenant_id' => CAR_TENANT, 'code' => 'SUP', 'name' => 'Supervisor de planta']);
        $this->quality = (string) DB::table('job_profiles')->insertGetId(['tenant_id' => CAR_TENANT, 'code' => 'CAL', 'name' => 'Analista de calidad']);
        $comp = function (string $code, string $name): string {
            $id = (string) DB::table('competencies')->insertGetId(['tenant_id' => CAR_TENANT, 'code' => $code, 'name' => $name]);
            foreach ([1, 2, 3] as $l) {
                DB::table('competency_levels')->insert(['tenant_id' => CAR_TENANT, 'competency_id' => $id, 'level' => $l, 'name' => "Nivel {$l}"]);
            }

            return $id;
        };
        $this->safety = $comp('SEG', 'Trabajo seguro');
        $this->teamwork = $comp('TEQ', 'Trabajo en equipo');
        $this->leadership = $comp('LID', 'Liderazgo');
        DB::table('job_profile_competencies')->insert([
            ['tenant_id' => CAR_TENANT, 'job_profile_id' => $this->profile, 'competency_id' => $this->safety, 'required_level' => 3],
            ['tenant_id' => CAR_TENANT, 'job_profile_id' => $this->profile, 'competency_id' => $this->teamwork, 'required_level' => 2],
            ['tenant_id' => CAR_TENANT, 'job_profile_id' => $this->leader, 'competency_id' => $this->safety, 'required_level' => 3],
            ['tenant_id' => CAR_TENANT, 'job_profile_id' => $this->leader, 'competency_id' => $this->leadership, 'required_level' => 3],
        ]);
        DB::table('employment_competency_levels')->insert(['tenant_id' => CAR_TENANT, 'employment_id' => $this->emp, 'competency_id' => $this->safety,
            'level' => 1, 'assessed_on' => '2026-11-30', 'source' => 'manager', 'scale_max' => 3]);
    });
});

afterEach(function (): void {
    TenancyScope::clear();
});

/**
 * @param  array<string, mixed>  $body
 */
function car($user, string $method, string $path, array $body = []): TestResponse
{
    return F::call($user, (string) $user->tenant_id, $method, $path, $body);
}

/** Posición del jefe (titular Marta) en la unidad. */
function carPosition(object $t): string
{
    return TenancyScope::runAs(CAR_TENANT, function () use ($t): string {
        $id = (string) DB::table('positions')->insertGetId(['tenant_id' => CAR_TENANT, 'code' => 'P-SUP-01', 'title' => 'Supervisor de planta',
            'job_profile_id' => $t->leader, 'org_unit_id' => $t->unit, 'legal_entity_id' => $t->org['entity'], 'status' => 'filled', 'valid_from' => '2024-01-01']);
        DB::table('employment_assignments')->where('employment_id', $t->bossEmp)->update(['position_id' => $id]);

        return $id;
    });
}

/** Resultado publicado de Juan (3,8 en una escala de 1 a 5) en la campaña 2026. */
function carPublishedReview(object $t, string $score = '3.800'): string
{
    return TenancyScope::runAs(CAR_TENANT, function () use ($t, $score): string {
        $scale = (string) DB::table('rating_scales')->insertGetId(['tenant_id' => CAR_TENANT, 'name' => '1 a 5', 'min_value' => 1, 'max_value' => 5]);
        $template = (string) DB::table('review_templates')->insertGetId(['tenant_id' => CAR_TENANT, 'name' => 'Anual', 'rating_scale_id' => $scale, 'status' => 'published']);
        $cycle = (string) DB::table('performance_cycles')->insertGetId(['tenant_id' => CAR_TENANT, 'name' => 'Desempeño 2026', 'review_template_id' => $template,
            'kind' => 'd180', 'period_start' => '2026-01-01', 'period_end' => '2026-11-30', 'status' => 'results_published']);
        DB::table('performance_cycle_participants')->insert(['tenant_id' => CAR_TENANT, 'performance_cycle_id' => $cycle, 'employment_id' => $t->emp,
            'status' => 'completed', 'final_score' => $score, 'results_published_at' => '2026-12-05 10:00:00']);

        return $cycle;
    });
}

test('CAR-1 · el plan parte de las brechas, el colaborador da su conformidad, el jefe lo activa y el avance se ve en la ficha', function (): void {
    // Brechas frente al puesto actual: seguridad por debajo (1 de 3) y trabajo en equipo «sin evaluar» (no cero).
    $gaps = car($this->boss, 'GET', "/employments/{$this->emp}/development-gaps");
    $this->assertMatchesOpenApi($gaps, 'get', '/employments/{employment_id}/development-gaps', 200);
    $byName = collect($gaps->json('data'))->keyBy('competency_name');
    expect($byName['Trabajo seguro']['status'])->toBe('below')->and($byName['Trabajo seguro']['gap'])->toBe('2.00')
        ->and($byName['Trabajo en equipo']['status'])->toBe('not_assessed')->and($byName['Trabajo en equipo']['current_level'])->toBeNull();

    $created = car($this->boss, 'POST', '/development-plans', ['employment_id' => $this->emp, 'title' => 'Plan 2027', 'origin' => 'review',
        'starts_on' => '2027-01-01', 'due_on' => '2027-06-30', 'gap_competency_ids' => [$this->safety]]);
    $this->assertMatchesOpenApi($created, 'post', '/development-plans', 201);
    $plan = (string) $created->json('data.id');
    expect($created->json('data.status'))->toBe('draft')
        ->and($created->json('data.actions.0'))->toMatchArray(['source' => 'gap', 'competency_name' => 'Trabajo seguro', 'current_level' => 1, 'target_level' => 3]);

    // Acción propia: curso (RN-CAR-04 · crea la inscripción) y mentoría con Marta como mentora.
    $course = (string) TenancyScope::runAs(CAR_TENANT, fn () => DB::table('courses')->insertGetId(['tenant_id' => CAR_TENANT, 'code' => 'SEG-101', 'title' => 'Seguridad en planta']));
    $withCourse = car($this->boss, 'POST', "/development-plans/{$plan}/actions", ['action_kind' => 'course', 'description' => 'Curso de seguridad en planta',
        'course_id' => $course, 'competency_id' => $this->safety, 'due_on' => '2027-03-31']);
    $this->assertMatchesOpenApi($withCourse, 'post', '/development-plans/{id}/actions', 201);
    $courseAction = collect($withCourse->json('data.actions'))->firstWhere('action_kind', 'course');
    expect($courseAction['enrollment_id'])->not->toBeNull()
        ->and(TenancyScope::runAs(CAR_TENANT, fn () => DB::table('enrollments')->where('id', $courseAction['enrollment_id'])->value('source')))->toBe('development_plan');
    car($this->boss, 'POST', "/development-plans/{$plan}/actions", ['action_kind' => 'mentoring', 'description' => 'Mentoría semanal', 'mentor_employment_id' => $this->bossEmp])->assertCreated();

    // Sin la conformidad del colaborador no se activa (409); completar un borrador es transición inválida.
    $early = car($this->boss, 'POST', "/development-plans/{$plan}/activate");
    $this->assertMatchesOpenApi($early, 'post', '/development-plans/{id}/activate', 409);
    expect($early->json('error.code'))->toBe('employee_agreement_required');
    $invalid = car($this->boss, 'POST', "/development-plans/{$plan}/complete");
    $this->assertMatchesOpenApi($invalid, 'post', '/development-plans/{id}/complete', 409);
    expect($invalid->json('error.code'))->toBe('invalid_transition');

    // El colaborador lo ve en «Mis planes» y da su conformidad; no puede crear ni activar planes.
    $mine = car($this->employee, 'GET', '/me/development-plans');
    $this->assertMatchesOpenApi($mine, 'get', '/me/development-plans', 200);
    expect($mine->json('data.0.allowed_actions'))->toBe(['agree']);
    $agree = car($this->employee, 'POST', "/me/development-plans/{$plan}/agree", ['comment' => 'De acuerdo']);
    $this->assertMatchesOpenApi($agree, 'post', '/me/development-plans/{id}/agree', 200);
    expect(car($this->employee, 'POST', '/development-plans', ['employment_id' => $this->emp, 'title' => 'X'])->status())->toBe(403)
        ->and(car($this->employee, 'POST', "/development-plans/{$plan}/activate")->status())->toBe(403);

    $active = car($this->boss, 'POST', "/development-plans/{$plan}/activate");
    $this->assertMatchesOpenApi($active, 'post', '/development-plans/{id}/activate', 200);
    expect($active->json('data.status'))->toBe('active');

    // Avance: el jefe en la acción de brecha y el colaborador en la mentoría; el plan promedia sus acciones.
    $gapAction = (string) collect($active->json('data.actions'))->firstWhere('source', 'gap')['id'];
    $mentoring = (string) collect($active->json('data.actions'))->firstWhere('action_kind', 'mentoring')['id'];
    $p = car($this->boss, 'POST', "/development-plans/{$plan}/actions/{$gapAction}/progress", ['progress_pct' => 100, 'follow_up_notes' => 'Cumplido']);
    $this->assertMatchesOpenApi($p, 'post', '/development-plans/{id}/actions/{action_id}/progress', 200);
    $mineProgress = car($this->employee, 'POST', "/me/development-plan-actions/{$mentoring}/progress", ['progress_pct' => 50]);
    $this->assertMatchesOpenApi($mineProgress, 'post', '/me/development-plan-actions/{id}/progress', 200);
    expect($mineProgress->json('data.progress_pct'))->toBe(50);
    car($this->employee, 'POST', "/me/development-plan-actions/{$mentoring}/progress", ['progress_pct' => 150])->assertStatus(422);

    // La ficha muestra el plan con su avance.
    $tab = car($this->hr, 'GET', "/development-plans?filter[employment_id]={$this->emp}");
    $this->assertMatchesOpenApi($tab, 'get', '/development-plans', 200);
    expect($tab->json('data.0.progress_pct'))->toBe(50);

    $done = car($this->boss, 'POST', "/development-plans/{$plan}/complete", ['closing_notes' => 'Nivel 3 alcanzado']);
    expect($done->json('data.status'))->toBe('completed');
    expect(TenancyScope::runAs(CAR_TENANT, fn () => OutboxEvent::query()->where('event_type', DomainEventTypes::DEVELOPMENT_PLAN_COMPLETED)->count()))->toBe(1);

    // Validación, aislamiento y módulo apagado.
    $bad = car($this->boss, 'POST', '/development-plans', ['employment_id' => $this->emp, 'title' => '']);
    $this->assertMatchesOpenApi($bad, 'post', '/development-plans', 422);
    expect(car(F::user(CAR_OTHER, 'admin_empresa'), 'GET', "/development-plans/{$plan}")->status())->toBe(404);
    IdentityFixtures::disableModule(CAR_TENANT, 'careers');
    expect(car($this->hr, 'GET', '/development-plans')->json('error.code'))->toBe('module_not_enabled');
});

test('CAR-2 · CAR-3 · una ruta enlaza puestos con bifurcaciones; el colaborador ve sus rutas y la brecha contra el puesto destino', function (): void {
    $path = car($this->hr, 'POST', '/career-paths', ['name' => 'Operaciones', 'steps' => [
        ['from_job_profile_id' => null, 'job_profile_id' => $this->profile, 'step_order' => 1],
        ['from_job_profile_id' => $this->profile, 'job_profile_id' => $this->leader, 'step_order' => 2, 'typical_months' => 24, 'requirements' => 'Liderar un turno'],
        ['from_job_profile_id' => $this->profile, 'job_profile_id' => $this->quality, 'step_order' => 2, 'is_lateral' => true],
    ]]);
    $this->assertMatchesOpenApi($path, 'post', '/career-paths', 201);
    $pathId = (string) $path->json('data.id');
    expect($path->json('data.steps'))->toHaveCount(3);
    // Validación: un paso de un puesto al mismo puesto.
    car($this->hr, 'POST', '/career-paths', ['name' => 'Mala', 'steps' => [['from_job_profile_id' => $this->profile, 'job_profile_id' => $this->profile]]])->assertStatus(422);
    expect(car($this->boss, 'POST', '/career-paths', ['name' => 'X', 'steps' => []])->status())->toBe(403);

    // El colaborador ve las rutas posibles desde su puesto (la lateral incluida).
    $mine = car($this->employee, 'GET', '/me/career-paths');
    $this->assertMatchesOpenApi($mine, 'get', '/me/career-paths', 200);
    expect(collect($mine->json('data.next_steps'))->pluck('job_profile_name')->sort()->values()->all())->toBe(['Analista de calidad', 'Supervisor de planta'])
        ->and(collect($mine->json('data.next_steps'))->firstWhere('is_lateral', true)['job_profile_name'])->toBe('Analista de calidad');

    // RN-CAR-03 · Brecha contra el perfil del puesto destino con acciones sugeridas; informa, no promete.
    $gaps = car($this->employee, 'GET', "/employments/{$this->emp}/career-gaps?target_job_profile_id={$this->leader}");
    $this->assertMatchesOpenApi($gaps, 'get', '/employments/{employment_id}/career-gaps', 200);
    $byName = collect($gaps->json('data.competencies'))->keyBy('competency_name');
    expect($byName['Trabajo seguro']['gap'])->toBe('2.00')
        ->and(collect($byName['Trabajo seguro']['suggested_actions'])->pluck('action_kind')->all())->toBe(['course', 'mentoring', 'project'])
        ->and($byName['Liderazgo']['status'])->toBe('not_assessed')
        ->and($gaps->json('data.notice'))->not->toBeEmpty();
    $noTarget = car($this->employee, 'GET', "/employments/{$this->emp}/career-gaps");
    $this->assertMatchesOpenApi($noTarget, 'get', '/employments/{employment_id}/career-gaps', 422);

    // Una acción sugerida se agrega al plan.
    $plan = (string) car($this->boss, 'POST', '/development-plans', ['employment_id' => $this->emp, 'title' => 'Hacia supervisor', 'origin' => 'career', 'target_job_profile_id' => $this->leader])->json('data.id');
    $suggested = $byName['Trabajo seguro']['suggested_actions'][1];
    $added = car($this->boss, 'POST', "/development-plans/{$plan}/actions", $suggested + ['source' => 'suggested']);
    expect($added->json('data.actions.0'))->toMatchArray(['source' => 'suggested', 'action_kind' => 'mentoring', 'target_level' => 3]);

    // Archivar oculta la ruta al colaborador; archivar dos veces es transición inválida; se restaura.
    car($this->hr, 'POST', "/career-paths/{$pathId}/archive")->assertOk();
    $twice = car($this->hr, 'POST', "/career-paths/{$pathId}/archive");
    $this->assertMatchesOpenApi($twice, 'post', '/career-paths/{id}/archive', 409);
    expect(car($this->employee, 'GET', '/me/career-paths')->json('data.next_steps'))->toBe([]);
    $restore = car($this->hr, 'POST', "/career-paths/{$pathId}/restore");
    $this->assertMatchesOpenApi($restore, 'post', '/career-paths/{id}/restore', 200);
    expect(car(F::user(CAR_OTHER, 'admin_empresa'), 'GET', "/career-paths/{$pathId}")->status())->toBe(404);
});

test('CAR-4 · CAR-5 · la sucesión se define sobre posiciones, es confidencial y la matriz resalta las posiciones sin sucesor preparado', function (): void {
    $position = carPosition($this);
    $created = car($this->hr, 'POST', '/succession-plans', ['position_id' => $position, 'criticality' => 'high', 'vacancy_risk' => 'medium']);
    $this->assertMatchesOpenApi($created, 'post', '/succession-plans', 201);
    $plan = (string) $created->json('data.id');
    expect($created->json('data.incumbent_name'))->toStartWith('Marta')
        ->and(TenancyScope::runAs(CAR_TENANT, fn () => DB::table('positions')->where('id', $position)->value('is_critical')))->toBeTrue();
    // Una sola por posición; el titular no es su propio sucesor.
    car($this->hr, 'POST', '/succession-plans', ['position_id' => $position])->assertStatus(409);
    car($this->hr, 'POST', "/succession-plans/{$plan}/candidates", ['employment_id' => $this->bossEmp, 'readiness' => 'ready_now'])->assertStatus(422);

    $cand = car($this->hr, 'POST', "/succession-plans/{$plan}/candidates", ['employment_id' => $this->emp, 'readiness' => 'one_year', 'rank' => 1, 'notes' => 'Buen criterio técnico']);
    $this->assertMatchesOpenApi($cand, 'post', '/succession-plans/{id}/candidates', 201);
    $candidate = (string) $cand->json('data.successors.0.id');
    expect($cand->json('data.at_risk'))->toBeTrue();

    // RN-CAR-05 · Sin sucesor «preparado ahora» la matriz la resalta.
    $matrix = car($this->hr, 'GET', "/succession-matrix?org_unit_id={$this->unit}");
    $this->assertMatchesOpenApi($matrix, 'get', '/succession-matrix', 200);
    expect($matrix->json('data.summary'))->toMatchArray(['critical_positions' => 1, 'at_risk' => 1])
        ->and($matrix->json('data.positions.0.coverage.one_year.0.name'))->toStartWith('Juan');
    $upd = car($this->hr, 'PATCH', "/succession-plans/{$plan}/candidates/{$candidate}", ['readiness' => 'ready_now', 'notes' => 'Listo tras el plan']);
    $this->assertMatchesOpenApi($upd, 'patch', '/succession-plans/{id}/candidates/{candidate_id}', 200);
    expect(car($this->hr, 'GET', '/succession-matrix')->json('data.summary.at_risk'))->toBe(0);

    // Exportación de la matriz para el comité.
    $export = car($this->hr, 'POST', '/exports', ['resource' => 'succession_matrix', 'format' => 'csv']);
    $csv = (string) car($this->hr, 'GET', '/exports/'.$export->json('data.id').'/download')->assertOk()->getContent();
    expect($csv)->toContain('P-SUP-01')->toContain('Juan');

    // Confidencial: el jefe y el colaborador no la ven; cada lectura queda en el registro de accesos.
    expect(car($this->boss, 'GET', "/succession-plans/{$plan}")->status())->toBe(403)
        ->and(car($this->boss, 'GET', '/succession-matrix')->status())->toBe(403)
        ->and(TenancyScope::runAs(CAR_TENANT, fn () => DB::table('data_access_logs')->where('entity_type', 'SuccessionPlan')->where('entity_id', $plan)->count()))->toBeGreaterThan(0);

    // RN-CAR-02 · El sucesor no ve su condición hasta que RRHH la comunica.
    $none = car($this->employee, 'GET', '/me/succession-nominations');
    $this->assertMatchesOpenApi($none, 'get', '/me/succession-nominations', 200);
    expect($none->json('data'))->toBe([]);
    $disclose = car($this->hr, 'POST', "/succession-plans/{$plan}/candidates/{$candidate}/disclose");
    $this->assertMatchesOpenApi($disclose, 'post', '/succession-plans/{id}/candidates/{candidate_id}/disclose', 200);
    car($this->hr, 'POST', "/succession-plans/{$plan}/candidates/{$candidate}/disclose")->assertStatus(409);
    expect(car($this->employee, 'GET', '/me/succession-nominations')->json('data.0'))->toMatchArray(['position_title' => 'Supervisor de planta', 'readiness' => 'ready_now']);

    // RN-CAR-09 · Si el titular cesa, el plan queda «por revisar»; se da por revisado con una acción.
    $event = TenancyScope::runAs(CAR_TENANT, fn () => DB::transaction(fn () => app(OutboxService::class)->record(DomainEventTypes::EMPLOYEE_TERMINATED, 'employment', $this->bossEmp,
        ['employee_id' => $this->bossEmp, 'employment_id' => $this->bossEmp, 'termination_date' => '2026-12-31', 'reason' => 'resignation'])));
    app(SuccessionReviewOnChanges::class)->handle($event);
    app(SuccessionReviewOnChanges::class)->handle($event);
    $flagged = car($this->hr, 'GET', "/succession-plans/{$plan}");
    expect($flagged->json('data.status'))->toBe('under_review')->and($flagged->json('data.review_reason'))->not->toBeEmpty();
    $reviewed = car($this->hr, 'POST', "/succession-plans/{$plan}/mark-reviewed", ['comment' => 'Se mantiene el sucesor']);
    $this->assertMatchesOpenApi($reviewed, 'post', '/succession-plans/{id}/mark-reviewed', 200);
    expect($reviewed->json('data.status'))->toBe('active');
    $again = car($this->hr, 'POST', "/succession-plans/{$plan}/mark-reviewed");
    $this->assertMatchesOpenApi($again, 'post', '/succession-plans/{id}/mark-reviewed', 409);

    $removed = car($this->hr, 'POST', "/succession-plans/{$plan}/candidates/{$candidate}/remove", ['reason' => 'Cambio de prioridades']);
    $this->assertMatchesOpenApi($removed, 'post', '/succession-plans/{id}/candidates/{candidate_id}/remove', 200);
    expect($removed->json('data.successors'))->toBe([]);
    expect(car(F::user(CAR_OTHER, 'admin_empresa'), 'GET', "/succession-plans/{$plan}")->status())->toBe(404);
});

test('CAR-6 · la 9-box toma el desempeño publicado y el potencial del cuestionario, guarda quién valoró y no cambia nada de la persona', function (): void {
    carPublishedReview($this);
    $q = car($this->hr, 'POST', '/potential-questionnaires', ['name' => 'Potencial 2026', 'scale_max' => 5, 'low_cutoff' => '2.5', 'high_cutoff' => '4',
        'criteria' => [['key' => 'aprendizaje', 'label' => 'Agilidad de aprendizaje', 'weight' => 2], ['key' => 'ambicion', 'label' => 'Ambición', 'weight' => 1]]]);
    $this->assertMatchesOpenApi($q, 'post', '/potential-questionnaires', 201);
    $questionnaire = (string) $q->json('data.id');
    car($this->hr, 'POST', '/potential-questionnaires', ['name' => 'Malo', 'criteria' => [], 'low_cutoff' => 1, 'high_cutoff' => 2])->assertStatus(422);

    $review = (string) car($this->hr, 'POST', '/talent-reviews', ['name' => 'Revisión Operaciones 2026', 'org_unit_id' => $this->unit,
        'potential_questionnaire_id' => $questionnaire, 'scheduled_on' => '2026-12-15'])->assertCreated()->json('data.id');

    $before = TenancyScope::runAs(CAR_TENANT, fn () => [(array) DB::table('employments')->where('id', $this->emp)->first(), DB::table('outbox_events')->count()]);
    // Juan: 3,8 en escala 1-5 = 70 % → desempeño medio (cortes 40 y 75); potencial (2×5 + 1×4) / 3 = 4,67 → alto.
    $placed = car($this->hr, 'POST', "/talent-reviews/{$review}/placements", ['employment_id' => $this->emp, 'potential_answers' => ['aprendizaje' => 5, 'ambicion' => 4]]);
    $this->assertMatchesOpenApi($placed, 'post', '/talent-reviews/{id}/placements', 201);
    $cell = collect($placed->json('data.cells'))->firstWhere('cell', 'p2_q3');
    expect($cell['people'][0])->toMatchArray(['performance_score' => 2, 'potential_score' => 3])
        ->and($cell['people'][0]['performance_explanation'])->toMatchArray(['source' => 'review', 'position_pct' => '70.00', 'low_cutoff_pct' => 40, 'high_cutoff_pct' => 75])
        ->and($cell['people'][0]['potential_explanation']['weighted_average'])->toBe('4.67')
        ->and($cell['people'][0]['assessed_by_user_id'])->toBe((string) $this->hr->id)
        ->and($placed->json('data.notice'))->not->toBeEmpty();

    // RN-CAR-01 · Ubicar no cambia nada de la persona ni dispara eventos.
    $after = TenancyScope::runAs(CAR_TENANT, fn () => [(array) DB::table('employments')->where('id', $this->emp)->first(), DB::table('outbox_events')->count()]);
    expect($after)->toBe($before);

    // Marta sin evaluación: «sin datos» de desempeño; la corrección del comité exige sustento.
    $noData = car($this->hr, 'POST', "/talent-reviews/{$review}/placements", ['employment_id' => $this->bossEmp, 'potential_answers' => ['aprendizaje' => 3, 'ambicion' => 3]]);
    expect($noData->json('data.no_performance_data.0.name'))->toStartWith('Marta');
    car($this->hr, 'POST', "/talent-reviews/{$review}/placements", ['employment_id' => $this->emp, 'potential_answers' => ['aprendizaje' => 5, 'ambicion' => 4], 'performance_override' => 3])->assertStatus(422);
    car($this->hr, 'POST', "/talent-reviews/{$review}/placements", ['employment_id' => $this->emp, 'potential_answers' => ['aprendizaje' => 9]])->assertStatus(422);

    // RN-CAR-08 · Reubicar guarda una fila nueva: el historial conserva autor y sustento.
    car($this->hr, 'POST', "/talent-reviews/{$review}/placements", ['employment_id' => $this->emp, 'potential_answers' => ['aprendizaje' => 5, 'ambicion' => 4],
        'performance_override' => 3, 'override_reason' => 'Resultados de diciembre no incluidos'])->assertCreated();
    $history = car($this->hr, 'GET', "/talent-reviews/{$review}/placements/{$this->emp}/history");
    $this->assertMatchesOpenApi($history, 'get', '/talent-reviews/{id}/placements/{employment_id}/history', 200);
    expect($history->json('data'))->toHaveCount(2)->and($history->json('data.0.performance_explanation.source'))->toBe('override')
        ->and($history->json('data.0.override_reason'))->toBe('Resultados de diciembre no incluidos');

    // Análisis por unidad, cuestionario usado no se edita, permisos y aislamiento.
    $box = car($this->hr, 'GET', "/talent-reviews/{$review}/nine-box?org_unit_id={$this->unit}");
    $this->assertMatchesOpenApi($box, 'get', '/talent-reviews/{id}/nine-box', 200);
    expect($box->json('data.total'))->toBe(2);
    car($this->hr, 'PATCH', "/potential-questionnaires/{$questionnaire}", ['name' => 'Otro'])->assertStatus(409);
    expect(car($this->boss, 'GET', "/talent-reviews/{$review}/nine-box")->status())->toBe(403)
        ->and(car(F::user(CAR_OTHER, 'admin_empresa'), 'GET', "/talent-reviews/{$review}")->status())->toBe(404);
});

test('CAR-7 · solo los participantes ven la sesión, los acuerdos generan tareas y al cerrar se guarda la foto', function (): void {
    $position = carPosition($this);
    car($this->hr, 'POST', '/succession-plans', ['position_id' => $position])->assertCreated();
    $plan = (string) car($this->boss, 'POST', '/development-plans', ['employment_id' => $this->emp, 'title' => 'Plan de Juan'])->json('data.id');
    $otherHr = F::user(CAR_TENANT, 'rrhh');
    $member = F::user(CAR_TENANT, 'rrhh');

    $created = car($this->hr, 'POST', '/talent-reviews', ['name' => 'Comité de talento', 'org_unit_id' => $this->unit, 'participant_user_ids' => [(string) $member->id]]);
    $this->assertMatchesOpenApi($created, 'post', '/talent-reviews', 201);
    $review = (string) $created->json('data.id');
    expect(collect($created->json('data.participants'))->pluck('role')->sort()->values()->all())->toBe(['facilitator', 'member']);
    // Un participante sin permiso de talento no se puede agregar.
    car($this->hr, 'PATCH', "/talent-reviews/{$review}", ['participant_user_ids' => [(string) $this->boss->id]])->assertStatus(422);

    // RRHH que no participa no la ve (ni en la lista).
    expect(car($otherHr, 'GET', "/talent-reviews/{$review}")->status())->toBe(404)
        ->and(car($otherHr, 'GET', '/talent-reviews')->json('data'))->toBe([]);
    car($member, 'GET', "/talent-reviews/{$review}")->assertOk();

    // Acuerdos solo en sesión.
    $early = car($this->hr, 'POST', "/talent-reviews/{$review}/agreements", ['description' => 'X', 'owner_user_id' => (string) $this->boss->id]);
    $this->assertMatchesOpenApi($early, 'post', '/talent-reviews/{id}/agreements', 409);
    $start = car($this->hr, 'POST', "/talent-reviews/{$review}/start");
    $this->assertMatchesOpenApi($start, 'post', '/talent-reviews/{id}/start', 200);
    car($this->hr, 'POST', "/talent-reviews/{$review}/placements", ['employment_id' => $this->emp, 'potential_score' => 2, 'potential_basis' => 'Criterio del comité'])->assertCreated();
    $agreement = car($member, 'POST', "/talent-reviews/{$review}/agreements", ['description' => 'Asignar a Juan un proyecto de seguridad',
        'owner_user_id' => (string) $this->boss->id, 'employment_id' => $this->emp, 'due_on' => '2027-01-31']);
    $this->assertMatchesOpenApi($agreement, 'post', '/talent-reviews/{id}/agreements', 201);
    $task = (string) $agreement->json('data.agreements.0.hr_task_id');
    expect(TenancyScope::runAs(CAR_TENANT, fn () => DB::table('hr_tasks')->where('id', $task)->first(['assignee_user_id', 'status', 'subject_type'])))
        ->toEqual((object) ['assignee_user_id' => (string) $this->boss->id, 'status' => 'pending', 'subject_type' => 'talent_review']);
    car($this->hr, 'POST', "/talent-reviews/{$review}/agreements", ['description' => 'X', 'owner_user_id' => (string) Str::uuid()])->assertStatus(422);

    // Cerrar guarda la foto: 9-box, sucesión y planes tal como estaban.
    $closed = car($this->hr, 'POST', "/talent-reviews/{$review}/close", ['summary' => 'Se acordó un proyecto para Juan']);
    $this->assertMatchesOpenApi($closed, 'post', '/talent-reviews/{id}/close', 200);
    expect($closed->json('data.status'))->toBe('closed')
        ->and($closed->json('data.snapshot.nine_box.total'))->toBe(1)
        ->and($closed->json('data.snapshot.succession.summary.critical_positions'))->toBe(1)
        ->and(collect($closed->json('data.snapshot.development_plans'))->pluck('id')->all())->toBe([$plan])
        ->and($closed->json('data.snapshot.agreements.0.task_status'))->toBe('pending');
    // Lo posterior no cambia la foto; cerrada no admite cambios.
    car($this->boss, 'POST', "/development-plans/{$plan}/cancel", ['reason' => 'Cambio'])->assertOk();
    $box = car($this->hr, 'GET', "/talent-reviews/{$review}/nine-box");
    expect($box->json('data.from_snapshot'))->toBeTrue()->and($box->json('data.total'))->toBe(1);
    expect(car($this->hr, 'GET', "/talent-reviews/{$review}")->json('data.snapshot.development_plans.0.status'))->toBe('draft');
    $late = car($this->hr, 'POST', "/talent-reviews/{$review}/placements", ['employment_id' => $this->emp, 'potential_score' => 3, 'potential_basis' => 'X']);
    $this->assertMatchesOpenApi($late, 'post', '/talent-reviews/{id}/placements', 409);
    expect(TenancyScope::runAs(CAR_TENANT, fn () => OutboxEvent::query()->where('event_type', DomainEventTypes::TALENT_REVIEW_CLOSED)->count()))->toBe(1);
});
