<?php

namespace App\Modules\Sst\Database\Factories;

use App\Modules\Sst\Infrastructure\Models\SstInspection;
use App\Modules\Sst\Infrastructure\Models\SstInspectionFinding;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * SST-3 · Hallazgo de una inspección (tabla sst_inspection_findings).
 *
 * @extends Factory<SstInspectionFinding>
 */
class SstInspectionFindingFactory extends Factory
{
    protected $model = SstInspectionFinding::class;

    public function definition(): array
    {
        return ['sst_inspection_id' => fn (): string => (string) SstInspection::factory()->createOne()->getKey(), 'description' => 'Hallazgo '.Str::random(6), 'kind' => 'observation'];
    }
}
