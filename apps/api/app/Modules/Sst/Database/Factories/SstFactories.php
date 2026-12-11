<?php

namespace App\Modules\Sst\Database\Factories;

use App\Shared\Tenancy\TenancyScope;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Datos mínimos de la organización para las fábricas de SST (empresa y relación laboral).
 */
final class SstFactories
{
    public static function legalEntity(): string
    {
        $id = (string) Str::uuid();
        DB::table('legal_entities')->insert([
            'id' => $id, 'tenant_id' => TenancyScope::requireTenant(), 'legal_name' => 'Empresa '.Str::random(6).' S.A.C.', 'country_code' => 'PE',
            'tax_id' => '20'.random_int(100000000, 999999999), 'currency' => 'PEN', 'timezone' => 'America/Lima', 'status' => 'active',
        ]);

        return $id;
    }

    public static function employment(): string
    {
        $tenant = TenancyScope::requireTenant();
        $person = (string) DB::table('people')->insertGetId(['tenant_id' => $tenant, 'first_names' => 'Persona', 'paternal_surname' => Str::random(6)]);

        return (string) DB::table('employments')->insertGetId([
            'tenant_id' => $tenant, 'person_id' => $person, 'legal_entity_id' => self::legalEntity(),
            'employee_code' => 'S'.random_int(100000, 999999), 'hire_date' => '2025-01-01', 'status' => 'active',
        ]);
    }
}
