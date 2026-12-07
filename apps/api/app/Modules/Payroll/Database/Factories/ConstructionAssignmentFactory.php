<?php

namespace App\Modules\Payroll\Database\Factories;

use App\Modules\Payroll\Infrastructure\Models\ConstructionAssignment;
use App\Modules\Payroll\Infrastructure\Models\ConstructionWork;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Datos de prueba de ConstructionAssignment (pruebas de aislamiento y de la API).
 *
 * @extends Factory<ConstructionAssignment>
 */
class ConstructionAssignmentFactory extends Factory
{
    protected $model = ConstructionAssignment::class;

    public function definition(): array
    {
        return [
            'employment_id' => fn (): string => PayrollRunFactory::employment(),
            'construction_work_id' => fn (): string => (string) ConstructionWork::factory()->create()->getKey(),
            'category' => 'peon',
            'valid_from' => '2026-01-01',
        ];
    }
}
