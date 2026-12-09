<?php

/**
 * OKR-5 · Objetivos en la evaluación de desempeño: la sección «objetivos» del formulario muestra los objetivos del
 * periodo del evaluado y su cumplimiento sin redigitarlos, se califica con ese cumplimiento y el peso de la sección del
 * formulario de la campaña; el dato es vivo mientras la campaña está abierta y queda congelado al cerrarla.
 */

use App\Shared\Tenancy\TenancyScope;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\AttendanceFixtures as F;

uses(DatabaseTransactions::class);

const GIR_TENANT = 'aaaaaaaa-0b5a-4000-8000-00000000000a';
const GIR_OTHER = 'bbbbbbbb-0b5a-4000-8000-00000000000b';

beforeEach(function (): void {
    if (DB::getDriverName() !== 'pgsql') {
        test()->markTestSkipped('Requiere PostgreSQL.');
    }
    $this->travelTo(CarbonImmutable::parse('2026-12-01 10:00:00'));
    Storage::fake('s3');
    TenancyScope::clear();
    F::tenant(GIR_TENANT, 'gir-org');
    F::tenant(GIR_OTHER, 'gir-otra');
    $this->org = F::organization(GIR_TENANT);
    $this->hr = F::user(GIR_TENANT, 'rrhh');
    $this->boss = F::user(GIR_TENANT, 'manager', $this->org['bossPerson']);
    $this->employee = F::user(GIR_TENANT, 'empleado', $this->org['person']);
    $this->other = F::user(GIR_OTHER, 'admin_empresa');

    // Ciclo de objetivos 2026 con dos objetivos aprobados de Juan (60 % y 40 %) y uno en borrador que no cuenta.
    [$this->goalCycle, $this->goalA, $this->goalB] = TenancyScope::runAs(GIR_TENANT, function (): array {
        $t = GIR_TENANT;
        $cycle = (string) Str::uuid();
        DB::table('goal_cycles')->insert(['id' => $cycle, 'tenant_id' => $t, 'name' => 'Objetivos 2026', 'starts_on' => '2026-01-01', 'ends_on' => '2026-12-31', 'status' => 'active']);
        $a = (string) Str::uuid();
        $b = (string) Str::uuid();
        DB::table('goals')->insert(['id' => $a, 'tenant_id' => $t, 'goal_cycle_id' => $cycle, 'level' => 'individual', 'owner_employment_id' => $this->org['employment'],
            'title' => 'Abrir el canal mayorista', 'weight' => 60, 'progress_pct' => 80, 'status' => 'active']);
        DB::table('goals')->insert(['id' => $b, 'tenant_id' => $t, 'goal_cycle_id' => $cycle, 'level' => 'individual', 'owner_employment_id' => $this->org['employment'],
            'title' => 'Reducir reclamos', 'weight' => 40, 'progress_pct' => 30, 'status' => 'at_risk']);
        DB::table('goals')->insert(['tenant_id' => $t, 'goal_cycle_id' => $cycle, 'level' => 'individual', 'owner_employment_id' => $this->org['employment'],
            'title' => 'Borrador sin aprobar', 'weight' => 10, 'progress_pct' => 100, 'status' => 'draft']);

        return [$cycle, $a, $b];
    });
});

afterEach(fn () => TenancyScope::clear());

/** @param array<string, mixed> $body */
function gir($user, string $method, string $path, array $body = []): TestResponse
{
    return F::call($user, (string) $user->tenant_id, $method, $path, $body);
}

/** Formulario publicado: objetivos 50 (sin preguntas: los califica el módulo de objetivos) y una pregunta 50. */
function girForm(object $t): string
{
    $scale = gir($t->hr, 'POST', '/rating-scales', ['name' => 'Escala 1 a 5', 'min_value' => 1, 'max_value' => 5, 'levels' => [
        ['value' => 1, 'label' => 'No cumple'], ['value' => 3, 'label' => 'Cumple'], ['value' => 5, 'label' => 'Excepcional']]])->assertCreated()->json('data.id');
    $template = gir($t->hr, 'POST', '/review-templates', ['name' => 'Evaluación con objetivos', 'rating_scale_id' => $scale, 'sections' => [
        ['title' => 'Objetivos del año', 'kind' => 'goals', 'weight' => 50],
        ['title' => 'Conductas', 'kind' => 'questions', 'weight' => 50, 'questions' => [['text' => '¿Colabora con su equipo?', 'kind' => 'rating']]],
    ]])->assertCreated()->json('data.id');
    gir($t->hr, 'POST', "/review-templates/{$template}/publish")->assertOk();

    return (string) $template;
}

test('OKR-5 · la evaluación muestra los objetivos y su cumplimiento sin redigitar y los califica con el peso de la sección', function (): void {
    $template = girForm($this);

    // 422: el ciclo de objetivos debe existir. 403 sin permiso. 403 con el módulo apagado.
    $bad = gir($this->hr, 'POST', '/review-cycles', ['name' => 'X', 'kind' => 'd90', 'period_start' => '2026-01-01', 'period_end' => '2026-11-30',
        'review_template_id' => $template, 'goal_cycle_id' => (string) Str::uuid()]);
    $this->assertMatchesOpenApi($bad, 'post', '/review-cycles', 422);
    expect(collect($bad->json('error.details'))->pluck('field')->all())->toContain('goal_cycle_id');
    expect(gir($this->employee, 'POST', '/review-cycles', ['name' => 'X'])->assertForbidden()->json('error.code'))->toBe('forbidden');

    $created = gir($this->hr, 'POST', '/review-cycles', ['name' => 'Evaluación 2026', 'kind' => 'd90', 'period_start' => '2026-01-01', 'period_end' => '2026-11-30',
        'evaluation_due_on' => '2026-12-15', 'review_template_id' => $template, 'legal_entity_id' => $this->org['entity'], 'goal_cycle_id' => $this->goalCycle]);
    $this->assertMatchesOpenApi($created, 'post', '/review-cycles', 201);
    expect($created->json('data'))->toMatchArray(['goal_cycle_id' => $this->goalCycle, 'goal_cycle_name' => 'Objetivos 2026']);
    $cycle = $created->json('data.id');
    $participant = gir($this->hr, 'POST', "/review-cycles/{$cycle}/participants", ['employment_id' => $this->org['employment']])->assertCreated()->json('data.id');
    gir($this->hr, 'POST', "/review-cycles/{$cycle}/launch")->assertOk();
    $reviewId = TenancyScope::runAs(GIR_TENANT, fn () => (string) DB::table('reviews')->where('performance_cycle_participant_id', $participant)->where('relationship', 'manager')->value('id'));

    // El jefe abre la evaluación: los objetivos aprobados vienen del módulo con su cumplimiento (el borrador no cuenta).
    $open = gir($this->boss, 'GET', "/reviews/{$reviewId}");
    $this->assertMatchesOpenApi($open, 'get', '/reviews/{id}', 200);
    $goals = collect($open->json('data.form.sections'))->firstWhere('kind', 'goals');
    expect($goals['weight'])->toBe('50.00')
        ->and(collect($goals['goals'])->pluck('title')->all())->toBe(['Abrir el canal mayorista', 'Reducir reclamos'])
        // 80 × 60 + 30 × 40 = 60 % → en la escala 1 a 5: 1 + 4 × 0,60 = 3,4.
        ->and($goals['attainment_pct'])->toBe('60.00')->and($goals['goals_rating'])->toBe('3.400')->and($goals['goals_frozen_at'])->toBeNull();

    // Se responde solo la pregunta: la nota de objetivos no se redigita. (3,4 × 50 + 5 × 50) / 100 = 4,2.
    $question = collect($open->json('data.form.sections'))->firstWhere('kind', 'questions')['questions'][0]['id'];
    $submitted = gir($this->boss, 'POST', "/reviews/{$reviewId}/submit", ['answers' => [['question_id' => $question, 'rating' => 5]]]);
    $this->assertMatchesOpenApi($submitted, 'post', '/reviews/{id}/submit', 200);
    expect($submitted->json('data.overall_score'))->toBe('4.200');

    // Mientras la campaña está abierta el dato es vivo.
    TenancyScope::runAs(GIR_TENANT, fn () => DB::table('goals')->where('id', $this->goalB)->update(['progress_pct' => 80]));
    expect(collect(gir($this->boss, 'GET', "/reviews/{$reviewId}")->json('data.form.sections'))->firstWhere('kind', 'goals')['attainment_pct'])->toBe('80.00');

    // A calibración, sesión cerrada, publicación y cierre: el resultado usa el cumplimiento y al cerrar queda congelado.
    gir($this->hr, 'POST', "/review-cycles/{$cycle}/start-calibration")->assertOk();
    $final = TenancyScope::runAs(GIR_TENANT, fn () => (string) DB::table('performance_cycle_participants')->where('id', $participant)->value('final_score'));
    expect($final)->toBe('4.600'); // ((1 + 4 × 0,80) × 50 + 5 × 50) / 100 = 4,6.
    $session = gir($this->hr, 'POST', "/review-cycles/{$cycle}/calibration-sessions", ['name' => 'Comité'])->assertCreated()->json('data.id');
    gir($this->hr, 'POST', "/calibration-sessions/{$session}/close")->assertOk();
    gir($this->hr, 'POST', "/review-cycles/{$cycle}/publish")->assertOk();
    $closed = gir($this->hr, 'POST', "/review-cycles/{$cycle}/close");
    $this->assertMatchesOpenApi($closed, 'post', '/review-cycles/{id}/close', 200);
    TenancyScope::runAs(GIR_TENANT, fn () => DB::table('goals')->where('id', $this->goalA)->update(['progress_pct' => 10]));
    $frozen = collect(gir($this->boss, 'GET', "/reviews/{$reviewId}")->json('data.form.sections'))->firstWhere('kind', 'goals');
    expect($frozen['attainment_pct'])->toBe('80.00')->and($frozen['goals_frozen_at'])->not->toBeNull()
        ->and(collect($frozen['goals'])->firstWhere('title', 'Abrir el canal mayorista')['attainment_pct'])->toBe('80.00');

    // Aislamiento: la otra organización no ve la evaluación.
    gir($this->other, 'GET', "/reviews/{$reviewId}")->assertNotFound();
});

test('OKR-5 · sin ciclo vinculado se toman los objetivos que se cruzan con el periodo; sin objetivos la sección no pondera', function (): void {
    $template = girForm($this);
    $cycle = gir($this->hr, 'POST', '/review-cycles', ['name' => 'Semestral', 'kind' => 'd90', 'period_start' => '2026-01-01', 'period_end' => '2026-06-30',
        'evaluation_due_on' => '2026-12-15', 'review_template_id' => $template, 'legal_entity_id' => $this->org['entity']])->assertCreated()->json('data.id');
    $participant = gir($this->hr, 'POST', "/review-cycles/{$cycle}/participants", ['employment_id' => $this->org['employment']])->assertCreated()->json('data.id');
    gir($this->hr, 'POST', "/review-cycles/{$cycle}/launch")->assertOk();
    $reviewId = TenancyScope::runAs(GIR_TENANT, fn () => (string) DB::table('reviews')->where('performance_cycle_participant_id', $participant)->where('relationship', 'manager')->value('id'));
    $goals = collect(gir($this->boss, 'GET', "/reviews/{$reviewId}")->json('data.form.sections'))->firstWhere('kind', 'goals');
    expect($goals['goals'])->toHaveCount(2)->and($goals['attainment_pct'])->toBe('60.00');

    // Sin objetivos del periodo: la nota se calcula solo con las demás secciones.
    TenancyScope::runAs(GIR_TENANT, fn () => DB::table('goals')->update(['status' => 'cancelled']));
    $form = gir($this->boss, 'GET', "/reviews/{$reviewId}")->json('data.form.sections');
    expect(collect($form)->firstWhere('kind', 'goals')['goals_rating'])->toBeNull();
    $question = collect($form)->firstWhere('kind', 'questions')['questions'][0]['id'];
    expect(gir($this->boss, 'POST', "/reviews/{$reviewId}/submit", ['answers' => [['question_id' => $question, 'rating' => 4]]])->assertOk()->json('data.overall_score'))->toBe('4.000');
});

test('FBK-4 · quien evalúa ve, sin salir del formulario, el feedback y los compromisos de 1:1 del periodo según su visibilidad; lo privado no se expone', function (): void {
    $template = girForm($this);
    $cycle = gir($this->hr, 'POST', '/review-cycles', ['name' => 'Evaluación 180', 'kind' => 'd180', 'period_start' => '2026-01-01', 'period_end' => '2026-11-30',
        'evaluation_due_on' => '2026-12-15', 'review_template_id' => $template, 'legal_entity_id' => $this->org['entity']])->assertCreated()->json('data.id');
    $participant = gir($this->hr, 'POST', "/review-cycles/{$cycle}/participants", ['employment_id' => $this->org['employment']])->assertCreated()->json('data.id');
    gir($this->hr, 'POST', "/review-cycles/{$cycle}/launch")->assertOk();
    [$managerReview, $selfReview] = TenancyScope::runAs(GIR_TENANT, fn (): array => [
        (string) DB::table('reviews')->where('performance_cycle_participant_id', $participant)->where('relationship', 'manager')->value('id'),
        (string) DB::table('reviews')->where('performance_cycle_participant_id', $participant)->where('relationship', 'self')->value('id'),
    ]);

    // Feedback sobre Juan con cada visibilidad (uno fuera del periodo) y compromisos de su 1:1 con su jefa (uno privado).
    TenancyScope::runAs(GIR_TENANT, function (): void {
        $t = GIR_TENANT;
        $row = fn (string $content, string $visibility, string $at, bool $anonymous = false): array => ['tenant_id' => $t, 'about_employment_id' => $this->org['employment'],
            'author_user_id' => $this->hr->id, 'kind' => 'praise', 'content' => $content, 'visibility' => $visibility, 'is_anonymous' => $anonymous, 'created_at' => $at];
        DB::table('feedback_entries')->insert([
            $row('Para Juan', 'recipient', '2026-03-10 10:00:00'),
            $row('Para Juan y su jefa', 'recipient_and_manager', '2026-04-10 10:00:00'),
            $row('Solo para la jefa', 'manager_only', '2026-05-10 10:00:00'),
            $row('Anónimo para la jefa', 'manager_only', '2026-06-10 10:00:00', true),
            $row('Nota privada del autor', 'private', '2026-07-10 10:00:00'),
            $row('Del periodo anterior', 'recipient_and_manager', '2025-12-15 10:00:00'),
        ]);
        $series = (string) DB::table('one_on_one_series')->insertGetId(['tenant_id' => $t, 'manager_employment_id' => $this->org['bossEmployment'], 'report_employment_id' => $this->org['employment'], 'cadence' => 'monthly']);
        $meeting = (string) DB::table('one_on_one_meetings')->insertGetId(['tenant_id' => $t, 'one_on_one_series_id' => $series, 'scheduled_at' => '2026-06-01 15:00:00', 'status' => 'held']);
        DB::table('one_on_one_items')->insert([
            ['tenant_id' => $t, 'one_on_one_meeting_id' => $meeting, 'kind' => 'commitment', 'author_user_id' => $this->boss->id, 'content' => 'Curso de negociación', 'is_private' => false, 'owner_employment_id' => $this->org['employment'], 'due_on' => '2026-07-01', 'status' => 'done', 'created_at' => '2026-06-01 15:30:00'],
            ['tenant_id' => $t, 'one_on_one_meeting_id' => $meeting, 'kind' => 'commitment', 'author_user_id' => $this->boss->id, 'content' => 'Compromiso privado de la jefa', 'is_private' => true, 'owner_employment_id' => $this->org['bossEmployment'], 'due_on' => '2026-07-01', 'status' => 'open', 'created_at' => '2026-06-01 15:31:00'],
        ]);
    });

    $asManager = gir($this->boss, 'GET', "/reviews/{$managerReview}");
    $this->assertMatchesOpenApi($asManager, 'get', '/reviews/{id}', 200);
    $period = $asManager->json('data.period_feedback');
    expect($period['period_start'])->toBe('2026-01-01')
        ->and(array_column($period['feedback'], 'content'))->toBe(['Para Juan y su jefa', 'Solo para la jefa', 'Anónimo para la jefa'])
        ->and(collect($period['feedback'])->firstWhere('content', 'Anónimo para la jefa')['author_name'])->toBeNull()
        ->and(collect($period['feedback'])->firstWhere('content', 'Solo para la jefa')['author_name'])->toBe($this->hr->display_name)
        ->and(array_column($period['commitments'], 'content'))->toBe(['Curso de negociación']);

    // En la autoevaluación, el evaluado ve el que recibió; nunca el privado ni el que era solo para la jefa.
    $asSelf = gir($this->employee, 'GET', "/reviews/{$selfReview}")->assertOk();
    expect(array_column($asSelf->json('data.period_feedback.feedback'), 'content'))->toBe(['Para Juan', 'Para Juan y su jefa'])
        ->and(json_encode($asSelf->json('data')))->not->toContain('privad');

    // RRHH, que administra la campaña pero no evalúa, no recibe el feedback; tampoco otra organización.
    expect(gir($this->hr, 'GET', "/reviews/{$managerReview}")->assertOk()->json('data'))->not->toHaveKey('period_feedback');
    gir($this->other, 'GET', "/reviews/{$managerReview}")->assertNotFound();
});
