<?php

namespace Tests\Support;

use App\Modules\Identity\Infrastructure\Models\Role;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Shared\Permissions\ModuleGate;
use App\Shared\Permissions\PermissionResolver;
use App\Shared\Security\BlindIndex;
use App\Shared\Tenancy\TenancyScope;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/**
 * ASI · Organización de prueba para asistencia: empresa con sede en Lima, un jefe y un colaborador (con DNI),
 * y usuarios por rol del sistema.
 */
final class AttendanceFixtures
{
    public static function tenant(string $id, string $slug): void
    {
        DB::table('tenants')->insertOrIgnore(['id' => $id, 'slug' => $slug, 'name' => 'Grupo '.$slug, 'status' => 'active', 'country_code' => 'PE', 'default_currency' => 'PEN']);
        DB::select('SELECT seed_tenant_defaults(?)', [$id]);
        TenancyScope::runAs($id, fn () => IdentityFixtures::enableAllModules());
    }

    /**
     * @return array{entity: string, ruc: string, site: string, bossPerson: string, bossEmployment: string, person: string, employment: string}
     */
    public static function organization(string $tenant): array
    {
        return TenancyScope::runAs($tenant, function () use ($tenant): array {
            $entity = (string) Str::uuid();
            $ruc = '20'.random_int(100000000, 999999999);
            DB::table('legal_entities')->insert(['id' => $entity, 'tenant_id' => $tenant, 'legal_name' => 'Asistencia Demo S.A.C.', 'country_code' => 'PE',
                'tax_id' => $ruc, 'currency' => 'PEN', 'timezone' => 'America/Lima', 'status' => 'active']);
            $site = (string) Str::uuid();
            DB::table('sites')->insert(['id' => $site, 'tenant_id' => $tenant, 'legal_entity_id' => $entity, 'code' => 'LIM', 'name' => 'Sede Lima', 'timezone' => 'America/Lima']);
            $unit = (string) Str::uuid();
            DB::table('org_units')->insert(['id' => $unit, 'tenant_id' => $tenant, 'code' => 'OPE', 'name' => 'Operaciones']);
            $profile = (string) Str::uuid();
            DB::table('job_profiles')->insert(['id' => $profile, 'tenant_id' => $tenant, 'code' => 'OPE', 'name' => 'Operario']);
            $mk = function (string $name, ?string $manager, string $dni) use ($tenant, $entity, $site, $unit, $profile): array {
                $person = (string) Str::uuid();
                $employment = (string) Str::uuid();
                DB::table('people')->insert(['id' => $person, 'tenant_id' => $tenant, 'first_names' => $name, 'paternal_surname' => 'Prueba']);
                DB::table('person_documents')->insert(['tenant_id' => $tenant, 'person_id' => $person, 'doc_type' => 'dni', 'issuing_country' => 'PE',
                    'number_enc' => Crypt::encryptString($dni), 'number_hash' => BlindIndex::for('national_id', 'dni:'.$dni), 'is_primary' => true]);
                DB::table('employments')->insert(['id' => $employment, 'tenant_id' => $tenant, 'person_id' => $person, 'legal_entity_id' => $entity,
                    'employee_code' => strtoupper($name), 'hire_date' => '2024-01-01', 'status' => 'active']);
                DB::table('employment_assignments')->insert(['tenant_id' => $tenant, 'employment_id' => $employment, 'job_profile_id' => $profile,
                    'org_unit_id' => $unit, 'site_id' => $site, 'manager_employment_id' => $manager, 'valid_from' => '2024-01-01']);

                return [$person, $employment];
            };
            [$bossPerson, $bossEmployment] = $mk('Marta', null, '40000001');
            [$person, $employment] = $mk('Juan', $bossEmployment, '45678912');

            return compact('entity', 'ruc', 'site', 'bossPerson', 'bossEmployment', 'person', 'employment');
        });
    }

    public static function user(string $tenant, string $role, ?string $personId = null): User
    {
        return TenancyScope::runAs($tenant, function () use ($role, $personId): User {
            $u = User::factory()->create(['person_id' => $personId]);
            $u->roleAssignments()->create(['role_id' => Role::query()->where('system_role_code', $role)->value('id')]);

            return $u;
        });
    }

    /**
     * @param  array<string, mixed>  $body
     * @param  array<string, string>  $headers
     */
    public static function call(?User $user, string $tenant, string $method, string $path, array $body = [], array $headers = []): TestResponse
    {
        self::reset();
        $test = test();
        if ($user !== null) {
            $test->actingAs($user, 'ayni');
        }

        return $test->withHeaders(['X-Tenant-Id' => $tenant, 'Idempotency-Key' => (string) Str::uuid()] + $headers)->json($method, '/api/v1'.$path, $body);
    }

    /**
     * Petición del dispositivo, sin sesión de usuario.
     *
     * @param  array<string, mixed>  $body
     */
    public static function device(string $tenant, string $token, string $method, string $path, array $body = [], ?UploadedFile $file = null): TestResponse
    {
        self::reset();
        app('auth')->guard('ayni')->forgetUser();
        $test = test()->withHeaders(['X-Tenant-Id' => $tenant, 'X-Device-Token' => $token, 'Accept' => 'application/json', 'Idempotency-Key' => (string) Str::uuid()]);
        if ($file !== null) {
            return $test->post('/api/v1'.$path, $body + ['file' => $file]);
        }

        return $test->json($method, '/api/v1'.$path, $body);
    }

    private static function reset(): void
    {
        TenancyScope::clear();
        app('auth')->forgetGuards();
        app(PermissionResolver::class)->forget();
        app(ModuleGate::class)->forget();
    }
}
