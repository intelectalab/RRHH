<?php

namespace App\Modules\Payroll\Database\Factories;

use App\Modules\Payroll\Infrastructure\Models\ProvisionRun;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Datos de prueba de ProvisionRun (pruebas de aislamiento y de la API).
 *
 * @extends Factory<ProvisionRun>
 */
class ProvisionRunFactory extends Factory
{
    protected $model = ProvisionRun::class;

    public function definition(): array
    {
        return [
            'legal_entity_id' => fn (): string => PayrollRunFactory::legalEntity(),
            'period_code' => '2026-05',
            'status' => 'calculated',
            'currency' => 'PEN',
            'totals' => json_encode(['by_kind' => [], 'employments' => 0, 'warnings' => []]),
        ];
    }
}
