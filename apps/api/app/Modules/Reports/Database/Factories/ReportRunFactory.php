<?php

namespace App\Modules\Reports\Database\Factories;

use App\Modules\Reports\Infrastructure\Models\ReportRun;
use App\Shared\Tenancy\TenancyScope;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * RPT-2 · Ejecución de un reporte predefinido.
 *
 * @extends Factory<ReportRun>
 */
class ReportRunFactory extends Factory
{
    protected $model = ReportRun::class;

    public function definition(): array
    {
        return [
            'requested_by_user_id' => function (): string {
                // Sin importar el modelo de Identity (límite entre módulos): un usuario mínimo de la organización.
                $id = (string) Str::uuid();
                DB::table('users')->insert(['id' => $id, 'tenant_id' => TenancyScope::requireTenant(), 'display_name' => $this->faker->name(), 'status' => 'active']);

                return $id;
            },
            'predefined_code' => 'active_employees',
            'parameters' => '{}',
            'status' => 'completed',
            'row_count' => 0,
            'result' => '{"columns":[],"rows":[]}',
        ];
    }
}
