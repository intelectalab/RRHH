<?php

namespace App\Modules\Recruiting\Database\Factories;

use App\Modules\Recruiting\Infrastructure\Models\JobRequisition;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Vacante en borrador, sin posición (la política de dotación desactivada).
 *
 * @extends Factory<JobRequisition>
 */
class JobRequisitionFactory extends Factory
{
    protected $model = JobRequisition::class;

    public function definition(): array
    {
        return [
            'code' => 'VAC-'.Str::upper(Str::random(6)),
            'title' => 'Vacante '.Str::random(5),
            'status' => 'draft',
            'openings' => 1,
        ];
    }
}
