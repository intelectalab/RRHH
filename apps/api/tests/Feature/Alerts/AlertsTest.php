<?php

/**
 * ALE-1 · Motor de alertas: una alerta por causa (no se repite mientras la causa siga igual), se resuelve sola cuando
 *         la causa desaparece y cada usuario ve solo las de su alcance.
 * ALE-2 · Catálogo: cada regla se activa, se pausa y se ajusta por organización; los umbrales son parámetros.
 * ALE-3 · Explicación obligatoria con enlace a los registros; asignar, posponer (con tope) y descartar con motivo.
 * ALE-4 · Riesgo de rotación explicable: factores y pesos visibles, sin acciones automáticas, exige evaluación de
 *         impacto aprobada.
 */

use App\Modules\Identity\Infrastructure\Models\User;
use App\Shared\Settings\ParameterResolver;
use App\Shared\Tenancy\TenancyScope;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\AttendanceFixtures;
use Tests\Support\IdentityFixtures;

uses(DatabaseTransactions::class);

const ALE_TENANT = 'aaaaaaaa-a1e0-4000-8000-00000000000a';
const ALE_OTHER = 'bbbbbbbb-a1e0-4000-8000-00000000000b';

beforeEach(function (): void {
    if (DB::getDriverName() !== 'pgsql') {
        test()->markTestSkipped('Requiere PostgreSQL.');
    }
    $this->travelTo(now()->parse('2026-03-10 10:00:00'));
    TenancyScope::clear();
    AttendanceFixtures::tenant(ALE_TENANT, 'ale-org');
    AttendanceFixtures::tenant(ALE_OTHER, 'ale-otra');
    $this->org = AttendanceFixtures::organization(ALE_TENANT);
    $this->admin = AttendanceFixtures::user(ALE_TENANT, 'admin_empresa');
    $this->boss = AttendanceFixtures::user(ALE_TENANT, 'manager', $this->org['bossPerson']);
    $this->otherManager = AttendanceFixtures::user(ALE_TENANT, 'manager');
    $this->employee = AttendanceFixtures::user(ALE_TENANT, 'empleado', $this->org['person']);
    $this->stranger = AttendanceFixtures::user(ALE_OTHER, 'admin_empresa');
    $this->contract = TenancyScope::runAs(ALE_TENANT, function (): string {
        $type = (string) DB::table('contract_types')->insertGetId(['tenant_id' => ALE_TENANT, 'code' => 'PF-'.Str::random(4), 'name' => 'Plazo fijo', 'category' => 'fixed_term'], 'id');

        return (string) DB::table('contracts')->insertGetId(['tenant_id' => ALE_TENANT, 'employment_id' => $this->org['employment'], 'contract_type_id' => $type,
            'status' => 'active', 'valid_from' => '2025-04-01', 'valid_to' => '2026-03-31'], 'id');
    });
});

afterEach(function (): void {
    TenancyScope::clear();
});

/**
 * @param  array<string, mixed>  $body
 */
function aleCall(User $user, string $method, string $path, array $body = []): TestResponse
{
    return AttendanceFixtures::call($user, (string) $user->tenant_id, strtoupper($method), $path, $body);
}

function aleEvaluate(User $admin): TestResponse
{
    $res = aleCall($admin, 'post', '/alert-rules/evaluate');
    $res->assertOk();

    return $res;
}

function aleContractAlert(User $user): ?array
{
    $rows = aleCall($user, 'get', '/alerts')->json('data');

    return collect($rows)->firstWhere('rule_key', 'contracts_expiring');
}

it('registra el catálogo inicial con umbrales que son parámetros y permite ver cada regla', function (): void {
    $res = aleCall($this->admin, 'get', '/alert-rules');
    $res->assertOk();
    test()->assertMatchesOpenApi($res, 'get', '/alert-rules', 200);
    $keys = collect($res->json('data'))->pluck('key')->all();
    expect($keys)->toContain('contracts_expiring', 'vacation_accumulated', 'mandatory_courses_overdue', 'turnover_increase', 'documents_pending_signature', 'reviews_overdue',
        'payroll_net_variation', 'absence_spike', 'expense_spike');
    $contracts = collect($res->json('data'))->firstWhere('key', 'contracts_expiring');
    expect($contracts['threshold_parameter_code'])->toBe('contratos.alerta_vencimiento_dias')
        ->and($contracts['threshold']['value'])->toBe([60, 30, 15])
        ->and($contracts['status'])->toBe('active');
    $anomaly = collect($res->json('data'))->firstWhere('key', 'payroll_net_variation');
    expect($anomaly['is_estimate'])->toBeTrue();

    $one = aleCall($this->admin, 'get', '/alert-rules/'.$contracts['id']);
    $one->assertOk();
    test()->assertMatchesOpenApi($one, 'get', '/alert-rules/{id}', 200);
    // Una segunda consulta no duplica el catálogo.
    expect(aleCall($this->admin, 'get', '/alert-rules')->json('meta.total'))->toBe(count($keys));
});

it('levanta una sola alerta por causa con explicación y enlace al registro, y emite su evento', function (): void {
    $eval = aleEvaluate($this->admin);
    test()->assertMatchesOpenApi($eval, 'post', '/alert-rules/evaluate', 200);
    expect($eval->json('data.raised'))->toBeGreaterThanOrEqual(1);
    $alert = aleContractAlert($this->admin);
    expect($alert)->not->toBeNull()
        ->and($alert['explanation'])->toContain('31')->toContain('21')
        ->and(trim((string) $alert['explanation']))->not->toBe('')
        ->and($alert['records'][0])->toMatchArray(['type' => 'contract', 'id' => $this->contract])
        ->and($alert['allowed_actions'])->toContain('assign', 'snooze', 'dismiss', 'resolve');
    $list = aleCall($this->admin, 'get', '/alerts');
    test()->assertMatchesOpenApi($list, 'get', '/alerts', 200);
    $show = aleCall($this->admin, 'get', '/alerts/'.$alert['id']);
    $show->assertOk();
    test()->assertMatchesOpenApi($show, 'get', '/alerts/{id}', 200);

    // Misma causa: no se repite ni se toca.
    $again = aleEvaluate($this->admin);
    expect($again->json('data.raised'))->toBe(0)->and($again->json('data.updated'))->toBe(0);
    TenancyScope::runAs(ALE_TENANT, function () use ($alert): void {
        expect(DB::table('alerts')->where('subject_id', $this->org['employment'])->count())->toBe(1)
            ->and(DB::table('outbox_events')->where('aggregate_id', $alert['id'])->where('event_type', 'alert.raised.v1')->count())->toBe(1);
    });

    // La causa cambia (nueva fecha de fin): se actualiza la misma alerta (RN-ALE-05).
    TenancyScope::runAs(ALE_TENANT, fn () => DB::table('contracts')->where('id', $this->contract)->update(['valid_to' => '2026-04-05']));
    expect(aleEvaluate($this->admin)->json('data.updated'))->toBe(1);
    $updated = aleContractAlert($this->admin);
    expect($updated['id'])->toBe($alert['id'])->and($updated['explanation'])->toContain('2026-04-05');

    // La causa desaparece (renovación registrada): se resuelve sola y emite alert.resolved.
    TenancyScope::runAs(ALE_TENANT, function (): void {
        $c = DB::table('contracts')->where('id', $this->contract)->first();
        DB::table('contracts')->insert(['tenant_id' => ALE_TENANT, 'employment_id' => $c->employment_id, 'contract_type_id' => $c->contract_type_id,
            'status' => 'signed', 'valid_from' => '2026-04-06', 'valid_to' => '2026-12-31', 'renewal_of_contract_id' => $c->id]);
    });
    expect(aleEvaluate($this->admin)->json('data.resolved'))->toBe(1);
    $closed = aleCall($this->admin, 'get', '/alerts/'.$alert['id'])->json('data');
    expect($closed['status'])->toBe('resolved')->and($closed['resolution'])->toBe('automatic')->and($closed['allowed_actions'])->toBe([]);
    TenancyScope::runAs(ALE_TENANT, fn () => expect(DB::table('outbox_events')->where('aggregate_id', $alert['id'])->where('event_type', 'alert.resolved.v1')->count())->toBe(1));
});

it('muestra a cada usuario solo las alertas de su alcance', function (): void {
    aleEvaluate($this->admin);
    $alert = aleContractAlert($this->admin);
    // La jefa ve la alerta de su reporte directo.
    expect(aleContractAlert($this->boss)['id'] ?? null)->toBe($alert['id']);
    // Un jefe sin equipo no la ve ni puede abrirla.
    expect(aleContractAlert($this->otherManager))->toBeNull();
    aleCall($this->otherManager, 'get', '/alerts/'.$alert['id'])->assertNotFound();
    aleCall($this->otherManager, 'post', '/alerts/'.$alert['id'].'/dismiss', ['reason' => 'No corresponde'])->assertNotFound();
    // Otra organización: 404.
    aleCall($this->stranger, 'get', '/alerts/'.$alert['id'])->assertNotFound();
    expect(aleCall($this->stranger, 'get', '/alerts')->json('data'))->toBe([]);
});

it('descarta solo con motivo, lo audita y no repite la alerta mientras la causa siga igual', function (): void {
    aleEvaluate($this->admin);
    $alert = aleContractAlert($this->admin);
    $invalid = aleCall($this->admin, 'post', '/alerts/'.$alert['id'].'/dismiss', []);
    $invalid->assertStatus(422);
    test()->assertMatchesOpenApi($invalid, 'post', '/alerts/{id}/dismiss', 422);

    $res = aleCall($this->admin, 'post', '/alerts/'.$alert['id'].'/dismiss', ['reason' => 'La renovación se firma en papel esta semana']);
    $res->assertOk();
    test()->assertMatchesOpenApi($res, 'post', '/alerts/{id}/dismiss', 200);
    expect($res->json('data.status'))->toBe('dismissed')->and($res->json('data.dismiss_reason'))->toContain('renovación');
    TenancyScope::runAs(ALE_TENANT, function () use ($alert): void {
        $audit = DB::table('audit_events')->where('action', 'alerts.alerts.dismiss')->where('entity_id', $alert['id'])->first();
        expect($audit)->not->toBeNull()->and($audit->reason)->toContain('renovación')
            ->and(json_decode((string) $audit->before_data, true)['status'])->toBe('open')
            ->and(json_decode((string) $audit->after_data, true)['status'])->toBe('dismissed');
    });
    // Transición inválida: ya descartada.
    $again = aleCall($this->admin, 'post', '/alerts/'.$alert['id'].'/resolve', []);
    $again->assertStatus(409);
    expect($again->json('error.code'))->toBe('invalid_transition');
    test()->assertMatchesOpenApi($again, 'post', '/alerts/{id}/resolve', 409);

    // Misma causa: no reaparece.
    expect(aleEvaluate($this->admin)->json('data.raised'))->toBe(0);
    // Causa distinta: alerta nueva.
    TenancyScope::runAs(ALE_TENANT, fn () => DB::table('contracts')->where('id', $this->contract)->update(['valid_to' => '2026-04-02']));
    expect(aleEvaluate($this->admin)->json('data.raised'))->toBe(1);
    expect(aleContractAlert($this->admin)['id'])->not->toBe($alert['id']);
});

it('asigna, pospone con tope por parámetro y reaparece en la fecha elegida', function (): void {
    TenancyScope::runAs(ALE_TENANT, fn () => app(ParameterResolver::class)->set('alertas.max_posposiciones', 1, 'organization', null, '2026-01-01', 'prueba'));
    aleEvaluate($this->admin);
    $alert = aleContractAlert($this->admin);

    $assign = aleCall($this->admin, 'post', '/alerts/'.$alert['id'].'/assign', ['user_id' => $this->boss->id]);
    $assign->assertOk();
    test()->assertMatchesOpenApi($assign, 'post', '/alerts/{id}/assign', 200);
    expect($assign->json('data.status'))->toBe('acknowledged')->and($assign->json('data.assigned_to_user_id'))->toBe($this->boss->id);
    aleCall($this->admin, 'post', '/alerts/'.$alert['id'].'/assign', ['user_id' => $this->employee->id])->assertStatus(422);

    $snooze = aleCall($this->admin, 'post', '/alerts/'.$alert['id'].'/snooze', ['days' => 3]);
    $snooze->assertOk();
    test()->assertMatchesOpenApi($snooze, 'post', '/alerts/{id}/snooze', 200);
    expect($snooze->json('data.status'))->toBe('snoozed')->and($snooze->json('data.snooze_count'))->toBe(1);
    // Pospuesta: posponer de nuevo no procede.
    expect(aleCall($this->admin, 'post', '/alerts/'.$alert['id'].'/snooze', ['days' => 3])->json('error.code'))->toBe('invalid_transition');

    $this->travelTo(now()->parse('2026-03-14 08:00:00'));
    expect(aleCall($this->admin, 'get', '/alerts/'.$alert['id'])->json('data.status'))->toBe('open');
    $limit = aleCall($this->admin, 'post', '/alerts/'.$alert['id'].'/snooze', ['days' => 3]);
    $limit->assertStatus(409);
    expect($limit->json('error.code'))->toBe('snooze_limit_reached');

    $feedback = aleCall($this->boss, 'post', '/alerts/'.$alert['id'].'/feedback', ['useful' => true, 'comment' => 'Nos ayudó a renovar a tiempo']);
    $feedback->assertOk();
    test()->assertMatchesOpenApi($feedback, 'post', '/alerts/{id}/feedback', 200);
    expect($feedback->json('data.feedback_useful'))->toBeTrue();

    $resolve = aleCall($this->admin, 'post', '/alerts/'.$alert['id'].'/resolve', ['note' => 'Renovado']);
    $resolve->assertOk();
    test()->assertMatchesOpenApi($resolve, 'post', '/alerts/{id}/resolve', 200);
    expect($resolve->json('data.resolution'))->toBe('manual');
});

it('pausa, reanuda y ajusta reglas por organización; el umbral se guarda como parámetro con vigencia', function (): void {
    $rules = collect(aleCall($this->admin, 'get', '/alert-rules')->json('data'));
    $contracts = $rules->firstWhere('key', 'contracts_expiring');
    $vacation = $rules->firstWhere('key', 'vacation_accumulated');

    $pause = aleCall($this->admin, 'post', '/alert-rules/'.$contracts['id'].'/pause');
    $pause->assertOk();
    test()->assertMatchesOpenApi($pause, 'post', '/alert-rules/{id}/pause', 200);
    expect($pause->json('data.status'))->toBe('paused');
    $twice = aleCall($this->admin, 'post', '/alert-rules/'.$contracts['id'].'/pause');
    $twice->assertStatus(409);
    test()->assertMatchesOpenApi($twice, 'post', '/alert-rules/{id}/pause', 409);
    // Pausada: no se evalúa.
    aleEvaluate($this->admin);
    expect(aleContractAlert($this->admin))->toBeNull();
    $resume = aleCall($this->admin, 'post', '/alert-rules/'.$contracts['id'].'/resume');
    $resume->assertOk();
    test()->assertMatchesOpenApi($resume, 'post', '/alert-rules/{id}/resume', 200);

    $patch = aleCall($this->admin, 'patch', '/alert-rules/'.$vacation['id'], ['threshold' => 20, 'severity' => 'critical']);
    $patch->assertOk();
    test()->assertMatchesOpenApi($patch, 'patch', '/alert-rules/{id}', 200);
    expect($patch->json('data.threshold.value'))->toBe(20)->and($patch->json('data.severity'))->toBe('critical');
    TenancyScope::runAs(ALE_TENANT, fn () => expect(app(ParameterResolver::class)->value('vacaciones.alerta_acumulacion_dias'))->toBe(20));
    $bad = aleCall($this->admin, 'patch', '/alert-rules/'.$vacation['id'], ['threshold' => -3]);
    $bad->assertStatus(422);
    test()->assertMatchesOpenApi($bad, 'patch', '/alert-rules/{id}', 422);

    $custom = aleCall($this->admin, 'post', '/alert-rules', ['name' => 'Contratos a 90 días', 'evaluator' => 'contracts_expiring', 'threshold' => [90]]);
    $custom->assertCreated();
    test()->assertMatchesOpenApi($custom, 'post', '/alert-rules', 201);
    expect($custom->json('data.is_system'))->toBeFalse()->and($custom->json('data.threshold.value'))->toBe([90]);
    aleCall($this->admin, 'post', '/alert-rules', ['name' => 'X', 'evaluator' => 'fire_people'])->assertStatus(422);
});

it('detecta el aumento de rotación de un área con los registros de las salidas', function (): void {
    TenancyScope::runAs(ALE_TENANT, function (): void {
        $entity = $this->org['entity'];
        $unit = (string) DB::table('org_units')->where('code', 'OPE')->value('id');
        foreach (['2026-01-20', '2026-02-10', '2026-02-25', '2025-10-01'] as $i => $date) {
            $p = (string) Str::uuid();
            $e = (string) Str::uuid();
            DB::table('people')->insert(['id' => $p, 'tenant_id' => ALE_TENANT, 'first_names' => 'Salida'.$i, 'paternal_surname' => 'Prueba']);
            DB::table('employments')->insert(['id' => $e, 'tenant_id' => ALE_TENANT, 'person_id' => $p, 'legal_entity_id' => $entity, 'employee_code' => 'S'.$i,
                'hire_date' => '2024-01-01', 'termination_date' => $date, 'status' => 'terminated']);
            DB::table('employment_assignments')->insert(['tenant_id' => ALE_TENANT, 'employment_id' => $e, 'org_unit_id' => $unit,
                'job_profile_id' => DB::table('job_profiles')->where('code', 'OPE')->value('id'), 'site_id' => $this->org['site'],
                'manager_employment_id' => $this->org['bossEmployment'], 'valid_from' => '2024-01-01']);
        }
    });
    aleEvaluate($this->admin);
    $alert = collect(aleCall($this->admin, 'get', '/alerts')->json('data'))->firstWhere('rule_key', 'turnover_increase');
    expect($alert)->not->toBeNull()
        ->and($alert['records'])->toHaveCount(3)
        ->and($alert['explanation'])->toContain('Operaciones')->toContain('200')
        ->and($alert['factors']['items'][0]['code'])->toBe('exits_last_90_days');
});

it('exige permiso y módulo contratado', function (): void {
    $res = aleCall($this->employee, 'get', '/alerts');
    $res->assertForbidden();
    test()->assertMatchesOpenApi($res, 'get', '/alerts', 403);
    aleCall($this->employee, 'post', '/alert-rules/evaluate')->assertForbidden();
    aleCall($this->boss, 'post', '/alert-rules', ['name' => 'Nueva', 'evaluator' => 'contracts_expiring'])->assertForbidden();

    IdentityFixtures::disableModule(ALE_TENANT, 'analytics');
    $off = aleCall($this->admin, 'get', '/alerts');
    $off->assertForbidden();
    expect($off->json('error.code'))->toBe('module_not_enabled');
});

it('calcula el riesgo de rotación con factores y pesos visibles, solo con evaluación de impacto aprobada y sin acciones', function (): void {
    $blocked = aleCall($this->admin, 'get', '/analytics/turnover-risk');
    $blocked->assertStatus(409);
    expect($blocked->json('error.code'))->toBe('impact_assessment_required');
    test()->assertMatchesOpenApi($blocked, 'get', '/analytics/turnover-risk', 409);

    TenancyScope::runAs(ALE_TENANT, function (): void {
        DB::table('impact_assessments')->insert(['tenant_id' => ALE_TENANT, 'title' => 'Riesgo de rotación', 'processing_kind' => 'ai_profiling',
            'status' => 'approved', 'related_feature' => 'turnover_risk', 'approved_on' => '2026-03-01']);
        DB::table('employment_compensations')->insert(['tenant_id' => ALE_TENANT, 'employment_id' => $this->org['employment'], 'base_salary' => '2000.00',
            'currency' => 'PEN', 'pay_frequency' => 'monthly', 'salary_basis' => 'monthly', 'change_reason' => 'hire', 'valid_from' => '2024-01-01']);
    });
    $outboxBefore = TenancyScope::runAs(ALE_TENANT, fn (): int => DB::table('outbox_events')->count());
    $res = aleCall($this->admin, 'get', '/analytics/turnover-risk');
    $res->assertOk();
    test()->assertMatchesOpenApi($res, 'get', '/analytics/turnover-risk', 200);
    $row = collect($res->json('data'))->firstWhere('employment_id', $this->org['employment']);
    expect($row['is_estimate'])->toBeTrue()
        ->and($row['factors'])->toHaveCount(5)
        ->and(trim((string) $row['explanation']))->not->toBe('')
        ->and(collect($row['factors'])->firstWhere('code', 'months_without_raise')['value'])->toEqual(1)
        ->and(round(array_sum($res->json('meta.weights')), 0))->toBe(100.0);
    TenancyScope::runAs(ALE_TENANT, function () use ($outboxBefore): void {
        // Sin acciones automáticas: ni eventos ni cambios sobre la persona.
        expect(DB::table('outbox_events')->count())->toBe($outboxBefore)
            ->and(DB::table('attrition_risk_scores')->where('employment_id', $this->org['employment'])->exists())->toBeTrue()
            ->and(DB::table('data_access_logs')->where('entity_type', 'TurnoverRisk')->where('entity_id', $this->org['employment'])->exists())->toBeTrue();
    });
    // Cambiar un peso cambia la composición de forma transparente.
    TenancyScope::runAs(ALE_TENANT, fn () => app(ParameterResolver::class)->set('alertas.rotacion_peso_sin_aumento', 0, 'organization', null, '2026-01-01', 'prueba'));
    $after = aleCall($this->admin, 'get', '/analytics/turnover-risk')->json('meta.weights');
    expect($after['months_without_raise'])->toEqual(0);

    aleCall($this->employee, 'get', '/analytics/turnover-risk')->assertForbidden();
    aleCall($this->stranger, 'get', '/analytics/turnover-risk')->assertStatus(409);
});
