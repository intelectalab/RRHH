<?php

/**
 * TSH-1 · Proyectos y tareas imputables. Hoy (travelTo): lunes 2 de marzo de 2026.
 * Marta (jefa, manager) dirige el proyecto; Juan (empleado) es miembro.
 */

use App\Modules\Timesheets\Application\ProjectChargeability;
use App\Shared\Exceptions\AyniException;
use App\Shared\Tenancy\TenancyScope;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\AttendanceFixtures as F;
use Tests\Support\IdentityFixtures;

uses(DatabaseTransactions::class);

const TSH_TENANT = 'aaaaaaaa-7581-4000-8000-00000000000a';
const TSH_OTHER = 'bbbbbbbb-7581-4000-8000-00000000000b';

beforeEach(function (): void {
    if (DB::getDriverName() !== 'pgsql') {
        test()->markTestSkipped('Requiere PostgreSQL.');
    }
    $this->travelTo(CarbonImmutable::parse('2026-03-02 15:00:00'));
    TenancyScope::clear();
    F::tenant(TSH_TENANT, 'tsh-org');
    F::tenant(TSH_OTHER, 'tsh-otra');
    $this->org = F::organization(TSH_TENANT);
    $this->admin = F::user(TSH_TENANT, 'admin_empresa');
    $this->hr = F::user(TSH_TENANT, 'rrhh');
    $this->boss = F::user(TSH_TENANT, 'manager', $this->org['bossPerson']);
    $this->employee = F::user(TSH_TENANT, 'empleado', $this->org['person']);
});

/**
 * @param  array<string, mixed>  $body
 */
function tsh($user, string $method, string $path, array $body = []): TestResponse
{
    return F::call($user, (string) $user->tenant_id, $method, $path, $body);
}

test('TSH-1 · proyecto con cliente, responsable, fechas, tareas y miembros; solo los miembros de un proyecto activo imputan', function (): void {
    $p = tsh($this->hr, 'POST', '/projects', ['code' => 'IMPL-01', 'name' => 'Implementación ERP', 'client_name' => 'Cliente Andino S.A.',
        'legal_entity_id' => $this->org['entity'], 'manager_employment_id' => $this->org['bossEmployment'], 'starts_on' => '2026-03-01', 'ends_on' => '2026-06-30',
        'budget_hours' => 320.5, 'billable' => true]);
    $this->assertMatchesOpenApi($p, 'post', '/projects', 201);
    $id = (string) $p->json('data.id');
    expect($p->json('data.status'))->toBe('planned')->and($p->json('data.budget_hours'))->toBe('320.50')->and($p->json('data.allowed_actions'))->toBe(['activate', 'close']);
    $this->assertMatchesOpenApi(tsh($this->hr, 'POST', '/projects', ['code' => 'IMPL-01', 'name' => 'Otro']), 'post', '/projects', 422);

    $task = tsh($this->hr, 'POST', "/projects/{$id}/tasks", ['code' => 'ANA', 'name' => 'Análisis']);
    $this->assertMatchesOpenApi($task, 'post', '/projects/{id}/tasks', 201);
    expect($task->json('data.billable'))->toBeTrue();
    $this->assertMatchesOpenApi(tsh($this->hr, 'POST', "/projects/{$id}/tasks", ['code' => 'ANA', 'name' => 'Repetida']), 'post', '/projects/{id}/tasks', 409);
    $internal = (string) tsh($this->hr, 'POST', "/projects/{$id}/tasks", ['code' => 'INT', 'name' => 'Reuniones internas', 'billable' => false])->json('data.id');

    $member = tsh($this->hr, 'POST', "/projects/{$id}/members", ['employment_id' => $this->org['employment'], 'role' => 'Analista', 'starts_on' => '2026-03-02']);
    $this->assertMatchesOpenApi($member, 'post', '/projects/{id}/members', 201);
    $this->assertMatchesOpenApi(tsh($this->hr, 'POST', "/projects/{$id}/members", ['employment_id' => $this->org['employment']]), 'post', '/projects/{id}/members', 409);

    // Planificado: todavía no se imputa.
    $charge = app(ProjectChargeability::class);
    $emp = $this->org['employment'];
    TenancyScope::runAs(TSH_TENANT, fn () => expect($charge->reason($emp, $id, null, '2026-03-02'))->toBe('project_not_chargeable'));
    expect(tsh($this->employee, 'GET', '/me/projects')->json('data'))->toBe([]);

    $act = tsh($this->hr, 'POST', "/projects/{$id}/activate");
    $this->assertMatchesOpenApi($act, 'post', '/projects/{id}/activate', 200);
    expect($act->json('data.status'))->toBe('active')->and($act->json('data.member_count'))->toBe(1)->and($act->json('data.task_count'))->toBe(2);

    $mine = tsh($this->employee, 'GET', '/me/projects');
    $this->assertMatchesOpenApi($mine, 'get', '/me/projects', 200);
    expect($mine->json('data.0.code'))->toBe('IMPL-01')->and(array_column($mine->json('data.0.tasks'), 'code'))->toBe(['ANA', 'INT']);

    TenancyScope::runAs(TSH_TENANT, function () use ($charge, $emp, $id, $internal): void {
        expect($charge->reason($emp, $id, $internal, '2026-03-02'))->toBeNull()
            // Antes de su ingreso al proyecto, no.
            ->and($charge->reason($emp, $id, null, '2026-03-01'))->toBe('not_project_member')
            // Quien no es miembro, no.
            ->and($charge->reason($this->org['bossEmployment'], $id, null, '2026-03-02'))->toBe('not_project_member');
        $failed = false;
        try {
            $charge->assert($this->org['bossEmployment'], $id, null, '2026-03-02');
        } catch (AyniException) {
            $failed = true;
        }
        expect($failed)->toBeTrue();
    });

    // Tarea desactivada: ya no se imputa a ella.
    $upd = tsh($this->hr, 'PATCH', "/projects/{$id}/tasks/{$internal}", ['status' => 'inactive']);
    $this->assertMatchesOpenApi($upd, 'patch', '/projects/{id}/tasks/{task_id}', 200);
    TenancyScope::runAs(TSH_TENANT, fn () => expect($charge->reason($emp, $id, $internal, '2026-03-02'))->toBe('task_not_chargeable'));

    // Pausa y cierre: un proyecto cerrado no admite nuevas imputaciones ni cambios.
    $this->assertMatchesOpenApi(tsh($this->hr, 'POST', "/projects/{$id}/hold"), 'post', '/projects/{id}/hold', 200);
    TenancyScope::runAs(TSH_TENANT, fn () => expect($charge->reason($emp, $id, null, '2026-03-02'))->toBe('project_not_chargeable'));
    $close = tsh($this->hr, 'POST', "/projects/{$id}/close");
    $this->assertMatchesOpenApi($close, 'post', '/projects/{id}/close', 200);
    expect($close->json('data.allowed_actions'))->toBe([]);
    $again = tsh($this->hr, 'POST', "/projects/{$id}/activate");
    $this->assertMatchesOpenApi($again, 'post', '/projects/{id}/activate', 409);
    expect($again->json('error.code'))->toBe('invalid_transition');
    $this->assertMatchesOpenApi(tsh($this->hr, 'POST', "/projects/{$id}/members", ['employment_id' => $this->org['bossEmployment']]), 'post', '/projects/{id}/members', 409);
    expect(tsh($this->employee, 'GET', '/me/projects')->json('data'))->toBe([]);
    TenancyScope::runAs(TSH_TENANT, fn () => expect(DB::table('audit_events')->where('entity_type', 'project')->where('entity_id', $id)->count())->toBe(4));
});

test('TSH-1 · alcance, permisos, edición, módulo y aislamiento', function (): void {
    $id = (string) tsh($this->hr, 'POST', '/projects', ['code' => 'INT-01', 'name' => 'Mejora interna', 'manager_employment_id' => $this->org['bossEmployment']])->json('data.id');
    $other = (string) tsh($this->hr, 'POST', '/projects', ['code' => 'OTR-01', 'name' => 'Otro proyecto'])->json('data.id');

    $list = tsh($this->hr, 'GET', '/projects');
    $this->assertMatchesOpenApi($list, 'get', '/projects', 200);
    expect($list->json('meta.total'))->toBe(2);
    // El jefe ve el que dirige; el colaborador, solo los suyos (ninguno todavía).
    expect(array_column(tsh($this->boss, 'GET', '/projects')->json('data'), 'code'))->toBe(['INT-01'])
        ->and(tsh($this->employee, 'GET', '/projects')->json('meta.total'))->toBe(0);
    tsh($this->employee, 'GET', "/projects/{$other}")->assertNotFound();

    $patch = tsh($this->boss, 'PATCH', "/projects/{$id}", ['name' => 'Mejora interna 2026', 'ends_on' => '2026-12-31']);
    $this->assertMatchesOpenApi($patch, 'patch', '/projects/{id}', 200);
    $this->assertMatchesOpenApi(tsh($this->hr, 'PATCH', "/projects/{$id}", ['starts_on' => '2027-01-01']), 'patch', '/projects/{id}', 422);
    $this->assertMatchesOpenApi(tsh($this->hr, 'GET', "/projects/{$id}"), 'get', '/projects/{id}', 200);
    $m = (string) tsh($this->hr, 'POST', "/projects/{$id}/members", ['employment_id' => $this->org['employment']])->json('data.id');
    $mp = tsh($this->hr, 'PATCH', "/projects/{$id}/members/{$m}", ['ends_on' => '2026-03-31', 'role' => 'Consultor']);
    $this->assertMatchesOpenApi($mp, 'patch', '/projects/{id}/members/{member_id}', 200);
    expect($mp->json('data.ends_on'))->toBe('2026-03-31');
    expect(tsh($this->employee, 'GET', '/projects')->json('meta.total'))->toBe(1);
    $this->assertMatchesOpenApi(tsh($this->hr, 'GET', '/projects?filter[status]=borrador'), 'get', '/projects', 400);

    // El colaborador no crea proyectos: 403. Otra organización: 404.
    $this->assertMatchesOpenApi(tsh($this->employee, 'POST', '/projects', ['code' => 'X', 'name' => 'X']), 'post', '/projects', 403);
    $this->assertMatchesOpenApi(tsh(F::user(TSH_OTHER, 'rrhh'), 'GET', "/projects/{$id}"), 'get', '/projects/{id}', 404);
    tsh(F::user(TSH_OTHER, 'rrhh'), 'POST', "/projects/{$id}/close")->assertNotFound();

    IdentityFixtures::disableModule(TSH_TENANT, 'timesheets');
    $off = tsh($this->hr, 'GET', '/projects');
    $this->assertMatchesOpenApi($off, 'get', '/projects', 403);
    expect($off->json('error.code'))->toBe('module_not_enabled');
});
