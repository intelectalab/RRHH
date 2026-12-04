<?php

namespace App\Modules\Payroll\Database\Factories;

use App\Modules\Payroll\Infrastructure\Models\AccountingExport;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Datos de prueba de AccountingExport (pruebas de aislamiento y de la API).
 *
 * @extends Factory<AccountingExport>
 */
class AccountingExportFactory extends Factory
{
    protected $model = AccountingExport::class;

    public function definition(): array
    {
        return [
            'legal_entity_id' => fn (): string => PayrollRunFactory::legalEntity(),
            'format' => 'csv',
            'status' => 'generated',
            'channel' => 'file',
        ];
    }
}
