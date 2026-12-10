<?php

namespace Tests\Support;

use App\Shared\Tenancy\TenancyScope;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * COM · Datos de compensación sobre la organización de AttendanceFixtures: sueldos vigentes de Marta (jefa) y Juan,
 * sexo registrado para la brecha y una categoría asociada al perfil «Operario».
 */
final class CompensationFixtures
{
    /**
     * @param  array{entity: string, bossPerson: string, bossEmployment: string, person: string, employment: string}  $org
     * @return array{profile: string, unit: string, category: string}
     */
    public static function seed(string $tenant, array $org, string $juanSalary = '2500.00', string $martaSalary = '6000.00'): array
    {
        return TenancyScope::runAs($tenant, function () use ($tenant, $org, $juanSalary, $martaSalary): array {
            $profile = (string) DB::table('job_profiles')->where('code', 'OPE')->value('id');
            $unit = (string) DB::table('org_units')->where('code', 'OPE')->value('id');
            $category = (string) Str::uuid();
            DB::table('job_categories')->insert(['id' => $category, 'tenant_id' => $tenant, 'code' => 'OPE-A', 'name' => 'Operaciones A',
                'functions' => 'Operación de planta', 'responsibility_level' => 'Ejecución', 'requirements' => 'Secundaria completa', 'rank' => 1]);
            DB::table('job_profiles')->where('id', $profile)->update(['job_category_id' => $category]);
            DB::table('people')->where('id', $org['person'])->update(['sex' => 'male']);
            DB::table('people')->where('id', $org['bossPerson'])->update(['sex' => 'female']);
            foreach ([[$org['employment'], $juanSalary], [$org['bossEmployment'], $martaSalary]] as [$employment, $salary]) {
                DB::table('employment_compensations')->insert(['tenant_id' => $tenant, 'employment_id' => $employment, 'base_salary' => $salary,
                    'currency' => 'PEN', 'pay_frequency' => 'monthly', 'salary_basis' => 'monthly', 'change_reason' => 'hire', 'valid_from' => '2024-01-01']);
            }

            return compact('profile', 'unit', 'category');
        });
    }

    /**
     * Colaborador adicional en Operaciones que reporta a Marta.
     */
    public static function employee(string $tenant, string $entity, string $bossEmployment, string $name, string $sex, string $salary): string
    {
        return TenancyScope::runAs($tenant, function () use ($tenant, $entity, $bossEmployment, $name, $sex, $salary): string {
            $person = (string) Str::uuid();
            $employment = (string) Str::uuid();
            DB::table('people')->insert(['id' => $person, 'tenant_id' => $tenant, 'first_names' => $name, 'paternal_surname' => 'Prueba', 'sex' => $sex]);
            DB::table('employments')->insert(['id' => $employment, 'tenant_id' => $tenant, 'person_id' => $person, 'legal_entity_id' => $entity,
                'employee_code' => strtoupper($name), 'hire_date' => '2024-01-01', 'status' => 'active']);
            DB::table('employment_assignments')->insert(['tenant_id' => $tenant, 'employment_id' => $employment,
                'job_profile_id' => DB::table('job_profiles')->where('code', 'OPE')->value('id'),
                'org_unit_id' => DB::table('org_units')->where('code', 'OPE')->value('id'),
                'site_id' => DB::table('sites')->where('legal_entity_id', $entity)->value('id'),
                'manager_employment_id' => $bossEmployment, 'valid_from' => '2024-01-01']);
            DB::table('employment_compensations')->insert(['tenant_id' => $tenant, 'employment_id' => $employment, 'base_salary' => $salary,
                'currency' => 'PEN', 'pay_frequency' => 'monthly', 'salary_basis' => 'monthly', 'change_reason' => 'hire', 'valid_from' => '2024-01-01']);

            return $employment;
        });
    }
}
