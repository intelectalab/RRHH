<?php

namespace App\Modules\Sst\Database\Factories;

use App\Modules\Sst\Infrastructure\Models\SstInspection;
use App\Shared\Time\LocalDate;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * SST-3 · Inspección de SST (tabla sst_inspections).
 *
 * @extends Factory<SstInspection>
 */
class SstInspectionFactory extends Factory
{
    protected $model = SstInspection::class;

    public function definition(): array
    {
        return ['legal_entity_id' => fn (): string => SstFactories::legalEntity(), 'kind' => 'planned', 'inspected_on' => LocalDate::string(), 'status' => 'scheduled'];
    }
}
