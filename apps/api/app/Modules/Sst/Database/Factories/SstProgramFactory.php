<?php

namespace App\Modules\Sst\Database\Factories;

use App\Modules\Sst\Infrastructure\Models\SstProgram;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * SST-6 · Plan anual de SST (tabla sst_programs).
 *
 * @extends Factory<SstProgram>
 */
class SstProgramFactory extends Factory
{
    protected $model = SstProgram::class;

    public function definition(): array
    {
        return ['legal_entity_id' => fn (): string => SstFactories::legalEntity(), 'fiscal_year' => random_int(2000, 2099), 'title' => 'Plan '.Str::random(6), 'status' => 'draft'];
    }
}
