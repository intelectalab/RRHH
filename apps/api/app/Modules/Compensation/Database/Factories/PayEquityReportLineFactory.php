<?php

namespace App\Modules\Compensation\Database\Factories;

use App\Modules\Compensation\Infrastructure\Models\PayEquityReportLine;
use App\Modules\Organization\Database\Factories\JobCategoryFactory;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PayEquityReportLine>
 */
class PayEquityReportLineFactory extends Factory
{
    protected $model = PayEquityReportLine::class;

    public function definition(): array
    {
        return [
            'pay_equity_report_id' => fn (): string => PayEquityReportFactory::new()->createOne()->getKey(),
            'job_category_id' => fn (): string => JobCategoryFactory::new()->createOne()->getKey(),
            'headcount_female' => 3,
            'headcount_male' => 3,
            'currency' => 'PEN',
        ];
    }
}
