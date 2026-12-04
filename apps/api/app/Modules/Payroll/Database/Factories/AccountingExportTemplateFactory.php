<?php

namespace App\Modules\Payroll\Database\Factories;

use App\Modules\Payroll\Infrastructure\Models\AccountingExportTemplate;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Datos de prueba de AccountingExportTemplate (pruebas de aislamiento y de la API).
 *
 * @extends Factory<AccountingExportTemplate>
 */
class AccountingExportTemplateFactory extends Factory
{
    protected $model = AccountingExportTemplate::class;

    public function definition(): array
    {
        return [
            'name' => 'Formato '.Str::random(6),
            'format' => 'csv',
            'delimiter' => ';',
            'decimal_separator' => '.',
            'date_format' => 'Y-m-d',
            'layout' => 'summary',
            'columns' => json_encode([['field' => 'account_code', 'header' => 'Cuenta']]),
        ];
    }
}
