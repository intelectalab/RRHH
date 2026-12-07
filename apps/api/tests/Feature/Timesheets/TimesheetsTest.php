<?php

/**
 * TSH-2 · Hoja de tiempo · TSH-3 · Aprobación de hojas de tiempo · TSH-4 · Costeo y reporte por proyecto.
 *
 * Semana del lunes 5 de octubre de 2026; «hoy» es el lunes 12. Juan trabaja en dos proyectos: «Portal» (responsable
 * Marta, su jefa) e «Interno» (responsable Ana, de otra área). Asistencia: lunes 8 h, martes 8 h, miércoles libre.
 */

use App\Modules\Timesheets\Infrastructure\Subscribers\LockTimesheetsOnPayrollClose;
use App\Shared\Outbox\Models\OutboxEvent;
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

const TMS_TENANT = 'aaaaaaaa-7a5e-4000-8000-00000000000a';
const TMS_OTHER = 'bbbbbbbb-7a5e-4000-8000-00000000000b';

beforeEach(function (): void {
    if (DB::getDriverName() !== 'pgsql') {
        test()->markTestSkipped('Requiere PostgreSQL.');
    }
    $this->travelTo(CarbonImmutable::parse('2026-10-12 15:00:00'));
    TenancyScope::clear();
    F::tenant(TMS_TENANT, 'tms-org');
    F::tenant(TMS_OTHER, 'tms-otra');
    $this->org = F::organization(TMS_TENANT);
    $this->admin = F::user(TMS_TENANT, 'admin_empresa');
    $this->hr = F::user(TMS_TENANT, 'rrhh');
    $this->boss = F::user(TMS_TENANT, 'manager', $this->org['bossPerson']);
    $this->employee = F::user(TMS_TENANT, 'empleado', $this->org['person']);
    $this->emp = $this->org['employment'];

    // Ana: responsable del proyecto interno, sin relación de jefatura con Juan.
    [$this->anaPerson, $this->anaEmp] = TenancyScope::runAs(TMS_TENANT, function (): array {
        $person = (string) Str::uuid();
        $emp = (string) Str::uuid();
        DB::table('people')->insert(['id' => $person, 'tenant_id' => TMS_TENANT, 'first_names' => 'Ana', 'paternal_surname' => 'Lead']);
        DB::table('employments')->insert(['id' => $emp, 'tenant_id' => TMS_TENANT, 'person_id' => $person, 'legal_entity_id' => $this->org['entity'],
            'employee_code' => 'ANA', 'hire_date' => '2024-01-01', 'status' => 'active']);
        // Sueldo de Juan: 4 800 al mes (20 por hora con 240 horas de costeo).
        DB::table('employment_compensations')->insert(['tenant_id' => TMS_TENANT, 'employment_id' => $this->emp, 'base_salary' => '4800.00', 'currency' => 'PEN', 'valid_from' => '2024-01-01']);
        foreach (['2026-10-05' => 480, '2026-10-06' => 480] as $date => $minutes) {
            DB::table('attendance_days')->insert(['tenant_id' => TMS_TENANT, 'employment_id' => $this->emp, 'work_date' => $date, 'worked_minutes' => $minutes, 'status' => 'complete']);
        }

        return [$person, $emp];
    });
    $this->ana = F::user(TMS_TENANT, 'manager', $this->anaPerson);

    $mk = function (string $code, string $manager, ?string $rate) {
        $p = tms($this->admin, 'POST', '/projects', ['code' => $code, 'name' => 'Proyecto '.$code, 'client_name' => $code === 'POR' ? 'Cliente Uno' : null,
            'manager_employment_id' => $manager, 'starts_on' => '2026-01-01', 'billable' => $code === 'POR'])->assertCreated();
        tms($this->admin, 'POST', '/projects/'.$p->json('data.id').'/activate')->assertOk();
        tms($this->admin, 'POST', '/projects/'.$p->json('data.id').'/members', ['employment_id' => $this->emp, 'role' => 'Analista', 'starts_on' => '2026-01-01'])->assertCreated();
        if ($rate !== null) {
            TenancyScope::runAs(TMS_TENANT, fn () => DB::table('project_members')->where('project_id', $p->json('data.id'))->update(['cost_rate' => $rate, 'currency' => 'PEN']));
        }

        return (string) $p->json('data.id');
    };
    $this->portal = $mk('POR', $this->org['bossEmployment'], null);
    $this->internal = $mk('INT', $this->anaEmp, '35.00');
});

afterEach(function (): void {
    TenancyScope::clear();
});

/**
 * @param  array<string, mixed>  $body
 */
function tms($user, string $method, string $path, array $body = []): TestResponse
{
    return F::call($user, (string) $user->tenant_id, $method, $path, $body);
}

test('TSH-2 · la hoja semanal se llena por proyecto y día, muestra la diferencia con la asistencia y no se envía sin justificarla', function (): void {
    $open = tms($this->employee, 'POST', '/timesheets', ['period_start' => '2026-10-07']);
    $this->assertMatchesOpenApi($open, 'post', '/timesheets', 201);
    expect($open->json('data'))->toMatchArray(['period_start' => '2026-10-05', 'period_end' => '2026-10-11', 'status' => 'open', 'editable' => true]);
    $id = $open->json('data.id');
    $dup = tms($this->employee, 'POST', '/timesheets', ['period_start' => '2026-10-05']);
    $this->assertMatchesOpenApi($dup, 'post', '/timesheets', 409);

    // Lunes 8 h (6 + 2), martes 6 h, miércoles 2 h sin asistencia.
    $upd = tms($this->employee, 'PATCH', "/timesheets/{$id}", ['entries' => [
        ['project_id' => $this->portal, 'work_date' => '2026-10-05', 'hours' => 6],
        ['project_id' => $this->internal, 'work_date' => '2026-10-05', 'hours' => 2, 'notes' => 'Reunión'],
        ['project_id' => $this->portal, 'work_date' => '2026-10-06', 'hours' => 6],
        ['project_id' => $this->portal, 'work_date' => '2026-10-07', 'hours' => 2],
    ]]);
    $this->assertMatchesOpenApi($upd, 'patch', '/timesheets/{id}', 200);
    expect($upd->json('data.total_hours'))->toBe('16.00');
    $days = collect($upd->json('data.comparison.days'))->keyBy('date');
    expect($days['2026-10-05'])->toMatchArray(['imputed_minutes' => 480, 'worked_minutes' => 480, 'difference_minutes' => 0, 'exceeds' => false])
        ->and($days['2026-10-06'])->toMatchArray(['imputed_minutes' => 360, 'difference_minutes' => -120, 'exceeds' => true])
        ->and($days['2026-10-07'])->toMatchArray(['imputed_minutes' => 120, 'worked_minutes' => null, 'exceeds' => false]);
    expect($upd->json('data.requires_justification'))->toBeTrue();

    // RN-TSH-02: solo a proyectos de los que es miembro; fuera de la semana o más de 24 h, no.
    $foreign = tms($this->admin, 'POST', '/projects', ['code' => 'OTR', 'name' => 'Otro'])->json('data.id');
    $bad = tms($this->employee, 'PATCH', "/timesheets/{$id}", ['entries' => [['project_id' => $foreign, 'work_date' => '2026-10-05', 'hours' => 1]]]);
    $this->assertMatchesOpenApi($bad, 'patch', '/timesheets/{id}', 422);
    tms($this->employee, 'PATCH', "/timesheets/{$id}", ['entries' => [['project_id' => $this->portal, 'work_date' => '2026-10-12', 'hours' => 1]]])->assertStatus(422);
    tms($this->employee, 'PATCH', "/timesheets/{$id}", ['entries' => [['project_id' => $this->portal, 'work_date' => '2026-10-05', 'hours' => 20], ['project_id' => $this->internal, 'work_date' => '2026-10-05', 'hours' => 5]]])->assertStatus(422);
    tms($this->employee, 'PATCH', "/timesheets/{$id}", ['status' => 'approved'])->assertStatus(422);

    // Sin justificación no se envía; con ella sí.
    $noJust = tms($this->employee, 'POST', "/timesheets/{$id}/submit");
    $this->assertMatchesOpenApi($noJust, 'post', '/timesheets/{id}/submit', 422);
    expect($noJust->json('error.code'))->toBe('timesheet_difference_unjustified');
    $sent = tms($this->employee, 'POST', "/timesheets/{$id}/submit", ['justification' => 'El martes salí temprano por un trámite']);
    $this->assertMatchesOpenApi($sent, 'post', '/timesheets/{id}/submit', 200);
    expect($sent->json('data'))->toMatchArray(['status' => 'submitted', 'editable' => false]);
    $again = tms($this->employee, 'POST', "/timesheets/{$id}/submit");
    $this->assertMatchesOpenApi($again, 'post', '/timesheets/{id}/submit', 409);
    tms($this->employee, 'PATCH', "/timesheets/{$id}", ['entries' => []])->assertStatus(409);

    // La semana siguiente copia lo que sigue siendo imputable.
    $next = tms($this->employee, 'POST', '/timesheets', ['period_start' => '2026-10-12', 'copy_previous' => true]);
    $next->assertCreated();
    expect($next->json('data.total_hours'))->toBe('16.00')
        ->and(collect($next->json('data.entries'))->pluck('work_date')->unique()->sort()->values()->all())->toBe(['2026-10-12', '2026-10-13', '2026-10-14']);

    // Lista, detalle, aislamiento y módulo.
    $list = tms($this->employee, 'GET', '/timesheets');
    $this->assertMatchesOpenApi($list, 'get', '/timesheets', 200);
    expect($list->json('data'))->toHaveCount(2);
    $show = tms($this->boss, 'GET', "/timesheets/{$id}");
    $this->assertMatchesOpenApi($show, 'get', '/timesheets/{id}', 200);
    tms(F::user(TMS_OTHER, 'admin_empresa'), 'GET', "/timesheets/{$id}")->assertNotFound();
    IdentityFixtures::disableModule(TMS_TENANT, 'timesheets');
    $off = tms($this->employee, 'GET', '/timesheets');
    $this->assertMatchesOpenApi($off, 'get', '/timesheets', 403);
    expect($off->json('error.code'))->toBe('module_not_enabled');
});

test('TSH-3 · el responsable ve las hojas de su proyecto y las aprueba o devuelve; aprobada no se edita sin devolverla y se bloquea al cerrar planilla', function (): void {
    $id = tms($this->employee, 'POST', '/timesheets', ['period_start' => '2026-10-05'])->json('data.id');
    tms($this->employee, 'PATCH', "/timesheets/{$id}", ['entries' => [
        ['project_id' => $this->portal, 'work_date' => '2026-10-05', 'hours' => 6],
        ['project_id' => $this->internal, 'work_date' => '2026-10-05', 'hours' => 2],
        ['project_id' => $this->portal, 'work_date' => '2026-10-06', 'hours' => 8],
    ]])->assertOk();
    tms($this->employee, 'POST', "/timesheets/{$id}/submit")->assertOk();

    // Ana no es su jefa, pero la hoja tiene horas en su proyecto: la ve en su bandeja.
    $inbox = tms($this->ana, 'GET', '/timesheets?filter[to_decide]=1');
    expect(collect($inbox->json('data'))->pluck('id')->all())->toBe([$id]);
    // Nadie decide la propia; quien no es jefe ni responsable, tampoco.
    tms($this->employee, 'POST', "/timesheets/{$id}/approve")->assertForbidden();
    $outsider = F::user(TMS_TENANT, 'manager');
    tms($outsider, 'POST', "/timesheets/{$id}/approve")->assertNotFound();

    // Ana la devuelve con motivo; Juan corrige y vuelve a enviar; Marta (jefa) la aprueba.
    tms($this->ana, 'POST', "/timesheets/{$id}/reject", [])->assertStatus(422);
    $ret = tms($this->ana, 'POST', "/timesheets/{$id}/reject", ['reason' => 'Las 2 h del lunes son del proyecto Portal']);
    $this->assertMatchesOpenApi($ret, 'post', '/timesheets/{id}/reject', 200);
    expect($ret->json('data'))->toMatchArray(['status' => 'rejected', 'editable' => true, 'decision_reason' => 'Las 2 h del lunes son del proyecto Portal']);
    tms($this->employee, 'PATCH', "/timesheets/{$id}", ['entries' => [
        ['project_id' => $this->portal, 'work_date' => '2026-10-05', 'hours' => 8],
        ['project_id' => $this->portal, 'work_date' => '2026-10-06', 'hours' => 8],
    ]])->assertOk();
    tms($this->employee, 'POST', "/timesheets/{$id}/submit")->assertOk();
    $ok = tms($this->boss, 'POST', "/timesheets/{$id}/approve");
    $this->assertMatchesOpenApi($ok, 'post', '/timesheets/{id}/approve', 200);
    expect($ok->json('data'))->toMatchArray(['status' => 'approved', 'editable' => false, 'decided_by_user_id' => $this->boss->id]);
    expect(DB::table('audit_events')->where('action', 'timesheet.approved')->where('entity_id', $id)->exists())->toBeTrue();

    // RN-TSH-03: aprobada no se edita; se devuelve para corregir.
    $edit = tms($this->employee, 'PATCH', "/timesheets/{$id}", ['entries' => []]);
    $this->assertMatchesOpenApi($edit, 'patch', '/timesheets/{id}', 409);
    $twice = tms($this->boss, 'POST', "/timesheets/{$id}/approve");
    $this->assertMatchesOpenApi($twice, 'post', '/timesheets/{id}/approve', 409);

    // Al cerrar la planilla de la empresa, la hoja aprobada se bloquea y ya no se devuelve.
    TenancyScope::runAs(TMS_TENANT, function (): void {
        $group = (string) Str::uuid();
        DB::table('payroll_groups')->insert(['id' => $group, 'tenant_id' => TMS_TENANT, 'code' => 'MEN', 'name' => 'Mensual', 'legal_entity_id' => $this->org['entity'], 'currency' => 'PEN']);
        $period = (string) Str::uuid();
        DB::table('payroll_periods')->insert(['id' => $period, 'tenant_id' => TMS_TENANT, 'payroll_group_id' => $group, 'period_year' => 2026, 'period_number' => 10,
            'starts_on' => '2026-10-01', 'ends_on' => '2026-10-31']);
        $event = new OutboxEvent(['tenant_id' => TMS_TENANT, 'event_type' => 'payroll.closed.v1', 'aggregate_type' => 'payroll_period', 'aggregate_id' => $period,
            'payload' => ['payroll_run_id' => $period, 'closed_at' => now()->toIso8601String(), 'period_id' => $period]]);
        app(LockTimesheetsOnPayrollClose::class)->handle($event);
        app(LockTimesheetsOnPayrollClose::class)->handle($event);
    });
    expect(tms($this->employee, 'GET', "/timesheets/{$id}")->json('data.status'))->toBe('locked');
    tms($this->boss, 'POST', "/timesheets/{$id}/reject", ['reason' => 'Corregir'])->assertStatus(409);
});

test('TSH-4 · el costo del tiempo aprobado se ve por proyecto sin revelar sueldos; por persona solo con el permiso de costo, y se exporta', function (): void {
    $id = tms($this->employee, 'POST', '/timesheets', ['period_start' => '2026-10-05'])->json('data.id');
    tms($this->employee, 'PATCH', "/timesheets/{$id}", ['entries' => [
        ['project_id' => $this->portal, 'work_date' => '2026-10-05', 'hours' => 6],
        ['project_id' => $this->internal, 'work_date' => '2026-10-05', 'hours' => 2],
        ['project_id' => $this->portal, 'work_date' => '2026-10-06', 'hours' => 8],
    ]])->assertOk();
    tms($this->employee, 'POST', "/timesheets/{$id}/submit")->assertOk();
    // Aún sin aprobar, no hay costo.
    expect(tms($this->admin, 'GET', '/project-costs?from=2026-10-01&to=2026-10-31')->json('data'))->toBe([]);
    tms($this->boss, 'POST', "/timesheets/{$id}/approve")->assertOk();

    // Portal: 14 h al costo del sueldo (4 800 / 240 = 20 por hora) = 280. Interno: 2 h a la tarifa del miembro (35) = 70.
    $byProject = tms($this->boss, 'GET', '/project-costs?from=2026-10-01&to=2026-10-31');
    $this->assertMatchesOpenApi($byProject, 'get', '/project-costs', 200);
    $rows = collect($byProject->json('data'))->keyBy('project_id');
    expect($rows[$this->portal])->toMatchArray(['hours' => '14.00', 'total_cost' => ['amount' => '280.00', 'currency' => 'PEN'], 'client_name' => 'Cliente Uno', 'billable' => true])
        ->and($rows[$this->internal]['total_cost'])->toBe(['amount' => '70.00', 'currency' => 'PEN']);
    $byClient = collect(tms($this->boss, 'GET', '/project-costs?from=2026-10-01&to=2026-10-31&group_by=client')->json('data'))->keyBy('group_name');
    expect($byClient['Cliente Uno']['total_cost']['amount'])->toBe('280.00');

    // Por persona: la jefa (sin permiso de costo) ve horas pero no el costo ni el costo por hora.
    $mgr = collect(tms($this->boss, 'GET', '/project-costs?from=2026-10-01&to=2026-10-31&group_by=person')->json('data'))->keyBy('project_id');
    expect($mgr[$this->portal])->toHaveKey('hours')->not->toHaveKey('person_cost')->not->toHaveKey('hourly_cost');
    $adm = tms($this->admin, 'GET', '/project-costs?from=2026-10-01&to=2026-10-31&group_by=person');
    $this->assertMatchesOpenApi($adm, 'get', '/project-costs', 200);
    $person = collect($adm->json('data'))->keyBy('project_id');
    expect($person[$this->portal])->toMatchArray(['person_name' => 'Juan Prueba', 'person_cost' => ['amount' => '280.00', 'currency' => 'PEN'], 'hourly_cost' => ['amount' => '20.00', 'currency' => 'PEN']]);
    expect(DB::table('data_access_logs')->where('user_id', $this->admin->id)->exists())->toBeTrue();

    // Ana, responsable de Interno, ve el costo total de su proyecto pero no el de Portal.
    expect(collect(tms($this->ana, 'GET', '/project-costs?from=2026-10-01&to=2026-10-31')->json('data'))->pluck('project_id')->all())->toBe([$this->internal]);
    tms($this->boss, 'GET', '/project-costs?from=2026-10-01&to=2026-10-31&group_by=nada')->assertStatus(422);
    expect(tms(F::user(TMS_OTHER, 'admin_empresa'), 'GET', '/project-costs?from=2026-10-01&to=2026-10-31')->json('data'))->toBe([]);

    // Se exporta con el servicio común.
    Storage::fake('s3');
    $export = tms($this->admin, 'POST', '/exports', ['resource' => 'project_costs', 'format' => 'csv', 'filters' => ['from' => '2026-10-01', 'to' => '2026-10-31']]);
    $export->assertCreated();
    $csv = (string) tms($this->admin, 'GET', '/exports/'.$export->json('data.id').'/download')->assertOk()->getContent();
    expect($csv)->toContain('280.00')->toContain('POR');
});
