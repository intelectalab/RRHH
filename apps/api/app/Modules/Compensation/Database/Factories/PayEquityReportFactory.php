<?php

namespace App\Modules\Compensation\Database\Factories;

use App\Modules\Compensation\Infrastructure\Models\PayEquityReport;
use App\Modules\Organization\Database\Factories\LegalEntityFactory;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PayEquityReport>
 */
class PayEquityReportFactory extends Factory
{
    protected $model = PayEquityReport::class;

    public function definition(): array
    {
        return [
            'legal_entity_id' => fn (): string => LegalEntityFactory::new()->createOne()->getKey(),
            'reference_date' => '2026-06-30',
            'status' => 'draft',
            'min_group_size' => 3,
            'threshold_pct' => '5',
            'currency' => 'PEN',
        ];
    }
}
