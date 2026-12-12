<?php

namespace App\Modules\Reports\Database\Factories;

use App\Modules\Reports\Infrastructure\Models\Report;
use App\Shared\Tenancy\TenancyScope;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * RPT-2 · Reporte guardado de la organización.
 *
 * @extends Factory<Report>
 */
class ReportFactory extends Factory
{
    protected $model = Report::class;

    public function definition(): array
    {
        return [
            'owner_user_id' => function (): string {
                // Sin importar el modelo de Identity (límite entre módulos): un usuario mínimo de la organización.
                $id = (string) Str::uuid();
                DB::table('users')->insert(['id' => $id, 'tenant_id' => TenancyScope::requireTenant(), 'display_name' => $this->faker->name(), 'status' => 'active']);

                return $id;
            },
            'name' => 'Reporte '.Str::random(5),
            'kind' => 'custom',
            'data_source' => 'employments',
            'fields' => '["employee_code","full_name"]',
            'filters' => '[]',
            'groupings' => '[]',
            'metrics' => '[]',
            'visualization' => '{"type":"table"}',
        ];
    }
}
