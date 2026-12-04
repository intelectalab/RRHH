<?php

namespace App\Modules\Payroll\Database\Factories;

use App\Modules\Payroll\Infrastructure\Models\Loan;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Datos de prueba de Loan (pruebas de aislamiento y de la API).
 *
 * @extends Factory<Loan>
 */
class LoanFactory extends Factory
{
    protected $model = Loan::class;

    public function definition(): array
    {
        return [
            'employment_id' => fn (): string => PayrollRunFactory::employment(),
            'number' => 'PR-'.Str::upper(Str::random(8)),
            'principal' => '1000.00',
            'balance' => '1000.00',
            'currency' => 'PEN',
            'installments_count' => 2,
            'status' => 'requested',
        ];
    }
}
