<?php

namespace App\Modules\Analytics\Database\Factories;

use App\Modules\Analytics\Infrastructure\Models\AnalyticsSavedView;
use App\Shared\Tenancy\TenancyScope;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * ANA-4 · Vista de filtros guardada.
 *
 * @extends Factory<AnalyticsSavedView>
 */
class AnalyticsSavedViewFactory extends Factory
{
    protected $model = AnalyticsSavedView::class;

    public function definition(): array
    {
        return [
            'owner_user_id' => function (): string {
                // Sin importar el modelo de Identity (límite entre módulos): un usuario mínimo de la organización.
                $id = (string) Str::uuid();
                DB::table('users')->insert(['id' => $id, 'tenant_id' => TenancyScope::requireTenant(), 'display_name' => $this->faker->name(), 'status' => 'active']);

                return $id;
            },
            'name' => 'Vista '.Str::random(5),
            'filters' => [],
        ];
    }
}
