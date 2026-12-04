<?php

namespace App\Modules\Payroll\Database\Factories;

use App\Modules\Payroll\Infrastructure\Models\Provision;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Datos de prueba de Provision (pruebas de aislamiento y de la API).
 *
 * @extends Factory<Provision>
 */
class ProvisionFactory extends Factory
{
    protected $model = Provision::class;

    public function definition(): array
    {
        return [
            'provision_run_id' => fn (): string => (string) ProvisionRunFactory::new()->createOne()->getKey(),
            'employment_id' => fn (): string => PayrollRunFactory::employment(),
            'kind' => 'cts',
            'amount' => '100.00',
            'accumulated_amount' => '100.00',
            'currency' => 'PEN',
        ];
    }
}
