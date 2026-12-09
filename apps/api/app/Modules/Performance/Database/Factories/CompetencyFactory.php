<?php

namespace App\Modules\Performance\Database\Factories;

use App\Modules\Performance\Infrastructure\Models\Competency;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Competencia transversal activa.
 *
 * @extends Factory<Competency>
 */
class CompetencyFactory extends Factory
{
    protected $model = Competency::class;

    public function definition(): array
    {
        return [
            'code' => 'C'.strtoupper(Str::random(6)),
            'name' => 'Competencia '.Str::random(6),
            'kind' => 'core',
            'scope' => 'transversal',
            'status' => 'active',
        ];
    }
}
