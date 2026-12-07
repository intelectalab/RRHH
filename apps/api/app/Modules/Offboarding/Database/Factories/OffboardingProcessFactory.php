<?php

namespace App\Modules\Offboarding\Database\Factories;

use App\Modules\Offboarding\Infrastructure\Models\OffboardingProcess;
use App\Shared\Tenancy\TenancyScope;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Proceso de salida iniciado de una relación en proceso de cese (pruebas de aislamiento y de la API).
 *
 * @extends Factory<OffboardingProcess>
 */
class OffboardingProcessFactory extends Factory
{
    protected $model = OffboardingProcess::class;

    /**
     * Relación en proceso de cese con su cese registrado.
     *
     * @return array{employment_id: string, person_id: string, termination_id: string}
     */
    public static function termination(): array
    {
        $tenant = TenancyScope::requireTenant();
        $entity = (string) DB::table('legal_entities')->insertGetId(['tenant_id' => $tenant, 'legal_name' => 'Salida '.Str::random(5).' S.A.C.',
            'country_code' => 'PE', 'tax_id' => '20'.random_int(100000000, 999999999), 'currency' => 'PEN', 'timezone' => 'America/Lima', 'status' => 'active']);
        $person = (string) DB::table('people')->insertGetId(['tenant_id' => $tenant, 'first_names' => 'Persona', 'paternal_surname' => Str::random(6)]);
        $employment = (string) DB::table('employments')->insertGetId(['tenant_id' => $tenant, 'person_id' => $person, 'legal_entity_id' => $entity,
            'employee_code' => 'S'.random_int(100000, 999999), 'hire_date' => '2024-01-01', 'status' => 'terminating', 'termination_date' => '2026-12-31']);
        $reason = (string) DB::table('termination_reasons')->insertGetId(['tenant_id' => $tenant, 'code' => 'R'.Str::random(6), 'name' => 'Renuncia', 'category' => 'resignation']);
        $termination = (string) DB::table('terminations')->insertGetId(['tenant_id' => $tenant, 'employment_id' => $employment, 'termination_reason_id' => $reason,
            'last_working_day' => '2026-12-31', 'termination_date' => '2026-12-31', 'initiated_by' => 'employee', 'status' => 'in_progress']);

        return ['employment_id' => $employment, 'person_id' => $person, 'termination_id' => $termination];
    }

    public function definition(): array
    {
        return [
            'kind' => 'offboarding',
            'employment_id' => fn (): string => self::termination()['employment_id'],
            'person_id' => fn (array $a): ?string => DB::table('employments')->where('id', $a['employment_id'])->value('person_id'),
            'termination_id' => fn (array $a): ?string => DB::table('terminations')->where('employment_id', $a['employment_id'])->value('id'),
            'reference_date' => '2026-12-31',
            'status' => 'not_started',
        ];
    }
}
