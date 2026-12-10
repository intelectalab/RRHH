<?php

namespace App\Modules\Compensation\Database\Factories;

use App\Modules\Absences\Database\Factories\AbsenceRequestFactory;
use App\Modules\Compensation\Infrastructure\Models\CompensationProposal;
use App\Modules\Identity\Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CompensationProposal>
 */
class CompensationProposalFactory extends Factory
{
    protected $model = CompensationProposal::class;

    public function definition(): array
    {
        return [
            'compensation_review_cycle_id' => fn (): string => CompensationCycleFactory::new()->createOne()->getKey(),
            'employment_id' => fn (): string => AbsenceRequestFactory::employment(),
            'proposed_by_user_id' => fn (): string => (string) UserFactory::new()->createOne()->getKey(),
            'current_salary' => '2500.00',
            'proposed_salary' => '2500.00',
            'currency' => 'PEN',
            'reason' => 'merit',
            'status' => 'draft',
        ];
    }
}
