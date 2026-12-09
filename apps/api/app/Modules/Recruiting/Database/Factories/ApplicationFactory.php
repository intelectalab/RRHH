<?php

namespace App\Modules\Recruiting\Database\Factories;

use App\Modules\Recruiting\Infrastructure\Models\Application;
use App\Modules\Recruiting\Infrastructure\Models\Candidate;
use App\Modules\Recruiting\Infrastructure\Models\JobRequisition;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Application>
 */
class ApplicationFactory extends Factory
{
    protected $model = Application::class;

    public function definition(): array
    {
        return [
            'candidate_id' => fn (): string => (string) Candidate::factory()->createOne()->getKey(),
            'job_requisition_id' => fn (): string => (string) JobRequisition::factory()->createOne()->getKey(),
            'status' => 'new',
            'source' => 'manual',
        ];
    }
}
