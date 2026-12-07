<?php

namespace App\Modules\Payroll\Database\Factories;

use App\Modules\Payroll\Infrastructure\Models\ContractorInvoice;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\DB;

/**
 * Datos de prueba de ContractorInvoice (pruebas de aislamiento y de la API).
 *
 * @extends Factory<ContractorInvoice>
 */
class ContractorInvoiceFactory extends Factory
{
    protected $model = ContractorInvoice::class;

    public function definition(): array
    {
        return [
            'contractor_engagement_id' => fn (): string => (string) ContractorEngagementFactory::new()->createOne()->getKey(),
            'contractor_id' => fn (array $a): string => (string) DB::table('contractor_engagements')->where('id', $a['contractor_engagement_id'])->value('contractor_id'),
            'invoice_series' => 'E001',
            'invoice_number' => (string) random_int(1, 99999999),
            'issued_on' => '2026-02-01',
            'gross_amount' => '1000.00',
            'withholding_amount' => '0',
            'net_amount' => '1000.00',
            'currency' => 'PEN',
            'status' => 'received',
        ];
    }
}
