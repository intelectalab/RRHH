<?php

namespace App\Modules\Payroll\Database\Factories;

use App\Modules\Payroll\Infrastructure\Models\SalaryAdvance;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Datos de prueba de SalaryAdvance (pruebas de aislamiento y de la API).
 *
 * @extends Factory<SalaryAdvance>
 */
class SalaryAdvanceFactory extends Factory
{
    protected $model = SalaryAdvance::class;

    public function definition(): array
    {
        return [
            'employment_id' => fn (): string => PayrollRunFactory::employment(),
            'kind' => 'scheduled_advance',
            'requested_amount' => '200.00',
            'currency' => 'PEN',
            'status' => 'requested',
            'period_code' => '2026-05',
        ];
    }
}
