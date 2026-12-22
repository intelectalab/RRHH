<?php

namespace App\Modules\Sst\Database\Factories;

use App\Modules\Sst\Infrastructure\Models\SstProgram;
use App\Modules\Sst\Infrastructure\Models\SstProgramActivity;
use App\Shared\Time\LocalDate;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * SST-6 · Actividad del plan anual (tabla sst_program_activities).
 *
 * @extends Factory<SstProgramActivity>
 */
class SstProgramActivityFactory extends Factory
{
    protected $model = SstProgramActivity::class;

    public function definition(): array
    {
        return ['sst_program_id' => fn (): string => (string) SstProgram::factory()->createOne()->getKey(), 'title' => 'Actividad '.Str::random(6), 'planned_on' => LocalDate::string(), 'status' => 'planned'];
    }
}
