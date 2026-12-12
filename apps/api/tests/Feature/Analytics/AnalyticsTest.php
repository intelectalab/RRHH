<?php

/**
 * ANA-1 a ANA-6 · Capa analítica, catálogo de indicadores, tablero ejecutivo, filtros, tableros por rol y diversidad.
 *
 * «Hoy» es el viernes 11 de diciembre de 2026 y el periodo por defecto va de enero a diciembre de 2026.
 * Dotación conocida (trabajadores):
 *  - Marta (jefa, Operaciones) y Juan (su reporte), desde 2024-01-01; Luis reporta a Juan desde 2025-01-01.
 *  - Ana, en Operaciones Norte (hija de Operaciones), reporta a Marta desde 2026-03-15.
 *  - Pedro ingresó el 2025-06-01 y cesó el 2026-05-31.
 *  - Sofía es practicante desde 2026-02-01 (se reporta aparte, RN-ANA-08).
 * Cierres del periodo (dic-2025 a dic-2026, 13 fotos): 4,4,4,5,5,5,4,4,4,4,4,4,4 → dotación promedio 55/13.
 */

use App\Modules\Analytics\Application\AnalyticsLoader;
use App\Modules\Analytics\Infrastructure\Subscribers\RefreshEmploymentFacts;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Shared\Features\FeatureFlags;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\Models\OutboxEvent;
use App\Shared\Settings\ParameterResolver;
use App\Shared\Tenancy\TenancyScope;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\AttendanceFixtures as F;
use Tests\Support\IdentityFixtures;

uses(DatabaseTransactions::class);

const ANA_TENANT = 'aaaaaaaa-a7a1-4000-8000-00000000000a';
const ANA_OTHER = 'bbbbbbbb-a7a1-4000-8000-00000000000b';

beforeEach(function (): void {
    if (DB::getDriverName() !== 'pgsql') {
        test()->markTestSkipped('Requiere PostgreSQL.');
    }
    $this->travelTo(CarbonImmutable::parse('2026-12-11 10:00:00'));
    $this->freezeSecond();
    TenancyScope::clear();
    F::tenant(ANA_TENANT, 'ana-org');
    F::tenant(ANA_OTHER, 'ana-otra');
    $this->org = F::organization(ANA_TENANT);
    $this->seed = TenancyScope::runAs(ANA_TENANT, fn (): array => anaSeed($this->org));
    $this->hr = F::user(ANA_TENANT, 'rrhh');
    $this->admin = F::user(ANA_TENANT, 'admin_empresa');
    $this->payroll = F::user(ANA_TENANT, 'payroll');
    $this->boss = F::user(ANA_TENANT, 'manager', $this->org['bossPerson']);
    $this->employee = F::user(ANA_TENANT, 'empleado', $this->org['person']);
    $this->stranger = F::user(ANA_OTHER, 'rrhh');
});

/**
 * @param  array<string, string>  $org
 * @return array<string, string>
 */
function anaSeed(array $org): array
{
    $tenant = ANA_TENANT;
    $unit = (string) DB::table('employment_assignments')->where('employment_id', $org['employment'])->value('org_unit_id');
    $profile = (string) DB::table('employment_assignments')->where('employment_id', $org['employment'])->value('job_profile_id');
    $north = (string) Str::uuid();
    DB::table('org_units')->insert(['id' => $north, 'tenant_id' => $tenant, 'code' => 'OPN', 'name' => 'Operaciones Norte', 'parent_id' => $unit]);
    $mk = function (string $name, string $hire, ?string $manager, string $unitId, string $kind = 'employee', ?string $termination = null, ?string $sex = null) use ($tenant, $org, $profile): string {
        $person = (string) Str::uuid();
        $employment = (string) Str::uuid();
        DB::table('people')->insert(['id' => $person, 'tenant_id' => $tenant, 'first_names' => $name, 'paternal_surname' => 'Prueba', 'sex' => $sex]);
        DB::table('employments')->insert(['id' => $employment, 'tenant_id' => $tenant, 'person_id' => $person, 'legal_entity_id' => $org['entity'],
            'employee_code' => strtoupper($name), 'hire_date' => $hire, 'kind' => $kind, 'termination_date' => $termination, 'status' => $termination === null ? 'active' : 'terminated']);
        DB::table('employment_assignments')->insert(['tenant_id' => $tenant, 'employment_id' => $employment, 'job_profile_id' => $profile,
            'org_unit_id' => $unitId, 'site_id' => $org['site'], 'manager_employment_id' => $manager, 'valid_from' => $hire, 'valid_to' => $termination]);

        return $employment;
    };
    $luis = $mk('Luis', '2025-01-01', $org['employment'], $unit, 'employee', null, 'male');
    $ana = $mk('Ana', '2026-03-15', $org['bossEmployment'], $north, 'employee', null, 'female');
    $pedro = $mk('Pedro', '2025-06-01', $org['bossEmployment'], $unit, 'employee', '2026-05-31', 'male');
    $mk('Sofia', '2026-02-01', $org['bossEmployment'], $unit, 'intern', null, 'female');
    DB::table('people')->where('id', $org['bossPerson'])->update(['sex' => 'female']);
    DB::table('people')->where('id', $org['person'])->update(['sex' => 'male']);
    foreach ([[$org['bossEmployment'], '5000.00', '2024-01-01'], [$org['employment'], '2000.00', '2024-01-01'], [$luis, '2200.00', '2025-01-01'], [$ana, '2500.00', '2026-03-15'], [$pedro, '1800.00', '2025-06-01']] as [$e, $amount, $from]) {
        DB::table('employment_compensations')->insert(['tenant_id' => $tenant, 'employment_id' => $e, 'base_salary' => $amount, 'currency' => 'PEN', 'valid_from' => $from]);
    }
    DB::table('personnel_actions')->insert(['tenant_id' => $tenant, 'employment_id' => $org['employment'], 'kind' => 'promotion', 'effective_on' => '2026-07-01', 'status' => 'applied']);
    $type = (string) Str::uuid();
    DB::table('absence_types')->insert(['id' => $type, 'tenant_id' => $tenant, 'code' => 'ANA_PER', 'name' => 'Permiso personal', 'category' => 'personal']);
    DB::table('absence_requests')->insert(['tenant_id' => $tenant, 'employment_id' => $org['employment'], 'absence_type_id' => $type, 'starts_at' => '2026-04-10 05:00:00+00',
        'ends_at' => '2026-04-12 05:00:00+00', 'days' => 2, 'status' => 'approved']);
    DB::table('job_requisitions')->insert(['tenant_id' => $tenant, 'code' => 'VAC-1', 'title' => 'Analista', 'legal_entity_id' => $org['entity'], 'org_unit_id' => $unit,
        'status' => 'filled', 'opened_at' => '2026-02-01 15:00:00+00', 'closed_at' => '2026-03-03 15:00:00+00']);
    DB::table('job_requisitions')->insert(['tenant_id' => $tenant, 'code' => 'VAC-2', 'title' => 'Operario', 'legal_entity_id' => $org['entity'], 'org_unit_id' => $unit,
        'status' => 'open', 'opened_at' => '2026-11-01 15:00:00+00']);

    return ['luis' => $luis, 'ana' => $ana, 'pedro' => $pedro, 'north' => $north, 'unit' => $unit];
}

function anaCall(?object $user, string $method, string $path, array $body = [], string $tenant = ANA_TENANT): TestResponse
{
    /** @var User|null $user */
    return F::call($user, $tenant, $method, $path, $body);
}

/**
 * @return array<string, mixed>
 */
function anaKpi(TestResponse $r, string $code): array
{
    foreach ((array) $r->json('data.kpis') as $k) {
        if (($k['code'] ?? null) === $code) {
            return $k;
        }
    }
    throw new RuntimeException("KPI {$code} ausente");
}

test('ANA-1 · la primera consulta carga la capa analítica, registra la carga y aplica RLS', function (): void {
    $r = anaCall($this->hr, 'GET', '/analytics/executive');
    $this->assertMatchesOpenApi($r, 'GET', '/analytics/executive', 200);
    expect($r->json('data.load.status'))->toBe('succeeded')->and($r->json('data.load.trigger'))->toBe('on_demand');

    $runs = anaCall($this->hr, 'GET', '/analytics/load-runs');
    $this->assertMatchesOpenApi($runs, 'GET', '/analytics/load-runs', 200);
    expect($runs->json('data.0.mode'))->toBe('full')->and($runs->json('data.0.rows_written'))->toBeGreaterThan(0);

    // RLS: la otra organización no ve los hechos de esta.
    expect(TenancyScope::runAs(ANA_OTHER, fn () => DB::table('analytics_headcount_facts')->count()))->toBe(0)
        ->and(TenancyScope::runAs(ANA_TENANT, fn () => DB::table('analytics_headcount_facts')->count()))->toBeGreaterThan(0);

    // Recarga manual (queda con su hora y resultado).
    $refresh = anaCall($this->hr, 'POST', '/analytics/refresh');
    $this->assertMatchesOpenApi($refresh, 'POST', '/analytics/refresh', 200);
    expect($refresh->json('data.trigger'))->toBe('manual')->and($refresh->json('data.status'))->toBe('succeeded');
});

test('ANA-2 · las fórmulas dan los valores esperados sobre datos conocidos', function (): void {
    $r = anaCall($this->admin, 'POST', '/analytics/query', ['metrics' => ['headcount', 'average_headcount', 'hires', 'terminations', 'turnover_rate', 'trainees_headcount',
        'promotions', 'internal_mobility_rate', 'absence_days', 'avg_tenure_years', 'open_requisitions', 'requisitions_filled', 'time_to_fill_days'], 'compare' => true]);
    $this->assertMatchesOpenApi($r, 'POST', '/analytics/query', 200);
    $v = collect($r->json('data.metrics'))->keyBy('code');
    expect($v['headcount']['value'])->toBe(4)
        ->and($v['average_headcount']['value'])->toEqualWithDelta(55 / 13, 0.01)
        ->and($v['hires']['value'])->toBe(1)
        ->and($v['terminations']['value'])->toBe(1)
        ->and($v['turnover_rate']['value'])->toEqualWithDelta(round(1 * 100 / (55 / 13), 2), 0.01)
        ->and($v['trainees_headcount']['value'])->toBe(1)
        ->and($v['promotions']['value'])->toBe(1)
        ->and($v['internal_mobility_rate']['value'])->toEqualWithDelta(round(100 / (55 / 13), 2), 0.01)
        ->and($v['absence_days']['value'])->toEqualWithDelta(2.0, 0.001)
        ->and($v['avg_tenure_years']['value'])->toEqualWithDelta(round(((1075 * 2) + 709 + 271) / 4 / 365.25, 2), 0.01)
        ->and($v['open_requisitions']['value'])->toBe(1)
        ->and($v['requisitions_filled']['value'])->toBe(1)
        ->and($v['time_to_fill_days']['value'])->toEqualWithDelta(30.0, 0.01)
        // Cada indicador publica su fórmula única (RN-ANA-04).
        ->and($v['turnover_rate']['formula'])->toContain('dotación promedio');
    // Periodo anterior (enero a diciembre de 2025): una alta (Pedro) y ninguna baja.
    expect($v['hires']['previous_value'])->toBe(2)->and($v['terminations']['previous_value'])->toBe(0);
});

test('ANA-2 · RN-ANA-07 · un indicador de un módulo no contratado no aparece', function (): void {
    $r = anaCall($this->admin, 'GET', '/analytics/metrics');
    $this->assertMatchesOpenApi($r, 'GET', '/analytics/metrics', 200);
    expect(collect($r->json('data'))->pluck('code'))->toContain('open_requisitions', 'labor_cost');

    IdentityFixtures::disableModule(ANA_TENANT, 'recruiting');
    $codes = collect(anaCall($this->admin, 'GET', '/analytics/metrics')->json('data'))->pluck('code');
    expect($codes)->not->toContain('open_requisitions')->and($codes)->not->toContain('time_to_fill_days')->and($codes)->toContain('headcount');

    $q = anaCall($this->admin, 'POST', '/analytics/query', ['metrics' => ['open_requisitions']]);
    $this->assertMatchesOpenApi($q, 'POST', '/analytics/query', 422);
});

test('ANA-2 · RN-ANA-02 · los indicadores sensibles exigen su permiso', function (): void {
    $hr = collect(anaCall($this->hr, 'GET', '/analytics/metrics')->json('data'))->pluck('code');
    expect($hr)->not->toContain('labor_cost')->and($hr)->not->toContain('salary_distribution')->and($hr)->toContain('diversity_sex');
    $payroll = collect(anaCall($this->payroll, 'GET', '/analytics/metrics')->json('data'))->pluck('code');
    expect($payroll)->toContain('labor_cost', 'salary_distribution')->and($payroll)->not->toContain('diversity_sex');
    $q = anaCall($this->hr, 'POST', '/analytics/query', ['metrics' => ['labor_cost']]);
    $this->assertMatchesOpenApi($q, 'POST', '/analytics/query', 422);
});

test('ANA-3 · tablero ejecutivo con tendencia, comparación y desglose según permiso', function (): void {
    $r = anaCall($this->hr, 'GET', '/analytics/executive');
    expect(anaKpi($r, 'headcount')['value'])->toBe(4)
        ->and(anaKpi($r, 'headcount')['trend'])->toHaveCount(12)
        ->and(anaKpi($r, 'headcount')['trend'][2])->toBe(['month' => '2026-03', 'value' => 5])
        ->and(anaKpi($r, 'terminations')['delta']['absolute'])->toEqual(1)
        ->and(collect($r->json('data.kpis'))->pluck('code'))->not->toContain('labor_cost');

    $drill = anaCall($this->hr, 'POST', '/analytics/drill-down', ['metric' => 'terminations']);
    $this->assertMatchesOpenApi($drill, 'POST', '/analytics/drill-down', 200);
    expect(collect($drill->json('data.rows'))->pluck('employee_code')->all())->toBe(['PEDRO']);

    // El manager ve indicadores, pero no el listado de personas (sin analytics.metrics.drill_down).
    $this->assertMatchesOpenApi(anaCall($this->boss, 'POST', '/analytics/drill-down', ['metric' => 'terminations']), 'POST', '/analytics/drill-down', 403);
    // Un indicador sensible solo se muestra agregado.
    $agg = anaCall($this->admin, 'POST', '/analytics/drill-down', ['metric' => 'salary_distribution']);
    $this->assertMatchesOpenApi($agg, 'POST', '/analytics/drill-down', 422);
});

test('ANA-3 · RN-ANA-01 · el manager solo ve a su equipo (directo e indirecto)', function (): void {
    $r = anaCall($this->boss, 'GET', '/analytics/executive');
    $this->assertMatchesOpenApi($r, 'GET', '/analytics/executive', 200);
    // Juan, Luis (vía Juan) y Ana; Pedro cuenta como baja porque estaba en el equipo al inicio del periodo.
    expect(anaKpi($r, 'headcount')['value'])->toBe(3)->and(anaKpi($r, 'terminations')['value'])->toBe(1);
});

test('ANA-4 · filtros combinables, jefe con subordinados indirectos, unidad con descendientes y segmentos', function (): void {
    $byManager = anaCall($this->hr, 'POST', '/analytics/query', ['metrics' => ['headcount'], 'filters' => ['manager_employment_id' => $this->org['bossEmployment']]]);
    expect($byManager->json('data.metrics.0.value'))->toBe(3);
    $byJuan = anaCall($this->hr, 'POST', '/analytics/query', ['metrics' => ['headcount'], 'filters' => ['manager_employment_id' => $this->org['employment']]]);
    expect($byJuan->json('data.metrics.0.value'))->toBe(1);
    $unit = anaCall($this->hr, 'POST', '/analytics/query', ['metrics' => ['headcount'], 'filters' => ['org_unit_id' => $this->seed['unit'], 'site_id' => $this->org['site']]]);
    expect($unit->json('data.metrics.0.value'))->toBe(4);
    $north = anaCall($this->hr, 'POST', '/analytics/query', ['metrics' => ['headcount'], 'filters' => ['org_unit_id' => $this->seed['north']]]);
    expect($north->json('data.metrics.0.value'))->toBe(1);

    $seg = anaCall($this->hr, 'POST', '/analytics/query', ['metrics' => ['headcount'], 'group_by' => 'org_unit']);
    $segments = collect($seg->json('data.metrics.0.segments'))->pluck('value', 'label');
    expect($segments['Operaciones'])->toBe(3)->and($segments['Operaciones Norte'])->toBe(1);

    $opts = anaCall($this->hr, 'GET', '/analytics/filters');
    $this->assertMatchesOpenApi($opts, 'GET', '/analytics/filters', 200);
    expect(collect($opts->json('data.managers'))->pluck('id'))->toContain($this->org['bossEmployment'], $this->org['employment']);

    // Guardar la combinación como vista.
    $view = anaCall($this->hr, 'POST', '/analytics/views', ['name' => 'Operaciones 2026', 'filters' => ['from' => '2026-01', 'to' => '2026-12', 'org_unit_id' => $this->seed['unit'], 'group_by' => 'site']]);
    $this->assertMatchesOpenApi($view, 'POST', '/analytics/views', 201);
    expect($view->json('data.filters.org_unit_id'))->toBe($this->seed['unit'])->and($view->json('data.filters.group_by'))->toBe('site');
    $list = anaCall($this->hr, 'GET', '/analytics/views');
    $this->assertMatchesOpenApi($list, 'GET', '/analytics/views', 200);
    expect($list->json('data'))->toHaveCount(1);
    // Otra persona (y otra organización) no la borra.
    $this->assertMatchesOpenApi(anaCall($this->admin, 'DELETE', '/analytics/views/'.$view->json('data.id')), 'DELETE', '/analytics/views/{id}', 404);
    $this->assertMatchesOpenApi(anaCall($this->stranger, 'DELETE', '/analytics/views/'.$view->json('data.id'), [], ANA_OTHER), 'DELETE', '/analytics/views/{id}', 404);
    $this->assertMatchesOpenApi(anaCall($this->hr, 'DELETE', '/analytics/views/'.$view->json('data.id')), 'DELETE', '/analytics/views/{id}', 200);
});

test('ANA-4 · 422 con periodo o filtros inválidos', function (): void {
    $this->assertMatchesOpenApi(anaCall($this->hr, 'GET', '/analytics/executive?from=2026-13'), 'GET', '/analytics/executive', 422);
    $this->assertMatchesOpenApi(anaCall($this->hr, 'GET', '/analytics/executive?to=2027-01'), 'GET', '/analytics/executive', 422);
    $this->assertMatchesOpenApi(anaCall($this->hr, 'POST', '/analytics/query', ['metrics' => ['headcount'], 'group_by' => 'color']), 'POST', '/analytics/query', 422);
    $this->assertMatchesOpenApi(anaCall($this->hr, 'POST', '/analytics/views', ['name' => '']), 'POST', '/analytics/views', 422);
});

test('ANA-6 · RN-ANA-03 · ningún grupo menor al mínimo se muestra', function (): void {
    // Mínimo por defecto 5: con 4 trabajadores la distribución salarial y la diversidad se ocultan.
    $r = anaCall($this->admin, 'POST', '/analytics/query', ['metrics' => ['salary_distribution', 'diversity_sex']]);
    $v = collect($r->json('data.metrics'))->keyBy('code');
    expect($v['salary_distribution']['suppressed'])->toBeTrue()->and($v['salary_distribution']['value'])->toBeNull()
        ->and($v['diversity_sex']['suppressed'])->toBeTrue();

    TenancyScope::runAs(ANA_TENANT, fn () => app(ParameterResolver::class)->set('analitica.tamano_minimo_segmento', 2, 'organization', null, null, 'prueba'));
    $r = anaCall($this->admin, 'POST', '/analytics/query', ['metrics' => ['salary_distribution', 'diversity_sex']]);
    $v = collect($r->json('data.metrics'))->keyBy('code');
    expect($v['salary_distribution']['value'][0])->toMatchArray(['currency' => 'PEN', 'median' => '2350.00', 'population' => 4])
        ->and(collect($v['diversity_sex']['value'])->pluck('value', 'key')->all())->toBe(['female' => 2, 'male' => 2]);

    // Por segmento: Operaciones Norte tiene una sola persona → se agrupa en «otros» y, como no llega al mínimo, se oculta.
    $seg = anaCall($this->admin, 'POST', '/analytics/query', ['metrics' => ['salary_distribution'], 'group_by' => 'org_unit']);
    $segments = collect($seg->json('data.metrics.0.segments'));
    expect($segments->firstWhere('label', 'Operaciones Norte'))->toBeNull()
        ->and($segments->firstWhere('key', null)['suppressed'])->toBeTrue()
        ->and($segments->firstWhere('label', 'Operaciones')['population'])->toBe(3);

    // El cálculo de un indicador sensible queda en el registro de accesos (regla 7).
    expect(TenancyScope::runAs(ANA_TENANT, fn () => DB::table('data_access_logs')->where('entity_type', 'metric')->where('user_id', $this->admin->id)->count()))->toBeGreaterThan(0);
});

test('ANA-6 · RN-ANA-06 · los indicadores de diversidad se desactivan por país', function (): void {
    expect(collect(anaCall($this->admin, 'GET', '/analytics/metrics')->json('data'))->pluck('code'))->toContain('diversity_sex');
    // La regla de país de la bandera se apaga para la organización (prevalece sobre la regla de país).
    TenancyScope::runAs(ANA_TENANT, fn () => DB::table('tenant_feature_flags')->insert(['tenant_id' => ANA_TENANT, 'feature_flag_code' => 'analytics_diversity', 'enabled' => false]));
    app(FeatureFlags::class)->bumpVersion();
    expect(collect(anaCall($this->admin, 'GET', '/analytics/metrics')->json('data'))->pluck('code'))->not->toContain('diversity_sex');
});

test('ANA-5 · plantillas por rol y widget sensible solo con su permiso', function (): void {
    $hrDefault = anaCall($this->hr, 'GET', '/analytics/default-dashboard');
    $this->assertMatchesOpenApi($hrDefault, 'GET', '/analytics/default-dashboard', 200);
    expect($hrDefault->json('data.role_code'))->toBe('rrhh');
    expect(anaCall($this->boss, 'GET', '/analytics/default-dashboard')->json('data.role_code'))->toBe('manager')
        ->and(anaCall($this->payroll, 'GET', '/analytics/default-dashboard')->json('data.role_code'))->toBe('payroll')
        ->and(anaCall($this->admin, 'GET', '/analytics/default-dashboard')->json('data.role_code'))->toBe('admin_empresa');
    $tpl = anaCall($this->hr, 'GET', '/analytics/dashboard-templates');
    $this->assertMatchesOpenApi($tpl, 'GET', '/analytics/dashboard-templates', 200);

    // RRHH no puede agregar un widget de costo laboral.
    $bad = anaCall($this->hr, 'POST', '/dashboards', ['name' => 'Mi tablero', 'widgets' => [['kind' => 'kpi', 'metric_code' => 'labor_cost']]]);
    $this->assertMatchesOpenApi($bad, 'POST', '/dashboards', 422);

    // Dirección sí; lo comparte y RRHH lo ve sin ese widget.
    $ok = anaCall($this->admin, 'POST', '/dashboards', ['name' => 'Costos', 'is_shared' => true, 'widgets' => [
        ['kind' => 'kpi', 'metric_code' => 'labor_cost', 'grid_position' => ['x' => 0, 'y' => 0, 'w' => 4, 'h' => 2]],
        ['kind' => 'chart', 'metric_code' => 'headcount', 'grid_position' => ['x' => 4, 'y' => 0, 'w' => 8, 'h' => 3]],
    ]]);
    $this->assertMatchesOpenApi($ok, 'POST', '/dashboards', 201);
    $id = $ok->json('data.id');
    $render = anaCall($this->hr, 'GET', "/dashboards/{$id}/render");
    $this->assertMatchesOpenApi($render, 'GET', '/dashboards/{id}/render', 200);
    expect($render->json('data.widgets'))->toHaveCount(1)->and($render->json('data.omitted_widgets'))->toBe(1)
        ->and($render->json('data.widgets.0.data.trend'))->toHaveCount(12);

    // Solo el dueño lo edita (mover y redimensionar widgets).
    $this->assertMatchesOpenApi(anaCall($this->hr, 'PATCH', "/dashboards/{$id}", ['name' => 'Otro']), 'PATCH', '/dashboards/{id}', 403);
    $moved = anaCall($this->admin, 'PATCH', "/dashboards/{$id}", ['widgets' => [['kind' => 'chart', 'metric_code' => 'headcount', 'grid_position' => ['x' => 0, 'y' => 0, 'w' => 12, 'h' => 4]]], 'is_default' => true]);
    $this->assertMatchesOpenApi($moved, 'PATCH', '/dashboards/{id}', 200);
    expect($moved->json('data.widgets.0.grid_position.w'))->toBe(12)->and($moved->json('data.is_default'))->toBeTrue();
    // Su tablero por defecto pasa a ser el propio.
    expect(anaCall($this->admin, 'GET', '/analytics/default-dashboard')->json('data.id'))->toBe($id);
    $this->assertMatchesOpenApi(anaCall($this->admin, 'GET', '/dashboards'), 'GET', '/dashboards', 200);
    $this->assertMatchesOpenApi(anaCall($this->admin, 'GET', "/dashboards/{$id}"), 'GET', '/dashboards/{id}', 200);
    // Otra organización no lo encuentra.
    $this->assertMatchesOpenApi(anaCall($this->stranger, 'GET', "/dashboards/{$id}", [], ANA_OTHER), 'GET', '/dashboards/{id}', 404);
    $grid = anaCall($this->admin, 'PATCH', "/dashboards/{$id}", ['widgets' => [['kind' => 'kpi', 'metric_code' => 'headcount', 'grid_position' => ['x' => 0, 'y' => 0, 'w' => 20, 'h' => 2]]]]);
    $this->assertMatchesOpenApi($grid, 'PATCH', '/dashboards/{id}', 422);
    $this->assertMatchesOpenApi(anaCall($this->admin, 'DELETE', "/dashboards/{$id}"), 'DELETE', '/dashboards/{id}', 204);
});

test('ANA-1 · la carga incremental recoge un alta sin rehacer la capa', function (): void {
    anaCall($this->hr, 'GET', '/analytics/executive');
    $rosa = TenancyScope::runAs(ANA_TENANT, function (): string {
        $person = (string) Str::uuid();
        $employment = (string) Str::uuid();
        DB::table('people')->insert(['id' => $person, 'tenant_id' => ANA_TENANT, 'first_names' => 'Rosa', 'paternal_surname' => 'Prueba']);
        DB::table('employments')->insert(['id' => $employment, 'tenant_id' => ANA_TENANT, 'person_id' => $person, 'legal_entity_id' => $this->org['entity'],
            'employee_code' => 'ROSA', 'hire_date' => '2026-12-01', 'status' => 'active']);

        return $employment;
    });
    $event = new OutboxEvent(['tenant_id' => ANA_TENANT, 'event_type' => DomainEventTypes::EMPLOYEE_HIRED, 'aggregate_type' => 'employment', 'aggregate_id' => $rosa, 'payload' => []]);
    app(RefreshEmploymentFacts::class)->handle($event);
    $r = anaCall($this->hr, 'POST', '/analytics/query', ['metrics' => ['headcount', 'hires']]);
    $v = collect($r->json('data.metrics'))->pluck('value', 'code');
    expect($v['headcount'])->toBe(5)->and($v['hires'])->toBe(2);
    expect(TenancyScope::runAs(ANA_TENANT, fn () => DB::table('analytics_load_runs')->where('mode', 'incremental')->where('employment_id', $rosa)->value('status')))->toBe('succeeded');
    // Repetir el evento no duplica los hechos.
    app(RefreshEmploymentFacts::class)->handle($event);
    expect(TenancyScope::runAs(ANA_TENANT, fn () => DB::table('analytics_event_facts')->where('employment_id', $rosa)->where('kind', 'hire')->count()))->toBe(1);
    expect(TenancyScope::runAs(ANA_TENANT, fn () => app(AnalyticsLoader::class)->snapshotDates()))->toHaveCount(25);
});

test('ANA · 403 sin permiso, 403 module_not_enabled y aislamiento entre organizaciones', function (): void {
    $this->assertMatchesOpenApi(anaCall($this->employee, 'GET', '/analytics/executive'), 'GET', '/analytics/executive', 403);
    $this->assertMatchesOpenApi(anaCall($this->employee, 'GET', '/dashboards'), 'GET', '/dashboards', 403);
    $this->assertMatchesOpenApi(anaCall($this->boss, 'POST', '/analytics/refresh'), 'POST', '/analytics/refresh', 403);
    // La otra organización no ve la dotación de esta.
    $other = anaCall($this->stranger, 'POST', '/analytics/query', ['metrics' => ['headcount']], ANA_OTHER);
    expect($other->json('data.metrics.0.value'))->toBeNull();

    IdentityFixtures::disableModule(ANA_TENANT, 'analytics');
    $off = anaCall($this->hr, 'GET', '/analytics/executive');
    $this->assertMatchesOpenApi($off, 'GET', '/analytics/executive', 403);
    expect($off->json('error.code'))->toBe('module_not_enabled');
    $this->assertMatchesOpenApi(anaCall($this->hr, 'GET', '/dashboards'), 'GET', '/dashboards', 403);
});
