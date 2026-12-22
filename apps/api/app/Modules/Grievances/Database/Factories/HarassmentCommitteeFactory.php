<?php

namespace App\Modules\Grievances\Database\Factories;

use App\Modules\Grievances\Infrastructure\Models\HarassmentCommittee;
use App\Shared\Time\LocalDate;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<HarassmentCommittee>
 */
class HarassmentCommitteeFactory extends Factory
{
    protected $model = HarassmentCommittee::class;

    public function definition(): array
    {
        return [
            'legal_entity_id' => fn (): string => DisciplinaryCaseFactory::legalEntity(),
            'kind' => 'delegate',
            'term_start' => LocalDate::today()->subMonth()->toDateString(),
            'status' => 'active',
        ];
    }
}
