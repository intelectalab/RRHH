<?php

namespace App\Modules\Grievances\Database\Factories;

use App\Modules\Grievances\Infrastructure\Models\DisciplinaryCase;
use App\Shared\Security\FieldCipher;
use App\Shared\Tenancy\TenancyScope;
use App\Shared\Time\LocalDate;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * @extends Factory<DisciplinaryCase>
 */
class DisciplinaryCaseFactory extends Factory
{
    protected $model = DisciplinaryCase::class;

    /** Empresa de la organización actual para las pruebas. */
    public static function legalEntity(): string
    {
        return (string) DB::table('legal_entities')->insertGetId(['tenant_id' => TenancyScope::requireTenant(), 'legal_name' => 'Denuncias '.Str::random(5).' S.A.C.',
            'country_code' => 'PE', 'tax_id' => '20'.random_int(100000000, 999999999), 'currency' => 'PEN', 'timezone' => 'America/Lima', 'status' => 'active']);
    }

    /** Relación laboral activa de la organización actual para las pruebas. */
    public static function employment(): string
    {
        $tenant = TenancyScope::requireTenant();
        $person = (string) DB::table('people')->insertGetId(['tenant_id' => $tenant, 'first_names' => 'Persona', 'paternal_surname' => Str::random(6)]);

        return (string) DB::table('employments')->insertGetId(['tenant_id' => $tenant, 'person_id' => $person, 'legal_entity_id' => self::legalEntity(),
            'employee_code' => 'D'.random_int(100000, 999999), 'hire_date' => '2024-01-01', 'status' => 'active']);
    }

    public function definition(): array
    {
        return [
            'employment_id' => fn (): string => self::employment(),
            'number' => 'DIS-'.Str::upper(Str::random(8)),
            'opened_on' => LocalDate::string(),
            'kind' => 'misconduct',
            'summary_enc' => FieldCipher::encrypt('Hechos de prueba'),
            'status' => 'open',
        ];
    }
}
