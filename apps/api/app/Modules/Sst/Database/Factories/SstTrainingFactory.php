<?php

namespace App\Modules\Sst\Database\Factories;

use App\Modules\Sst\Infrastructure\Models\SstTraining;
use App\Shared\Time\LocalDate;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * SST-6 · Capacitación de SST (tabla sst_trainings).
 *
 * @extends Factory<SstTraining>
 */
class SstTrainingFactory extends Factory
{
    protected $model = SstTraining::class;

    public function definition(): array
    {
        return ['legal_entity_id' => fn (): string => SstFactories::legalEntity(), 'topic' => 'Capacitación '.Str::random(6), 'kind' => 'general', 'planned_on' => LocalDate::string(), 'status' => 'planned'];
    }
}
