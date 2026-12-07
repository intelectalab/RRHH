<?php

namespace App\Modules\Payroll\Database\Factories;

use App\Modules\Payroll\Infrastructure\Models\AgrarianBenefitOption;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Datos de prueba de AgrarianBenefitOption (pruebas de aislamiento y de la API).
 *
 * @extends Factory<AgrarianBenefitOption>
 */
class AgrarianBenefitOptionFactory extends Factory
{
    protected $model = AgrarianBenefitOption::class;

    public function definition(): array
    {
        return [
            'employment_id' => fn (): string => PayrollRunFactory::employment(),
            'benefit_payment' => 'semiannual',
            'valid_from' => '2026-01-01',
        ];
    }
}
