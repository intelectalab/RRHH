<?php

namespace App\Modules\Compensation\Database\Factories;

use App\Modules\Absences\Database\Factories\AbsenceRequestFactory;
use App\Modules\Compensation\Infrastructure\Models\SalaryPolicyCommunication;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SalaryPolicyCommunication>
 */
class SalaryPolicyCommunicationFactory extends Factory
{
    protected $model = SalaryPolicyCommunication::class;

    public function definition(): array
    {
        return [
            'salary_policy_id' => fn (): string => SalaryPolicyFactory::new()->createOne(['status' => 'published'])->getKey(),
            'employment_id' => fn (): string => AbsenceRequestFactory::employment(),
            'trigger_kind' => 'policy_update',
            'communicated_at' => now(),
            'channel' => 'portal',
        ];
    }
}
