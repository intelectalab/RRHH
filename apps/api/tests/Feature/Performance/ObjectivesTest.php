<?php

/**
 * OKR-1 · Ciclos y objetivos · OKR-2 · Resultados clave y avance · OKR-3 · Alineación · OKR-4 · Seguimiento y tablero.
 *
 * «Hoy» es el lunes 12 de octubre de 2026. Marta (jefa) y Juan (su reporte) trabajan en Operaciones; RRHH abre el ciclo
 * 2026 con actualización cada 14 días y aprobación del jefe para los objetivos individuales.
 */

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

const OKR_TENANT = 'aaaaaaaa-0c4e-4000-8000-00000000000a';
const OKR_OTHER = 'bbbbbbbb-0c4e-4000-8000-00000000000b';

beforeEach(function (): void {
    if (DB::getDriverName() !== 'pgsql') {
        test()->markTestSkipped('Requiere PostgreSQL.');
    }
    $this->travelTo(CarbonImmutable::parse('2026-10-12 15:00:00'));
    TenancyScope::clear();
    F::tenant(OKR_TENANT, 'okr-org');
    F::tenant(OKR_OTHER, 'okr-otra');
    $this->org = F::organization(OKR_TENANT);
    $this->hr = F::user(OKR_TENANT, 'rrhh');
    $this->boss = F::user(OKR_TENANT, 'manager', $this->org['bossPerson']);
    $this->employee = F::user(OKR_TENANT, 'empleado', $this->org['person']);
    $this->emp = $this->org['employment'];
    // Ana: otra colaboradora de la organización, sin relación con Juan.
    $this->anaPerson = TenancyScope::runAs(OKR_TENANT, function (): string {
        $person = (string) Str::uuid();
        DB::table('people')->insert(['id' => $person, 'tenant_id' => OKR_TENANT, 'first_names' => 'Ana', 'paternal_surname' => 'Otra']);
        DB::table('employments')->insert(['tenant_id' => OKR_TENANT, 'person_id' => $person, 'legal_entity_id' => $this->org['entity'], 'employee_code' => 'ANA', 'hire_date' => '2024-01-01', 'status' => 'active']);

        return $person;
    });
    $this->ana = F::user(OKR_TENANT, 'empleado', $this->anaPerson);

    $cycle = okr($this->hr, 'POST', '/goal-cycles', ['name' => 'Objetivos 2026', 'starts_on' => '2026-01-01', 'ends_on' => '2026-12-31', 'definition_ends_on' => '2026-02-15', 'checkin_frequency_days' => 14]);
    $this->assertMatchesOpenApi($cycle, 'post', '/goal-cycles', 201);
    $this->cycle = (string) $cycle->json('data.id');
    okr($this->hr, 'POST', "/goal-cycles/{$this->cycle}/activate")->assertOk();

    // Objetivo corporativo: lo define RRHH y queda activo sin aprobación de jefe.
    $company = okr($this->hr, 'POST', '/objectives', ['goal_cycle_id' => $this->cycle, 'level' => 'company', 'title' => 'Crecer en ventas',
        'key_results' => [['title' => 'Ventas nuevas', 'metric_kind' => 'number', 'start_value' => 0, 'target_value' => 1000000, 'unit' => 'PEN']]])->assertCreated();
    $this->company = (string) $company->json('data.id');
    okr($this->hr, 'POST', "/objectives/{$this->company}/submit")->assertOk()->assertJsonPath('data.status', 'active');
});

afterEach(function (): void {
    TenancyScope::clear();
});

/**
 * @param  array<string, mixed>  $body
 */
function okr($user, string $method, string $path, array $body = []): TestResponse
{
    return F::call($user, (string) $user->tenant_id, $method, $path, $body);
}

/**
 * Objetivo individual de Juan alineado al corporativo, con dos resultados clave.
 */
function okrIndividual(object $t, string $weight, string $title = 'Cerrar cuentas clave'): string
{
    $r = okr($t->employee, 'POST', '/objectives', ['goal_cycle_id' => $t->cycle, 'level' => 'individual', 'parent_goal_id' => $t->company, 'title' => $title, 'weight' => $weight,
        'key_results' => [
            ['title' => 'Cuentas cerradas', 'metric_kind' => 'number', 'start_value' => 0, 'target_value' => 200, 'weight' => 50],
            ['title' => 'Plan de cuentas', 'metric_kind' => 'milestone', 'weight' => 50, 'milestones' => [['title' => 'Mapa'], ['title' => 'Visitas'], ['title' => 'Propuesta'], ['title' => 'Cierre']]],
        ]]);
    $r->assertCreated();

    return (string) $r->json('data.id');
}

test('OKR-1 · el objetivo pertenece a un ciclo y a un nivel; el individual pasa por la aprobación de su jefe', function (): void {
    $first = okrIndividual($this, '60');
    $show = okr($this->employee, 'GET', "/objectives/{$first}");
    $this->assertMatchesOpenApi($show, 'get', '/objectives/{id}', 200);
    expect($show->json('data'))->toMatchArray(['goal_cycle_id' => $this->cycle, 'level' => 'individual', 'owner_employment_id' => $this->emp, 'status' => 'draft', 'parent_goal_id' => $this->company]);

    // RN-OKR-03 · Con pesos, los individuales del ciclo deben sumar 100 para enviarse.
    $bad = okr($this->employee, 'POST', "/objectives/{$first}/submit");
    $this->assertMatchesOpenApi($bad, 'post', '/objectives/{id}/submit', 422);
    expect($bad->json('error.code'))->toBe('weights_not_100');
    okrIndividual($this, '40', 'Mejorar la cobranza');
    $sent = okr($this->employee, 'POST', "/objectives/{$first}/submit");
    $this->assertMatchesOpenApi($sent, 'post', '/objectives/{id}/submit', 200);
    $sent->assertJsonPath('data.status', 'pending_approval');

    // El dueño no aprueba lo suyo; su jefa sí.
    expect(okr($this->employee, 'POST', "/objectives/{$first}/approve")->status())->toBe(403);
    $ok = okr($this->boss, 'POST', "/objectives/{$first}/approve");
    $this->assertMatchesOpenApi($ok, 'post', '/objectives/{id}/approve', 200);
    $ok->assertJsonPath('data.status', 'active');
    expect(TenancyScope::runAs(OKR_TENANT, fn () => OutboxEvent::query()->where('event_type', 'objective.approved.v1')->where('aggregate_id', $first)->count()))->toBe(1);

    // Transición inválida (regla 3): aprobar uno ya activo.
    $again = okr($this->boss, 'POST', "/objectives/{$first}/approve");
    $this->assertMatchesOpenApi($again, 'post', '/objectives/{id}/approve', 409);
    expect($again->json('error.code'))->toBe('invalid_transition');
    // El estado no se cambia por PATCH: se ignora.
    okr($this->employee, 'PATCH', "/objectives/{$first}", ['status' => 'closed', 'description' => 'Con foco en Lima'])->assertOk()->assertJsonPath('data.status', 'active');

    // El colaborador no crea objetivos corporativos; los datos inválidos responden 422.
    expect(okr($this->employee, 'POST', '/objectives', ['goal_cycle_id' => $this->cycle, 'level' => 'company', 'title' => 'Otro'])->status())->toBe(403);
    $invalid = okr($this->employee, 'POST', '/objectives', ['goal_cycle_id' => $this->cycle, 'level' => 'planet', 'title' => 'x']);
    $this->assertMatchesOpenApi($invalid, 'post', '/objectives', 422);

    // Devolver exige comentario y vuelve a borrador.
    $third = okrIndividual($this, '0', 'Tercer objetivo');
    TenancyScope::runAs(OKR_TENANT, fn () => DB::table('goals')->where('id', $third)->update(['status' => 'pending_approval']));
    okr($this->boss, 'POST', "/objectives/{$third}/return", [])->assertStatus(422);
    okr($this->boss, 'POST', "/objectives/{$third}/return", ['reason' => 'Falta una meta medible'])->assertOk()->assertJsonPath('data.status', 'draft')->assertJsonPath('data.return_reason', 'Falta una meta medible');

    // Aislamiento y módulo apagado.
    expect(okr(F::user(OKR_OTHER, 'admin_empresa'), 'GET', "/objectives/{$first}")->status())->toBe(404);
    IdentityFixtures::disableModule(OKR_TENANT, 'performance');
    $off = okr($this->employee, 'GET', '/objectives');
    $this->assertMatchesOpenApi($off, 'get', '/objectives', 403);
    expect($off->json('error.code'))->toBe('module_not_enabled');
});

test('OKR-2 · el avance se deriva de los resultados clave y cada actualización queda en el historial', function (): void {
    $goal = okrIndividual($this, '100');
    okr($this->employee, 'POST', "/objectives/{$goal}/submit")->assertOk();
    okr($this->boss, 'POST', "/objectives/{$goal}/approve")->assertOk();
    $krs = okr($this->employee, 'GET', "/objectives/{$goal}")->json('data.key_results');

    $c1 = okr($this->employee, 'POST', "/objectives/{$goal}/check-ins", ['key_result_id' => $krs[0]['id'], 'value' => 50, 'confidence' => 'high', 'comment' => 'Primer mes', 'evidence_url' => 'https://drive.example.com/reporte']);
    $this->assertMatchesOpenApi($c1, 'post', '/objectives/{id}/check-ins', 201);
    $c2 = okr($this->employee, 'POST', "/objectives/{$goal}/check-ins", ['key_result_id' => $krs[1]['id'], 'confidence' => 'medium',
        'milestones' => [['title' => 'Mapa', 'done' => true], ['title' => 'Visitas', 'done' => true], ['title' => 'Propuesta', 'done' => false], ['title' => 'Cierre', 'done' => false]]])->assertCreated();
    // 25 % y 50 % con pesos iguales → 37,5 %.
    expect($c2->json('data.objective.progress_pct'))->toBe('37.50')
        ->and($c2->json('data.objective.key_results.0.progress_pct'))->toBe('25.00')
        ->and($c2->json('data.objective.last_checkin_on'))->toBe('2026-10-12');
    $history = okr($this->employee, 'GET', "/objectives/{$goal}/check-ins");
    $this->assertMatchesOpenApi($history, 'get', '/objectives/{id}/check-ins', 200);
    expect($history->json('data'))->toHaveCount(2)
        ->and(collect($history->json('data'))->firstWhere('key_result_id', $krs[0]['id'])['evidence_url'])->toBe('https://drive.example.com/reporte');

    // Confianza baja: el sistema lo marca en riesgo y avisa a la jefa.
    okr($this->employee, 'POST', "/objectives/{$goal}/check-ins", ['key_result_id' => $krs[0]['id'], 'value' => 60, 'confidence' => 'low', 'comment' => 'Se cayó un cliente'])
        ->assertCreated()->assertJsonPath('data.objective.status', 'at_risk');
    expect(TenancyScope::runAs(OKR_TENANT, fn () => OutboxEvent::query()->where('event_type', 'objective.at_risk.v1')->count()))->toBe(1);

    // RN-OKR-04 · Cambiar la meta de uno aprobado vuelve a aprobación y queda en el historial.
    $changed = okr($this->employee, 'POST', "/objectives/{$goal}/change-target", ['reason' => 'Se redujo el mercado', 'key_results' => [['id' => $krs[0]['id'], 'target_value' => 120]]]);
    $this->assertMatchesOpenApi($changed, 'post', '/objectives/{id}/change-target', 200);
    expect($changed->json('data.status'))->toBe('pending_approval')
        ->and($changed->json('data.revision'))->toBe(2)
        ->and($changed->json('data.revisions.0.previous.key_results.0.target_value'))->toBe('200')
        ->and($changed->json('data.key_results.0.progress_pct'))->toBe('50.00');
    // La meta de uno enviado no se cambia por PATCH.
    okr($this->employee, 'PATCH', "/objectives/{$goal}", ['weight' => 50])->assertStatus(409);

    // RN-OKR-05 · Con el ciclo cerrado ya no se registran avances.
    okr($this->boss, 'POST', "/objectives/{$goal}/approve")->assertOk();
    $close = okr($this->hr, 'POST', "/goal-cycles/{$this->cycle}/close");
    $this->assertMatchesOpenApi($close, 'post', '/goal-cycles/{id}/close', 200);
    $late = okr($this->employee, 'POST', "/objectives/{$goal}/check-ins", ['key_result_id' => $krs[0]['id'], 'value' => 90]);
    $this->assertMatchesOpenApi($late, 'post', '/objectives/{id}/check-ins', 409);
    expect(okr($this->employee, 'GET', "/objectives/{$goal}")->json('data'))->toMatchArray(['status' => 'closed', 'final_score' => '50']);
    // Otra organización no registra avance en este objetivo.
    expect(okr(F::user(OKR_OTHER, 'admin_empresa'), 'POST', "/objectives/{$goal}/check-ins", ['key_result_id' => $krs[0]['id'], 'value' => 1])->status())->toBe(404);
});

test('OKR-3 · el árbol muestra cómo los individuales aportan a los corporativos y señala los sin alinear', function (): void {
    $aligned = okrIndividual($this, '100');
    $unit = okr($this->hr, 'POST', '/objectives', ['goal_cycle_id' => $this->cycle, 'level' => 'org_unit', 'org_unit_id' => DB::table('org_units')->where('tenant_id', OKR_TENANT)->value('id'), 'title' => 'Reducir mermas',
        'key_results' => [['title' => 'Merma', 'start_value' => 10, 'target_value' => 4]]])->assertCreated()->json('data.id');

    $tree = okr($this->hr, 'GET', "/objectives-tree?cycle_id={$this->cycle}");
    $this->assertMatchesOpenApi($tree, 'get', '/objectives-tree', 200);
    $root = collect($tree->json('data'))->firstWhere('id', $this->company);
    expect($root['children'][0]['id'])->toBe($aligned)
        ->and(collect($tree->json('meta.unaligned'))->pluck('id')->all())->toBe([$unit]);

    // Alinear el de unidad al corporativo lo saca de la lista; no se puede alinear a sí mismo.
    okr($this->hr, 'PATCH', "/objectives/{$unit}", ['parent_goal_id' => $unit])->assertStatus(422);
    okr($this->hr, 'PATCH', "/objectives/{$unit}", ['parent_goal_id' => $this->company])->assertOk();
    expect(okr($this->hr, 'GET', "/objectives-tree?cycle_id={$this->cycle}")->json('meta.unaligned'))->toBe([]);
    okr($this->hr, 'GET', '/objectives-tree')->assertStatus(422);

    // RN-OKR-07 · Un objetivo privado de Juan no lo ve Ana; sí su jefa y RRHH.
    $private = okr($this->employee, 'POST', '/objectives', ['goal_cycle_id' => $this->cycle, 'level' => 'individual', 'title' => 'Plan de carrera', 'visibility' => 'private', 'weight' => 0,
        'key_results' => [['title' => 'Curso', 'metric_kind' => 'boolean']]])->assertCreated()->json('data.id');
    expect(okr($this->ana, 'GET', "/objectives/{$private}")->status())->toBe(404)
        ->and(okr($this->boss, 'GET', "/objectives/{$private}")->status())->toBe(200)
        ->and(okr($this->hr, 'GET', "/objectives/{$private}")->status())->toBe(200)
        ->and(collect(okr($this->ana, 'GET', '/objectives')->json('data'))->pluck('id')->all())->not->toContain($private)
        ->and(collect(okr($this->ana, 'GET', '/objectives')->json('data'))->pluck('id')->all())->toContain($this->company);
});

test('OKR-4 · los objetivos sin actualización reciente se resaltan y el colaborador los ve en su inicio', function (): void {
    $goal = okrIndividual($this, '100');
    okr($this->employee, 'POST', "/objectives/{$goal}/submit")->assertOk();
    okr($this->boss, 'POST', "/objectives/{$goal}/approve")->assertOk();
    $kr = okr($this->employee, 'GET', "/objectives/{$goal}")->json('data.key_results.0.id');
    okr($this->employee, 'POST', "/objectives/{$goal}/check-ins", ['key_result_id' => $kr, 'value' => 20, 'confidence' => 'high'])->assertCreated();

    $board = okr($this->hr, 'GET', "/objectives-dashboard?cycle_id={$this->cycle}");
    $this->assertMatchesOpenApi($board, 'get', '/objectives-dashboard', 200);
    expect($board->json('meta.totals.stale'))->toBe(0);

    // 20 días después, sin actualizar (frecuencia 14).
    $this->travelTo(CarbonImmutable::parse('2026-11-01 09:00:00'));
    $board = okr($this->hr, 'GET', "/objectives-dashboard?cycle_id={$this->cycle}")->assertOk();
    $unit = collect($board->json('data'))->firstWhere('org_unit_name', 'Operaciones');
    expect($unit['stale'])->toBe(1)
        ->and(collect($board->json('meta.stale'))->pluck('id')->all())->toContain($goal)
        ->and(collect(okr($this->employee, 'GET', '/objectives?filter[stale]=1')->json('data'))->pluck('id')->all())->toContain($goal);
    $mine = okr($this->employee, 'GET', '/me/objectives');
    $this->assertMatchesOpenApi($mine, 'get', '/me/objectives', 200);
    expect($mine->json('data.0'))->toMatchArray(['id' => $goal, 'stale' => true]);

    // Inicio del portal: tarjeta «objectives».
    $card = collect(okr($this->employee, 'GET', '/me/home')->json('data.cards'))->firstWhere('key', 'objectives');
    expect($card['href'])->toBe('/mi/objetivos')
        ->and($card['data']['stale'])->toBe(1)
        ->and($card['data']['items'][0]['id'])->toBe($goal);

    // RN-OKR-06 · Recordatorio diario: uno por intervalo.
    Artisan::call('objectives:remind-stale', ['--date' => '2026-11-01']);
    Artisan::call('objectives:remind-stale', ['--date' => '2026-11-02']);
    expect(TenancyScope::runAs(OKR_TENANT, fn () => OutboxEvent::query()->where('event_type', 'objective.stale.v1')->where('aggregate_id', $goal)->count()))->toBe(1);
    // Una actualización lo saca de «sin actualizar».
    okr($this->employee, 'POST', "/objectives/{$goal}/check-ins", ['key_result_id' => $kr, 'value' => 40])->assertCreated()->assertJsonPath('data.objective.stale', false);
});
