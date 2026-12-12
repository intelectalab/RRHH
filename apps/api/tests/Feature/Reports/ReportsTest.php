<?php

/**
 * RPT-1 a RPT-5 · Centro de reportes, constructor, permisos sobre datos sensibles, guardar/compartir/exportar y
 * programación.
 *
 * «Hoy» es el viernes 11 de diciembre de 2026. Marta (jefa) y Juan (su reporte) trabajan en Operaciones desde
 * 2024-01-01 con sueldo; RRHH ve sueldos; «Analista» puede construir y ejecutar reportes pero no ve sueldos.
 */

use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Reports\Application\ReportScheduler;
use App\Modules\Reports\Infrastructure\Subscribers\RunQueuedReport;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\Models\OutboxEvent;
use App\Shared\Settings\ParameterResolver;
use App\Shared\Tenancy\TenancyScope;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Support\AttendanceFixtures as F;
use Tests\Support\IdentityFixtures;

uses(DatabaseTransactions::class);

const RPT_TENANT = 'aaaaaaaa-0e70-4000-8000-00000000000a';
const RPT_OTHER = 'bbbbbbbb-0e70-4000-8000-00000000000b';

beforeEach(function (): void {
    if (DB::getDriverName() !== 'pgsql') {
        test()->markTestSkipped('Requiere PostgreSQL.');
    }
    $this->travelTo(CarbonImmutable::parse('2026-12-11 10:00:00'));
    $this->freezeSecond();
    Storage::fake('s3');
    TenancyScope::clear();
    F::tenant(RPT_TENANT, 'rpt-org');
    F::tenant(RPT_OTHER, 'rpt-otra');
    $this->org = F::organization(RPT_TENANT);
    TenancyScope::runAs(RPT_TENANT, function (): void {
        DB::table('employment_compensations')->insert([
            ['tenant_id' => RPT_TENANT, 'employment_id' => $this->org['bossEmployment'], 'base_salary' => '5000.00', 'currency' => 'PEN', 'valid_from' => '2024-01-01'],
            ['tenant_id' => RPT_TENANT, 'employment_id' => $this->org['employment'], 'base_salary' => '2000.00', 'currency' => 'PEN', 'valid_from' => '2024-01-01'],
        ]);
        DB::table('custom_field_definitions')->insert(['tenant_id' => RPT_TENANT, 'entity_type' => 'employment', 'key' => 'talla', 'label' => 'Talla de polo', 'data_type' => 'text']);
        $def = DB::table('custom_field_definitions')->where('key', 'talla')->value('id');
        DB::table('custom_field_values')->insert(['tenant_id' => RPT_TENANT, 'custom_field_definition_id' => $def, 'entity_type' => 'employment', 'entity_id' => $this->org['employment'], 'value' => json_encode('M')]);
    });
    $this->hr = F::user(RPT_TENANT, 'rrhh');
    $this->boss = F::user(RPT_TENANT, 'manager', $this->org['bossPerson']);
    $this->employee = F::user(RPT_TENANT, 'empleado', $this->org['person']);
    $this->analyst = IdentityFixtures::userWithPermissions(RPT_TENANT, ['reports.reports.view', 'reports.reports.create', 'reports.reports.update', 'reports.reports.run',
        'reports.exports.create', 'reports.exports.view', 'people.employments.view', 'time.absences.view']);
    $this->stranger = F::user(RPT_OTHER, 'rrhh');
});

function rptCall(?object $user, string $method, string $path, array $body = [], string $tenant = RPT_TENANT): TestResponse
{
    /** @var User|null $user */
    return F::call($user, $tenant, $method, $path, $body);
}

function rptSalaryReport(object $owner): TestResponse
{
    return rptCall($owner, 'POST', '/reports', ['name' => 'Sueldos de Operaciones', 'source' => 'employments', 'fields' => ['employee_code', 'full_name', 'base_salary', 'custom.talla'],
        'filters' => [['field' => 'status', 'op' => 'eq', 'value' => 'active']], 'visualization' => 'table']);
}

test('RPT-1 · el centro muestra solo reportes de módulos contratados y con permiso; se ejecutan con filtros y se exportan', function (): void {
    $r = rptCall($this->hr, 'GET', '/report-catalog');
    $this->assertMatchesOpenApi($r, 'GET', '/report-catalog', 200);
    $codes = collect($r->json('data.reports'))->pluck('code');
    expect($codes)->toContain('active_employees', 'salaries', 'training_status');
    expect(collect(rptCall($this->analyst, 'GET', '/report-catalog')->json('data.reports'))->pluck('code'))->not->toContain('salaries');
    IdentityFixtures::disableModule(RPT_TENANT, 'learning');
    expect(collect(rptCall($this->hr, 'GET', '/report-catalog')->json('data.reports'))->pluck('code'))->not->toContain('training_status');
    expect(collect(rptCall($this->hr, 'GET', '/report-catalog?q=ingresos')->json('data.reports'))->pluck('code')->all())->toBe(['hires_period']);

    $run = rptCall($this->hr, 'POST', '/report-catalog/run', ['code' => 'active_employees']);
    $this->assertMatchesOpenApi($run, 'POST', '/report-catalog/run', 200);
    expect($run->json('data.row_count'))->toBe(2)->and(collect($run->json('data.rows'))->pluck('employee_code')->sort()->values()->all())->toBe(['JUAN', 'MARTA']);
    $hires = rptCall($this->hr, 'POST', '/report-catalog/run', ['code' => 'hires_period', 'from' => '2024-01-01', 'to' => '2024-01-31']);
    expect($hires->json('data.row_count'))->toBe(2);
    $this->assertMatchesOpenApi(rptCall($this->hr, 'POST', '/report-catalog/run', ['code' => 'hires_period', 'from' => '2024-02-30x']), 'POST', '/report-catalog/run', 422);

    $fav = rptCall($this->hr, 'POST', '/report-favorites', ['report_key' => 'predefined:active_employees', 'favorite' => true]);
    $this->assertMatchesOpenApi($fav, 'POST', '/report-favorites', 200);
    expect(rptCall($this->hr, 'GET', '/report-catalog')->json('data.favorites'))->toBe(['predefined:active_employees']);

    $export = rptCall($this->hr, 'POST', '/report-catalog/export', ['code' => 'active_employees', 'format' => 'csv']);
    $this->assertMatchesOpenApi($export, 'POST', '/report-catalog/export', 201);
    expect($export->json('data.status'))->toBe('completed')->and($export->json('data.row_count'))->toBe(2);
    // RN-RPT-08: queda registrada con la definición usada.
    expect(TenancyScope::runAs(RPT_TENANT, fn () => DB::table('audit_events')->where('action', 'report.exported')->where('entity_id', $export->json('data.id'))->value('after_data')))->toContain('active_employees');
});

test('RPT-2 · el constructor arma un reporte sin consultas, con campos personalizados como columnas y filtros', function (): void {
    $sources = rptCall($this->hr, 'GET', '/report-sources');
    $this->assertMatchesOpenApi($sources, 'GET', '/report-sources', 200);
    $employments = collect($sources->json('data'))->firstWhere('key', 'employments');
    expect(collect($employments['fields'])->pluck('key'))->toContain('custom.talla', 'base_salary')
        ->and(collect($sources->json('data'))->pluck('key'))->not->toContain('grievances');

    $preview = rptCall($this->hr, 'POST', '/reports/preview', ['source' => 'employments', 'fields' => ['employee_code', 'custom.talla'], 'filters' => [['field' => 'custom.talla', 'op' => 'eq', 'value' => 'M']]]);
    $this->assertMatchesOpenApi($preview, 'POST', '/reports/preview', 200);
    expect($preview->json('data.rows'))->toBe([['employee_code' => 'JUAN', 'custom.talla' => 'M']]);

    $grouped = rptCall($this->hr, 'POST', '/reports/preview', ['source' => 'employments', 'group_by' => ['org_unit'], 'metrics' => [['op' => 'count'], ['op' => 'sum', 'field' => 'base_salary']], 'visualization' => 'bar']);
    expect($grouped->json('data.rows.0'))->toMatchArray(['org_unit' => 'Operaciones', 'count' => 2, 'sum_base_salary' => '7000.00']);

    $this->assertMatchesOpenApi(rptCall($this->hr, 'POST', '/reports/preview', ['source' => 'employments', 'fields' => ['employee_code'], 'visualization' => 'donut']), 'POST', '/reports/preview', 422);
    $this->assertMatchesOpenApi(rptCall($this->hr, 'POST', '/reports', ['name' => 'X', 'source' => 'employments', 'fields' => ['no_existe']]), 'POST', '/reports', 422);
    $this->assertMatchesOpenApi(rptCall($this->hr, 'POST', '/reports', ['name' => 'X', 'source' => 'grievances', 'fields' => ['id']]), 'POST', '/reports', 422);

    $created = rptSalaryReport($this->hr);
    $this->assertMatchesOpenApi($created, 'POST', '/reports', 201);
    expect($created->json('data.contains_sensitive'))->toBeTrue()->and($created->json('data.is_owner'))->toBeTrue();
    $run = rptCall($this->hr, 'POST', '/reports/'.$created->json('data.id').'/run');
    $this->assertMatchesOpenApi($run, 'POST', '/reports/{id}/run', 200);
    expect(collect($run->json('data.rows'))->pluck('base_salary')->sort()->values()->all())->toBe(['2000.00', '5000.00']);
    // Regla 7: el sueldo leído queda en el registro de accesos.
    expect(TenancyScope::runAs(RPT_TENANT, fn () => DB::table('data_access_logs')->where('entity_type', 'report_definition')->where('user_id', $this->hr->id)->value('data_category')))->toBe('salary');
    $this->assertMatchesOpenApi(rptCall($this->hr, 'GET', '/reports'), 'GET', '/reports', 200);
    $this->assertMatchesOpenApi(rptCall($this->hr, 'GET', '/reports/'.$created->json('data.id')), 'GET', '/reports/{id}', 200);
});

test('RPT-3 · un campo sensible no se elige sin permiso y un reporte compartido muestra a cada uno solo lo que puede ver', function (): void {
    $bad = rptSalaryReport($this->analyst);
    $this->assertMatchesOpenApi($bad, 'POST', '/reports', 422);
    expect($bad->json('error.details.0.field') ?? json_encode($bad->json()))->toContain('fields');

    $id = rptSalaryReport($this->hr)->json('data.id');
    $share = rptCall($this->hr, 'PUT', "/reports/{$id}/shares", ['shares' => [['user_id' => $this->analyst->id, 'can_edit' => false]]]);
    $this->assertMatchesOpenApi($share, 'PUT', '/reports/{id}/shares', 200);
    expect($share->json('data.is_shared'))->toBeTrue()->and($share->json('data.shares'))->toHaveCount(1);

    $run = rptCall($this->analyst, 'POST', "/reports/{$id}/run");
    expect($run->json('data.omitted_fields'))->toBe(['base_salary'])
        ->and(collect($run->json('data.columns'))->pluck('key')->all())->toBe(['employee_code', 'full_name', 'custom.talla'])
        ->and(json_encode($run->json('data.rows')))->not->toContain('5000');
    // Alcance: el manager compartido ve solo a su equipo.
    rptCall($this->hr, 'PUT', "/reports/{$id}/shares", ['shares' => [['user_id' => $this->analyst->id], ['user_id' => $this->boss->id]]]);
    $team = rptCall($this->boss, 'POST', "/reports/{$id}/run");
    $this->assertMatchesOpenApi($team, 'POST', '/reports/{id}/run', 200);
    expect(collect($team->json('data.rows'))->pluck('employee_code')->all())->toBe(['JUAN'])->and($team->json('data.omitted_fields'))->toBe(['base_salary']);
});

test('RPT-4 · compartido de solo ejecución, exportación registrada y aislamiento', function (): void {
    $id = rptSalaryReport($this->hr)->json('data.id');
    rptCall($this->hr, 'PUT', "/reports/{$id}/shares", ['shares' => [['user_id' => $this->analyst->id, 'can_edit' => false]]]);
    $this->assertMatchesOpenApi(rptCall($this->analyst, 'PATCH', "/reports/{$id}", ['name' => 'Cambiado']), 'PATCH', '/reports/{id}', 403);
    $this->assertMatchesOpenApi(rptCall($this->analyst, 'DELETE', "/reports/{$id}"), 'DELETE', '/reports/{id}', 403);
    // Solo el dueño comparte.
    $this->assertMatchesOpenApi(rptCall($this->analyst, 'PUT', "/reports/{$id}/shares", ['shares' => []]), 'PUT', '/reports/{id}/shares', 403);

    $export = rptCall($this->analyst, 'POST', "/reports/{$id}/export", ['format' => 'xlsx']);
    $this->assertMatchesOpenApi($export, 'POST', '/reports/{id}/export', 201);
    $job = TenancyScope::runAs(RPT_TENANT, fn () => DB::table('export_jobs')->where('id', $export->json('data.id'))->first());
    expect($job->resource)->toBe('reports')->and($job->contains_sensitive)->toBeFalse()->and($job->row_count)->toBe(2);
    $this->assertMatchesOpenApi(rptCall($this->analyst, 'POST', "/reports/{$id}/export", ['format' => 'doc']), 'POST', '/reports/{id}/export', 422);

    $updated = rptCall($this->hr, 'PATCH', "/reports/{$id}", ['name' => 'Sueldos 2026']);
    $this->assertMatchesOpenApi($updated, 'PATCH', '/reports/{id}', 200);
    // Otra organización no lo encuentra.
    $this->assertMatchesOpenApi(rptCall($this->stranger, 'GET', "/reports/{$id}", [], RPT_OTHER), 'GET', '/reports/{id}', 404);
    $this->assertMatchesOpenApi(rptCall($this->stranger, 'POST', "/reports/{$id}/run", [], RPT_OTHER), 'POST', '/reports/{id}/run', 404);
    $this->assertMatchesOpenApi(rptCall($this->hr, 'DELETE', "/reports/{$id}"), 'DELETE', '/reports/{id}', 204);
});

test('RPT-2 · RN-RPT-07 · sobre el límite de filas el reporte pasa a segundo plano y avisa con un enlace', function (): void {
    // Límite mínimo admitido (100 filas) y 101 colaboradores más: 103 filas pasan a segundo plano.
    TenancyScope::runAs(RPT_TENANT, function (): void {
        app(ParameterResolver::class)->set('reportes.limite_filas', 100, 'organization', null, null, 'prueba');
        DB::statement("INSERT INTO people (tenant_id, first_names, paternal_surname) SELECT ?, 'Masivo', 'P' || g FROM generate_series(1, 101) g", [RPT_TENANT]);
        DB::statement("INSERT INTO employments (tenant_id, person_id, legal_entity_id, employee_code, hire_date, status)
            SELECT ?, p.id, ?, 'M' || p.paternal_surname, '2025-01-01', 'active' FROM people p WHERE p.first_names = 'Masivo'", [RPT_TENANT, $this->org['entity']]);
    });
    $run = rptCall($this->hr, 'POST', '/report-catalog/run', ['code' => 'active_employees']);
    $this->assertMatchesOpenApi($run, 'POST', '/report-catalog/run', 200);
    expect($run->json('data.status'))->toBe('queued')->and($run->json('data.row_count'))->toBe(103);
    $runId = $run->json('data.run_id');
    $event = TenancyScope::runAs(RPT_TENANT, fn () => OutboxEvent::query()->where('event_type', DomainEventTypes::REPORT_RUN_REQUESTED)->where('aggregate_id', $runId)->sole());
    app(RunQueuedReport::class)->handle($event);
    app(RunQueuedReport::class)->handle($event);
    $show = rptCall($this->hr, 'GET', "/report-runs/{$runId}");
    $this->assertMatchesOpenApi($show, 'GET', '/report-runs/{id}', 200);
    expect($show->json('data.status'))->toBe('completed')->and($show->json('data.rows'))->toHaveCount(103);
    expect(TenancyScope::runAs(RPT_TENANT, fn () => DB::table('notifications')->where('recipient_user_id', $this->hr->id)->where('category', 'reports.run_ready')->count()))->toBe(1);
    $this->assertMatchesOpenApi(rptCall($this->hr, 'GET', '/report-runs'), 'GET', '/report-runs', 200);
    $this->assertMatchesOpenApi(rptCall($this->stranger, 'GET', "/report-runs/{$runId}", [], RPT_OTHER), 'GET', '/report-runs/{id}', 404);
});

test('RPT-5 · la entrega programada corre con los permisos del dueño y cada destinatario ve solo lo suyo', function (): void {
    $id = rptSalaryReport($this->hr)->json('data.id');
    rptCall($this->hr, 'PUT', "/reports/{$id}/shares", ['shares' => [['user_id' => $this->analyst->id]]]);
    $gone = F::user(RPT_TENANT, 'rrhh');
    TenancyScope::runAs(RPT_TENANT, fn () => DB::table('users')->where('id', $gone->id)->update(['status' => 'disabled']));

    $this->assertMatchesOpenApi(rptCall($this->hr, 'POST', "/reports/{$id}/schedules", ['frequency' => 'weekly', 'run_time' => '07:00', 'format' => 'xlsx', 'recipients' => ['user_ids' => [$this->analyst->id]]]),
        'POST', '/reports/{id}/schedules', 422);
    $schedule = rptCall($this->hr, 'POST', "/reports/{$id}/schedules", ['frequency' => 'daily', 'run_time' => '07:00', 'timezone' => 'America/Lima', 'format' => 'xlsx', 'channel' => 'email',
        'recipients' => ['user_ids' => [$this->analyst->id, $this->employee->id, $gone->id]]]);
    $this->assertMatchesOpenApi($schedule, 'POST', '/reports/{id}/schedules', 201);
    // 07:00 en Lima es 12:00 UTC; hoy a las 10:00 UTC todavía no vence.
    expect($schedule->json('data.next_run_at'))->toBe('2026-12-11T12:00:00+00:00');
    $this->assertMatchesOpenApi(rptCall($this->employee, 'POST', "/reports/{$id}/schedules", []), 'POST', '/reports/{id}/schedules', 403);

    $this->travelTo(CarbonImmutable::parse('2026-12-11 12:05:00'));
    $this->artisan('reports:deliver-scheduled')->assertSuccessful();
    $run = TenancyScope::runAs(RPT_TENANT, fn () => DB::table('report_runs')->where('report_schedule_id', $schedule->json('data.id'))->sole());
    expect($run->executed_as_user_id)->toBe($this->hr->id);
    $deliveries = collect(json_decode((string) $run->deliveries, true))->pluck('status', 'user_id');
    expect($deliveries[$this->analyst->id])->toBe('delivered')->and($deliveries[$this->employee->id])->toBe('no_access')->and($deliveries[$gone->id])->toBe('cancelled');
    $cats = TenancyScope::runAs(RPT_TENANT, fn () => DB::table('notifications')->get(['recipient_user_id', 'category', 'body']));
    expect($cats->where('recipient_user_id', $this->analyst->id)->pluck('category')->all())->toBe(['reports.scheduled_ready'])
        ->and($cats->where('recipient_user_id', $this->employee->id)->pluck('category')->all())->toBe(['reports.scheduled_no_access'])
        ->and($cats->where('recipient_user_id', $this->hr->id)->pluck('category')->all())->toBe(['reports.delivery_cancelled'])
        // Nunca se adjuntan datos: el aviso no lleva sueldos.
        ->and($cats->pluck('body')->implode(' '))->not->toContain('5000');

    // El destinatario abre el enlace y ve solo lo que sus permisos permiten (sin sueldo).
    $seen = rptCall($this->analyst, 'GET', '/report-runs/'.$run->id);
    $this->assertMatchesOpenApi($seen, 'GET', '/report-runs/{id}', 200);
    expect($seen->json('data.executed_as_user_id'))->toBe($this->hr->id)->and($seen->json('data.omitted_fields'))->toBe(['base_salary'])
        ->and(json_encode($seen->json('data.rows')))->not->toContain('5000');
    $owner = rptCall($this->hr, 'GET', '/report-runs/'.$run->id);
    expect(json_encode($owner->json('data.rows')))->toContain('5000.00');
    // La programación avanzó al día siguiente; correr de nuevo no la repite.
    $this->artisan('reports:deliver-scheduled')->assertSuccessful();
    expect(TenancyScope::runAs(RPT_TENANT, fn () => DB::table('report_runs')->where('report_schedule_id', $schedule->json('data.id'))->count()))->toBe(1);

    $sid = $schedule->json('data.id');
    $patch = rptCall($this->hr, 'PATCH', "/reports/{$id}/schedules/{$sid}", ['frequency' => 'monthly', 'day_of_month' => 5]);
    $this->assertMatchesOpenApi($patch, 'PATCH', '/reports/{id}/schedules/{schedule_id}', 200);
    expect($patch->json('data.next_run_at'))->toBe('2027-01-05T12:00:00+00:00');
    $this->assertMatchesOpenApi(rptCall($this->hr, 'DELETE', "/reports/{$id}/schedules/{$sid}"), 'DELETE', '/reports/{id}/schedules/{schedule_id}', 200);
    expect(app(ReportScheduler::class))->toBeInstanceOf(ReportScheduler::class);
});

test('RPT · 403 sin permiso y 403 module_not_enabled', function (): void {
    $this->assertMatchesOpenApi(rptCall($this->employee, 'GET', '/report-catalog'), 'GET', '/report-catalog', 403);
    $this->assertMatchesOpenApi(rptCall($this->boss, 'GET', '/report-sources'), 'GET', '/report-sources', 403);
    $this->assertMatchesOpenApi(rptCall($this->employee, 'POST', '/reports/preview', []), 'POST', '/reports/preview', 403);
    IdentityFixtures::disableModule(RPT_TENANT, 'analytics');
    $off = rptCall($this->hr, 'GET', '/reports');
    $this->assertMatchesOpenApi($off, 'GET', '/reports', 403);
    expect($off->json('error.code'))->toBe('module_not_enabled');
});
