<?php

/**
 * Auditoría 22/12/2026 · Pruebas que REPRODUCEN los hallazgos. Hoy fallan; deben pasar al corregir.
 * Copiar a apps/api/tests/Feature/Auditoria/ y ejecutar: make test-api F=AuditoriaHallazgos
 */

use App\Modules\CoreHR\Application\TerminationService;
use App\Modules\Identity\Infrastructure\Models\Role;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Organization\Database\Factories\EmploymentCostDistributionFactory;
use App\Modules\Organization\Infrastructure\Models\JobProfile;
use App\Modules\Organization\Infrastructure\Models\LegalEntity;
use App\Modules\Organization\Infrastructure\Models\OrgUnit;
use App\Modules\Organization\Infrastructure\Models\Site;
use App\Shared\Organization\PositionOccupancy;
use App\Shared\Permissions\ModuleGate;
use App\Shared\Permissions\PermissionResolver;
use App\Shared\Tenancy\TenancyScope;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\IdentityFixtures;

uses(DatabaseTransactions::class);

const HALLAZGO_TENANT = 'aaaaaaaa-a0d1-4000-8000-00000000000a';

beforeEach(function (): void {
    if (DB::getDriverName() !== 'pgsql') {
        test()->markTestSkipped('Requiere PostgreSQL.');
    }
    TenancyScope::clear();
    DB::table('tenants')->insertOrIgnore(['id' => HALLAZGO_TENANT, 'slug' => 'aud-org', 'name' => 'Auditoría', 'status' => 'active', 'country_code' => 'PE', 'default_currency' => 'PEN']);
    DB::select('SELECT seed_tenant_defaults(?)', [HALLAZGO_TENANT]);
    TenancyScope::runAs(HALLAZGO_TENANT, fn () => IdentityFixtures::enableAllModules());
    $this->admin = hallazgoUser('admin_empresa');
});

afterEach(function (): void {
    TenancyScope::clear();
    $this->travelBack();
});

function hallazgoUser(string $role): User
{
    return TenancyScope::runAs(HALLAZGO_TENANT, function () use ($role): User {
        $u = User::factory()->create();
        $u->roleAssignments()->create(['role_id' => Role::query()->where('system_role_code', $role)->value('id')]);

        return $u;
    });
}

/** @param array<string, mixed> $body */
function hallazgoCall(User $user, string $method, string $path, array $body = []): TestResponse
{
    TenancyScope::clear();
    app('auth')->forgetGuards();
    app(PermissionResolver::class)->forget();
    app(ModuleGate::class)->forget();

    return test()->actingAs($user, 'ayni')
        ->withHeaders(['X-Tenant-Id' => $user->tenant_id, 'Idempotency-Key' => (string) Str::uuid()])
        ->json($method, '/api/v1'.$path, $body);
}

/** @return array<string, string> permiso => alcance */
function audScopes(string $roleId): array
{
    return TenancyScope::runAs(HALLAZGO_TENANT, fn () => Role::query()->findOrFail($roleId)->grants()->orderBy('permission_code')->pluck('scope', 'permission_code')->all());
}

test('P-04: renombrar la copia de un rol no cambia el alcance de sus permisos', function (string $system): void {
    $source = TenancyScope::runAs(HALLAZGO_TENANT, fn () => (string) Role::query()->where('system_role_code', $system)->value('id'));
    $copy = hallazgoCall($this->admin, 'POST', "/roles/{$source}/duplicate")->assertOk()->json('data');
    $before = audScopes($copy['id']);

    // Lo mismo que envía la pantalla Roles y permisos al guardar.
    hallazgoCall($this->admin, 'PATCH', '/roles/'.$copy['id'], ['name' => 'Copia renombrada', 'scope' => $copy['scope'],
        'permissions' => $copy['permissions'], 'field_permissions' => $copy['field_permissions']])->assertOk();

    $changed = array_diff_assoc(audScopes($copy['id']), $before);
    expect(count($changed))->toBe(0, "{$system}: cambiaron ".count($changed).' alcances');
})->with(['manager', 'rrhh', 'investigador_denuncias']);

test('P-05: el tablero de dotación cuenta los ocupantes reales de una posición con varias plazas', function (): void {
    [$entity, $profile, $unit, $site] = TenancyScope::runAs(HALLAZGO_TENANT, function (): array {
        $e = LegalEntity::factory()->create()->id;

        return [$e, JobProfile::factory()->create()->id, OrgUnit::factory()->create(['legal_entity_id' => $e])->id, Site::factory()->create(['legal_entity_id' => $e])->id];
    });
    $position = hallazgoCall($this->admin, 'POST', '/positions', ['code' => 'aud-1', 'title' => 'Ejecutivo', 'job_profile_id' => $profile,
        'legal_entity_id' => $entity, 'org_unit_id' => $unit, 'valid_from' => '2026-01-01', 'is_shared' => true, 'seats' => 5])->assertCreated()->json('data.id');
    hallazgoCall($this->admin, 'POST', "/positions/{$position}/approve", ['reason' => 'Prueba'])->assertOk();
    TenancyScope::runAs(HALLAZGO_TENANT, function () use ($entity, $profile, $unit, $site, $position): void {
        for ($i = 0; $i < 4; $i++) {
            DB::table('employment_assignments')->insert(['tenant_id' => HALLAZGO_TENANT, 'employment_id' => EmploymentCostDistributionFactory::employment($entity),
                'job_profile_id' => $profile, 'position_id' => $position, 'org_unit_id' => $unit, 'site_id' => $site, 'valid_from' => '2026-01-01', 'reason' => 'Ingreso']);
        }
        app(PositionOccupancy::class)->sync($position);
    });

    $row = collect(hallazgoCall($this->admin, 'GET', '/headcount?as_of=2026-11-30')->assertOk()->json('data.units'))->firstWhere('org_unit_id', $unit);
    expect($row['counts']['filled'])->toBe(4)->and($row['counts']['vacant'])->toBe(1);
});

test('P-01: a las 21:45 en Lima, «hoy» sigue siendo 21 y no 22', function (): void {
    $this->travelTo('2026-12-22 02:45:00');   // 21/12/2026 21:45 en America/Lima
    $body = hallazgoCall($this->admin, 'GET', '/home/hr')->assertOk()->getContent();

    expect($body)->not->toContain('2026-12-22');
});

test('P-01: el cese de mañana no se ejecuta hoy a las 19:10 de Lima', function (): void {
    $employment = TenancyScope::runAs(HALLAZGO_TENANT, function (): string {
        $id = EmploymentCostDistributionFactory::employment(LegalEntity::factory()->create()->id);
        DB::table('employments')->where('id', $id)->update(['status' => 'terminating', 'termination_date' => '2026-12-22']);

        return (string) $id;
    });

    $this->travelTo('2026-12-22 00:10:00');   // hora de la tarea programada = 21/12/2026 19:10 en America/Lima
    $due = TenancyScope::runAs(HALLAZGO_TENANT, fn (): array => app(TerminationService::class)->applyDue());

    // Ni aplicado ni intentado: el colaborador todavía no llega a su fecha de cese.
    expect($due['applied'] + count($due['blocked']))->toBe(0, 'La relación '.$employment.' se procesó un día antes');
});

test('P-03: una solicitud dirigida a un rol sin usuarios no queda sin responsable', function (): void {
    $role = TenancyScope::runAs(HALLAZGO_TENANT, fn () => (string) Role::query()->where('system_role_code', 'rrhh')->value('id'));
    $flow = hallazgoCall($this->admin, 'POST', '/approval-flows', ['name' => 'Posiciones', 'subject_type' => 'position_request',
        'steps' => ['levels' => [['mode' => 'sequential', 'approvers' => [['kind' => 'role', 'role_id' => $role]]]]]])->assertCreated();
    hallazgoCall($this->admin, 'POST', '/approval-flows/'.$flow->json('data.id').'/publish')->assertOk();
    [$entity, $profile, $unit] = TenancyScope::runAs(HALLAZGO_TENANT, function (): array {
        $e = LegalEntity::factory()->create()->id;

        return [$e, JobProfile::factory()->create()->id, OrgUnit::factory()->create(['legal_entity_id' => $e])->id];
    });
    $requester = hallazgoUser('admin_empresa');   // en la organización no hay ningún usuario con rol RRHH
    $id = hallazgoCall($requester, 'POST', '/position-requests', ['legal_entity_id' => $entity, 'org_unit_id' => $unit, 'job_profile_id' => $profile,
        'title' => 'Analista', 'quantity' => 1, 'justification' => 'Nueva línea de negocio', 'needed_by' => '2027-06-01'])->assertCreated()->json('data.id');
    $approval = hallazgoCall($requester, 'POST', "/position-requests/{$id}/submit")->assertOk()->json('data.approval_request_id');

    expect(hallazgoCall($this->admin, 'GET', "/approval-requests/{$approval}")->assertOk()->json('data.can_decide'))->toBeTrue();
});
