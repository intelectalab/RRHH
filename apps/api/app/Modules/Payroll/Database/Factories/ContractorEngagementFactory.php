<?php

namespace App\Modules\Payroll\Database\Factories;

use App\Modules\Payroll\Infrastructure\Models\ContractorEngagement;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Datos de prueba de ContractorEngagement (pruebas de aislamiento y de la API).
 *
 * @extends Factory<ContractorEngagement>
 */
class ContractorEngagementFactory extends Factory
{
    protected $model = ContractorEngagement::class;

    public function definition(): array
    {
        return [
            'contractor_id' => fn (): string => (string) ContractorFactory::new()->createOne()->getKey(),
            'title' => 'Servicio '.Str::random(6),
            'starts_on' => '2026-01-01',
            'fee_amount' => '1000.00',
            'currency' => 'PEN',
            'status' => 'active',
        ];
    }
}
