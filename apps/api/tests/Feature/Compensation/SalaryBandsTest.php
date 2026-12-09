<?php

/**
 * COM-1 · Compensación total con historia · COM-2 · Bandas salariales con vigencia · COM-3 · Posición en banda (compa-ratio).
 *
 * «Hoy» es el lunes 2 de marzo de 2026. Juan gana S/ 2,500 y Marta, su jefa, S/ 6,000. RRHH define la banda del perfil
 * «Operario» (2,000 – 3,000 – 4,000) desde enero.
 */

use App\Shared\Settings\ParameterResolver;
use App\Shared\Tenancy\TenancyScope;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\AttendanceFixtures as F;
use Tests\Support\CompensationFixtures as C;
use Tests\Support\IdentityFixtures;

uses(DatabaseTransactions::class);

const SBD_TENANT = 'aaaaaaaa-0c01-4000-8000-00000000000a';
const SBD_OTHER = 'bbbbbbbb-0c01-4000-8000-00000000000b';

beforeEach(function (): void {
    if (DB::getDriverName() !== 'pgsql') {
        test()->markTestSkipped('Requiere PostgreSQL.');
    }
    $this->travelTo(CarbonImmutable::parse('2026-03-02 15:00:00'));
    $this->freezeSecond();
    TenancyScope::clear();
    F::tenant(SBD_TENANT, 'sbd-org');
    F::tenant(SBD_OTHER, 'sbd-otra');
    $this->org = F::organization(SBD_TENANT);
    $this->ref = C::seed(SBD_TENANT, $this->org);
    $this->hr = F::user(SBD_TENANT, 'rrhh');
    $this->boss = F::user(SBD_TENANT, 'manager', $this->org['bossPerson']);
    $this->employee = F::user(SBD_TENANT, 'empleado', $this->org['person']);
    $this->stranger = F::user(SBD_OTHER, 'rrhh');

    $r = sbd($this->hr, 'POST', '/salary-bands', ['name' => 'Operario', 'job_profile_id' => $this->ref['profile'],
        'min' => ['amount' => '2000', 'currency' => 'PEN'], 'mid' => ['amount' => '3000', 'currency' => 'PEN'], 'max' => ['amount' => '4000', 'currency' => 'PEN'],
        'valid_from' => '2026-01-01']);
    $this->assertMatchesOpenApi($r, 'post', '/salary-bands', 201);
    $this->band = (string) $r->json('data.id');
});

afterEach(function (): void {
    TenancyScope::clear();
});

/**
 * @param  array<string, mixed>  $body
 */
function sbd($user, string $method, string $path, array $body = []): TestResponse
{
    return F::call($user, (string) $user->tenant_id, $method, $path, $body);
}

function sbdAccessLogs(string $entityType): int
{
    return TenancyScope::runAs(SBD_TENANT, fn (): int => DB::table('data_access_logs')->where('entity_type', $entityType)->count());
}

it('versiona la banda con fecha efectiva sin sobrescribir la versión anterior (COM-2)', function (): void {
    $r = sbd($this->hr, 'PATCH', "/salary-bands/{$this->band}", ['min' => ['amount' => '2200', 'currency' => 'PEN'], 'effective_on' => '2026-04-01', 'change_reason' => 'Ajuste anual de mercado']);
    $this->assertMatchesOpenApi($r, 'patch', '/salary-bands/{id}', 200);
    $r->assertJsonPath('data.min.amount', '2200.00')->assertJsonPath('data.valid_from', '2026-04-01');

    $h = sbd($this->hr, 'GET', "/salary-bands/{$this->band}/history");
    $this->assertMatchesOpenApi($h, 'get', '/salary-bands/{id}/history', 200);
    expect($h->json('data'))->toHaveCount(2);

    // Hoy (marzo) sigue vigente la versión de enero; desde abril, la nueva.
    $now = sbd($this->hr, 'GET', "/salary-bands/{$this->band}");
    $this->assertMatchesOpenApi($now, 'get', '/salary-bands/{id}', 200);
    $now->assertJsonPath('data.min.amount', '2000.00')->assertJsonPath('data.valid_to', '2026-03-31');
    sbd($this->hr, 'GET', "/salary-bands/{$this->band}?as_of=2026-05-01")->assertJsonPath('data.min.amount', '2200.00');

    $list = sbd($this->hr, 'GET', '/salary-bands');
    $this->assertMatchesOpenApi($list, 'get', '/salary-bands', 200);
    expect($list->json('data'))->toHaveCount(1);

    $audit = TenancyScope::runAs(SBD_TENANT, fn (): int => DB::table('audit_events')->where('action', 'salary_band.changed')->count());
    expect($audit)->toBe(1);
});

it('rechaza datos inválidos de la banda y no permite editar band_key ni cerrar con PATCH (422)', function (): void {
    $bad = sbd($this->hr, 'POST', '/salary-bands', ['name' => 'Mal', 'job_profile_id' => $this->ref['profile'],
        'min' => ['amount' => '5000', 'currency' => 'PEN'], 'max' => ['amount' => '4000', 'currency' => 'PEN'], 'valid_from' => '2026-01-01']);
    $this->assertMatchesOpenApi($bad, 'post', '/salary-bands', 422);

    $noCriteria = sbd($this->hr, 'POST', '/salary-bands', ['name' => 'Sin criterio', 'min' => ['amount' => '1', 'currency' => 'PEN'], 'max' => ['amount' => '2', 'currency' => 'PEN'], 'valid_from' => '2026-01-01']);
    $noCriteria->assertStatus(422);

    $mixed = sbd($this->hr, 'POST', '/salary-bands', ['name' => 'Mixta', 'job_profile_id' => $this->ref['profile'],
        'min' => ['amount' => '1', 'currency' => 'PEN'], 'max' => ['amount' => '2', 'currency' => 'USD'], 'valid_from' => '2027-01-01']);
    $mixed->assertStatus(422);

    $key = sbd($this->hr, 'PATCH', "/salary-bands/{$this->band}", ['band_key' => (string) Str::uuid(), 'change_reason' => 'Intento']);
    $this->assertMatchesOpenApi($key, 'patch', '/salary-bands/{id}', 422);
    sbd($this->hr, 'PATCH', "/salary-bands/{$this->band}", ['name' => 'Sin motivo'])->assertStatus(422);
});

it('archiva la banda cerrando su vigencia (COM-2)', function (): void {
    $r = sbd($this->hr, 'POST', "/salary-bands/{$this->band}/archive", ['last_day' => '2026-06-30', 'reason' => 'Se reemplaza por familias']);
    $this->assertMatchesOpenApi($r, 'post', '/salary-bands/{id}/archive', 200);
    $r->assertJsonPath('data.valid_to', '2026-06-30');
    sbd($this->hr, 'POST', "/salary-bands/{$this->band}/archive", ['reason' => 'x'])->assertStatus(422);
});

it('calcula la posición en banda y el compa-ratio en el servidor y registra el acceso (COM-3)', function (): void {
    $r = sbd($this->hr, 'GET', "/employments/{$this->org['employment']}/band-position");
    $this->assertMatchesOpenApi($r, 'get', '/employments/{employment_id}/band-position', 200);
    $r->assertJsonPath('data.band_position', 'within')->assertJsonPath('data.compa_ratio', '0.833')->assertJsonPath('data.base_salary.amount', '2500.00');
    expect(sbdAccessLogs('EmploymentBandPosition'))->toBe(1);

    // La jefa ve el rango de la banda de su equipo, pero sin el permiso de sueldo no recibe el sueldo ni el compa-ratio.
    $m = sbd($this->boss, 'GET', "/employments/{$this->org['employment']}/band-position");
    $this->assertMatchesOpenApi($m, 'get', '/employments/{employment_id}/band-position', 200);
    expect($m->json('data'))->not->toHaveKey('compa_ratio')->not->toHaveKey('base_salary');
    expect(sbdAccessLogs('EmploymentBandPosition'))->toBe(1);
});

it('lista los casos fuera de banda solo con permiso de sueldo (COM-3)', function (): void {
    C::employee(SBD_TENANT, $this->org['entity'], $this->org['bossEmployment'], 'Rosa', 'female', '1500.00');
    $r = sbd($this->hr, 'GET', '/band-outliers');
    $this->assertMatchesOpenApi($r, 'get', '/band-outliers', 200);
    expect(collect($r->json('data'))->pluck('band_position', 'full_name')->all())
        ->toBe(['Marta Prueba' => 'above', 'Rosa Prueba' => 'below']);

    $denied = sbd($this->boss, 'GET', '/band-outliers');
    $this->assertMatchesOpenApi($denied, 'get', '/band-outliers', 403);
});

it('muestra la compensación total con historia y registra el acceso (COM-1)', function (): void {
    $r = sbd($this->hr, 'GET', "/employments/{$this->org['employment']}/total-compensation");
    $this->assertMatchesOpenApi($r, 'get', '/employments/{employment_id}/total-compensation', 200);
    $r->assertJsonPath('data.base_salary.amount', '2500.00');
    expect($r->json('data.history'))->toHaveCount(1);
    expect(sbdAccessLogs('TotalCompensation'))->toBe(1);

    $denied = sbd($this->boss, 'GET', "/employments/{$this->org['employment']}/total-compensation");
    $this->assertMatchesOpenApi($denied, 'get', '/employments/{employment_id}/total-compensation', 403);
});

it('el colaborador ve su compensación total solo si la política de la organización lo permite (COM-1)', function (): void {
    $off = sbd($this->employee, 'GET', '/me/total-compensation');
    $this->assertMatchesOpenApi($off, 'get', '/me/total-compensation', 422);

    TenancyScope::runAs(SBD_TENANT, fn () => app(ParameterResolver::class)->set('compensaciones.colaborador_ve_compensacion_total', true, 'organization', null, null, 'Transparencia'));
    $on = sbd($this->employee, 'GET', '/me/total-compensation');
    $this->assertMatchesOpenApi($on, 'get', '/me/total-compensation', 200);
    $on->assertJsonPath('data.0.base_salary.amount', '2500.00');
});

it('exige permiso (403) y módulo contratado (403 module_not_enabled)', function (): void {
    $r = sbd($this->employee, 'GET', '/salary-bands');
    $this->assertMatchesOpenApi($r, 'get', '/salary-bands', 403);
    sbd($this->boss, 'POST', '/salary-bands', ['name' => 'X'])->assertForbidden();

    IdentityFixtures::disableModule(SBD_TENANT, 'compensation');
    $off = sbd($this->hr, 'GET', '/salary-bands');
    $this->assertMatchesOpenApi($off, 'get', '/salary-bands', 403);
    $off->assertJsonPath('error.code', 'module_not_enabled');
    sbd($this->employee, 'GET', '/me/total-compensation')->assertForbidden()->assertJsonPath('error.code', 'module_not_enabled');
});

it('aísla bandas y posiciones entre organizaciones (404)', function (): void {
    $r = sbd($this->stranger, 'GET', "/salary-bands/{$this->band}");
    $this->assertMatchesOpenApi($r, 'get', '/salary-bands/{id}', 404);
    sbd($this->stranger, 'GET', "/employments/{$this->org['employment']}/band-position")->assertNotFound();
    sbd($this->stranger, 'GET', "/employments/{$this->org['employment']}/total-compensation")->assertNotFound();
    expect(sbd($this->stranger, 'GET', '/salary-bands')->json('data'))->toBe([]);
});
