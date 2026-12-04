<?php

namespace App\Modules\Payroll\Database\Factories;

use App\Modules\Payroll\Infrastructure\Models\AccountingEntry;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Datos de prueba de AccountingEntry (pruebas de aislamiento y de la API).
 *
 * @extends Factory<AccountingEntry>
 */
class AccountingEntryFactory extends Factory
{
    protected $model = AccountingEntry::class;

    public function definition(): array
    {
        return [
            'legal_entity_id' => fn (): string => PayrollRunFactory::legalEntity(),
            'source' => 'manual',
            'period_code' => '2026-05',
            'entry_date' => '2026-05-31',
            'status' => 'draft',
            'currency' => 'PEN',
            'total_debit' => '0',
            'total_credit' => '0',
            'balanced' => true,
        ];
    }
}
