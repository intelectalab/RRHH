<?php

namespace App\Modules\Payroll\Database\Factories;

use App\Modules\Payroll\Infrastructure\Models\ContractorWithholdingSuspension;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Datos de prueba de ContractorWithholdingSuspension (pruebas de aislamiento y de la API).
 *
 * @extends Factory<ContractorWithholdingSuspension>
 */
class ContractorWithholdingSuspensionFactory extends Factory
{
    protected $model = ContractorWithholdingSuspension::class;

    public function definition(): array
    {
        return [
            'contractor_id' => fn (): string => (string) ContractorFactory::new()->createOne()->getKey(),
            'fiscal_year' => 2026,
            'reference' => 'SUNAT '.Str::random(6),
            'valid_from' => '2026-01-01',
            'valid_to' => '2026-12-31',
            'status' => 'active',
        ];
    }
}
