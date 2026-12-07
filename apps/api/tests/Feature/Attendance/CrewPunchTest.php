<?php

/**
 * ASI-5 · Marcación de cuadrilla. Hoy (travelTo): lunes 2 de marzo de 2026, 07:30 en Lima (12:30 UTC).
 * Marta (jefa, rol manager) supervisa la cuadrilla «Obra Ate»; Juan es integrante; Rosa no.
 */

use App\Shared\Settings\ParameterResolver;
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

const CRW_TENANT = 'aaaaaaaa-a5a5-4000-8000-00000000000a';
const CRW_OTHER = 'bbbbbbbb-a5a5-4000-8000-00000000000b';

beforeEach(function (): void {
    if (DB::getDriverName() !== 'pgsql') {
        test()->markTestSkipped('Requiere PostgreSQL.');
    }
    $this->travelTo(CarbonImmutable::parse('2026-03-02 12:30:00'));
    Storage::fake('s3');
    config(['files.disk' => 's3']);
    TenancyScope::clear();
    F::tenant(CRW_TENANT, 'asi-crew');
    F::tenant(CRW_OTHER, 'asi-crew-otra');
    $this->org = F::organization(CRW_TENANT);
    $this->admin = F::user(CRW_TENANT, 'admin_empresa');
    $this->hr = F::user(CRW_TENANT, 'rrhh');
    $this->boss = F::user(CRW_TENANT, 'manager', $this->org['bossPerson']);
    $this->employee = F::user(CRW_TENANT, 'empleado', $this->org['person']);
    // Rosa: otra trabajadora de la empresa, fuera de la cuadrilla.
    $this->rosa = TenancyScope::runAs(CRW_TENANT, function (): string {
        $person = (string) Str::uuid();
        $employment = (string) Str::uuid();
        $boss = $this->org['bossEmployment'];
        DB::table('people')->insert(['id' => $person, 'tenant_id' => CRW_TENANT, 'first_names' => 'Rosa', 'paternal_surname' => 'Prueba']);
        DB::table('employments')->insert(['id' => $employment, 'tenant_id' => CRW_TENANT, 'person_id' => $person, 'legal_entity_id' => $this->org['entity'],
            'employee_code' => 'ROSA', 'hire_date' => '2024-01-01', 'status' => 'active']);
        $a = DB::table('employment_assignments')->where('employment_id', $this->org['employment'])->first();
        DB::table('employment_assignments')->insert(['tenant_id' => CRW_TENANT, 'employment_id' => $employment, 'job_profile_id' => $a->job_profile_id,
            'org_unit_id' => $a->org_unit_id, 'site_id' => $this->org['site'], 'manager_employment_id' => $boss, 'valid_from' => '2024-01-01']);

        return $employment;
    });
});

/**
 * @param  array<string, mixed>  $body
 */
function crw($user, string $method, string $path, array $body = []): TestResponse
{
    return F::call($user, (string) $user->tenant_id, $method, $path, $body);
}

test('ASI-5 · RRHH arma la cuadrilla con vigencia; el supervisor marca a sus integrantes en bloque y cada marca dice quién la registró', function (): void {
    $point = crw($this->admin, 'POST', '/geofences', ['name' => 'Obra Ate', 'latitude' => -12.03, 'longitude' => -76.92, 'radius_m' => 300])->json('data.id');
    $crew = crw($this->hr, 'POST', '/attendance-crews', ['name' => 'Cuadrilla Ate', 'supervisor_employment_id' => $this->org['bossEmployment'], 'geofence_id' => $point]);
    $this->assertMatchesOpenApi($crew, 'post', '/attendance-crews', 201);
    $id = (string) $crew->json('data.id');

    $m = crw($this->hr, 'POST', "/attendance-crews/{$id}/members", ['employment_id' => $this->org['employment'], 'valid_from' => '2026-03-01']);
    $this->assertMatchesOpenApi($m, 'post', '/attendance-crews/{id}/members', 201);
    expect($m->json('data.current'))->toBeTrue();
    // Una asignación que empieza después de otra ya registrada: 409.
    $overlap = crw($this->hr, 'POST', "/attendance-crews/{$id}/members", ['employment_id' => $this->org['employment'], 'valid_from' => '2026-02-01']);
    $this->assertMatchesOpenApi($overlap, 'post', '/attendance-crews/{id}/members', 409);

    $list = crw($this->hr, 'GET', '/attendance-crews');
    $this->assertMatchesOpenApi($list, 'get', '/attendance-crews', 200);
    expect($list->json('data.0.member_count'))->toBe(1);
    $this->assertMatchesOpenApi(crw($this->hr, 'GET', "/attendance-crews/{$id}"), 'get', '/attendance-crews/{id}', 200);

    // Mis cuadrillas (supervisor).
    $mine = crw($this->boss, 'GET', '/me/crews');
    $this->assertMatchesOpenApi($mine, 'get', '/me/crews', 200);
    expect($mine->json('data.0.members.0.employee_name'))->toBe('Juan Prueba')->and($mine->json('data.0.members.0.last_kind'))->toBeNull();

    // Marca en bloque con ubicación en la obra y foto del grupo.
    TenancyScope::runAs(CRW_TENANT, function (): void {
        app(ParameterResolver::class)->set('asistencia.exigir_geocerca', true, 'organization', null, '2026-01-01', 'prueba');
        // La marcación de cuadrilla se habilita en la política de métodos de la empresa (si no, queda observada).
        app(ParameterResolver::class)->set('asistencia.metodos_permitidos', ['web', 'app', 'crew'], 'organization', null, '2026-01-01', 'prueba');
    });
    $photo = base64_encode('foto-grupo');
    $punch = crw($this->boss, 'POST', "/attendance-crews/{$id}/punches", ['kind' => 'in', 'employment_ids' => [$this->org['employment']],
        'latitude' => -12.0305, 'longitude' => -76.9201, 'photo' => $photo, 'photo_mime' => 'image/jpeg', 'client_id' => 'crw-1']);
    $this->assertMatchesOpenApi($punch, 'post', '/attendance-crews/{id}/punches', 200);
    $row = $punch->json('data.results.0.punch');
    expect($punch->json('data.results.0.status'))->toBe('recorded')
        ->and($row['method'])->toBe('crew')
        ->and($row['registered_by_user_id'])->toBe((string) $this->boss->id)
        ->and($row['within_geofence'])->toBeTrue()
        ->and($row['has_selfie'])->toBeTrue()
        ->and($row['observations'])->toBe([])
        ->and($row['employment_id'])->toBe($this->org['employment']);
    expect(crw($this->hr, 'GET', '/time-punches/'.$row['id'])->json('data.registered_by_name'))->not->toBeNull();
    // Repetir con el mismo client_id no duplica.
    $again = crw($this->boss, 'POST', "/attendance-crews/{$id}/punches", ['kind' => 'in', 'employment_ids' => [$this->org['employment']], 'client_id' => 'crw-1']);
    expect($again->json('data.results.0.status'))->toBe('already_recorded')->and($again->json('data.results.0.punch.id'))->toBe($row['id']);
    expect(crw($this->boss, 'GET', '/me/crews')->json('data.0.members.0.last_kind'))->toBe('in');

    // Lejos de la obra: queda observada.
    $this->travelTo(CarbonImmutable::parse('2026-03-02 21:30:00'));
    $far = crw($this->boss, 'POST', "/attendance-crews/{$id}/punches", ['kind' => 'out', 'employment_ids' => [$this->org['employment']], 'latitude' => -12.2, 'longitude' => -76.92]);
    expect($far->json('data.results.0.punch.observations'))->toBe(['outside_geofence']);
});

test('ASI-5 · el supervisor solo marca a integrantes vigentes de su cuadrilla; fuera de su cuadrilla, 404', function (): void {
    $id = (string) crw($this->hr, 'POST', '/attendance-crews', ['name' => 'Cuadrilla Lima', 'supervisor_employment_id' => $this->org['bossEmployment']])->json('data.id');
    $member = crw($this->hr, 'POST', "/attendance-crews/{$id}/members", ['employment_id' => $this->org['employment'], 'valid_from' => '2026-03-01'])->json('data.id');

    $outsider = crw($this->boss, 'POST', "/attendance-crews/{$id}/punches", ['kind' => 'in', 'employment_ids' => [$this->org['employment'], $this->rosa]]);
    $this->assertMatchesOpenApi($outsider, 'post', '/attendance-crews/{id}/punches', 422);
    expect($outsider->json('error.code'))->toBe('not_crew_member');
    TenancyScope::runAs(CRW_TENANT, fn () => expect(DB::table('attendance_punches')->count())->toBe(0));

    // Terminada la asignación ayer, hoy ya no es integrante.
    $end = crw($this->hr, 'POST', "/attendance-crews/{$id}/members/{$member}/end", ['valid_to' => '2026-03-01']);
    $this->assertMatchesOpenApi($end, 'post', '/attendance-crews/{id}/members/{member_id}/end', 200);
    $ended = crw($this->hr, 'POST', "/attendance-crews/{$id}/members/{$member}/end", ['valid_to' => '2026-03-05']);
    $this->assertMatchesOpenApi($ended, 'post', '/attendance-crews/{id}/members/{member_id}/end', 409);
    expect(crw($this->boss, 'POST', "/attendance-crews/{$id}/punches", ['kind' => 'in', 'employment_ids' => [$this->org['employment']]])->json('error.code'))->toBe('not_crew_member');

    // Cambiar a Rosa de una cuadrilla a otra cierra la anterior (historia con vigencia).
    $other = (string) crw($this->hr, 'POST', '/attendance-crews', ['name' => 'Cuadrilla Callao', 'supervisor_employment_id' => $this->org['bossEmployment']])->json('data.id');
    crw($this->hr, 'POST', "/attendance-crews/{$id}/members", ['employment_id' => $this->rosa, 'valid_from' => '2026-03-01'])->assertCreated();
    crw($this->hr, 'POST', "/attendance-crews/{$other}/members", ['employment_id' => $this->rosa, 'valid_from' => '2026-03-02'])->assertCreated();
    TenancyScope::runAs(CRW_TENANT, function (): void {
        $rows = DB::table('attendance_crew_members')->where('employment_id', $this->rosa)->orderBy('valid_from')->get(['valid_from', 'valid_to']);
        expect($rows)->toHaveCount(2)->and($rows[0]->valid_to)->toBe('2026-03-01')->and($rows[1]->valid_to)->toBeNull();
    });

    // Un colaborador sin el permiso de cuadrilla: 403. Una cuadrilla que no supervisa: 404.
    $this->assertMatchesOpenApi(crw($this->employee, 'POST', "/attendance-crews/{$id}/punches", ['kind' => 'in', 'employment_ids' => [$this->rosa]]), 'post', '/attendance-crews/{id}/punches', 403);
    $foreignBoss = F::user(CRW_TENANT, 'manager');
    $this->assertMatchesOpenApi(crw($foreignBoss, 'POST', "/attendance-crews/{$id}/punches", ['kind' => 'in', 'employment_ids' => [$this->rosa]]), 'post', '/attendance-crews/{id}/punches', 404);
});

test('ASI-5 · cuadrillas: archivar y restaurar, permisos, módulo y aislamiento', function (): void {
    $bad = crw($this->hr, 'POST', '/attendance-crews', ['name' => 'Sin jefe', 'supervisor_employment_id' => (string) Str::uuid()]);
    $this->assertMatchesOpenApi($bad, 'post', '/attendance-crews', 422);
    $id = (string) crw($this->hr, 'POST', '/attendance-crews', ['name' => 'Cuadrilla', 'supervisor_employment_id' => $this->org['bossEmployment']])->json('data.id');
    crw($this->hr, 'POST', "/attendance-crews/{$id}/members", ['employment_id' => $this->org['employment']])->assertCreated();

    $upd = crw($this->hr, 'PATCH', "/attendance-crews/{$id}", ['name' => 'Cuadrilla norte']);
    $this->assertMatchesOpenApi($upd, 'patch', '/attendance-crews/{id}', 200);
    $arch = crw($this->hr, 'POST', "/attendance-crews/{$id}/archive");
    $this->assertMatchesOpenApi($arch, 'post', '/attendance-crews/{id}/archive', 200);
    $this->assertMatchesOpenApi(crw($this->hr, 'POST', "/attendance-crews/{$id}/archive"), 'post', '/attendance-crews/{id}/archive', 409);
    // Archivada: el supervisor no marca (409) y no aparece en sus cuadrillas.
    $this->assertMatchesOpenApi(crw($this->boss, 'POST', "/attendance-crews/{$id}/punches", ['kind' => 'in', 'employment_ids' => [$this->org['employment']]]), 'post', '/attendance-crews/{id}/punches', 409);
    expect(crw($this->boss, 'GET', '/me/crews')->json('data'))->toBe([]);
    $this->assertMatchesOpenApi(crw($this->hr, 'POST', "/attendance-crews/{$id}/restore"), 'post', '/attendance-crews/{id}/restore', 200);

    $this->assertMatchesOpenApi(crw($this->employee, 'GET', '/attendance-crews'), 'get', '/attendance-crews', 403);
    $this->assertMatchesOpenApi(crw(F::user(CRW_OTHER, 'rrhh'), 'GET', "/attendance-crews/{$id}"), 'get', '/attendance-crews/{id}', 404);
    IdentityFixtures::disableModule(CRW_TENANT, 'attendance');
    $off = crw($this->hr, 'GET', '/attendance-crews');
    $this->assertMatchesOpenApi($off, 'get', '/attendance-crews', 403);
    expect($off->json('error.code'))->toBe('module_not_enabled');
});
