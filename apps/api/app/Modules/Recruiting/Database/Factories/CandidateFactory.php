<?php

namespace App\Modules\Recruiting\Database\Factories;

use App\Modules\Recruiting\Infrastructure\Models\Candidate;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Candidate>
 */
class CandidateFactory extends Factory
{
    protected $model = Candidate::class;

    public function definition(): array
    {
        return [
            'first_names' => 'Carla',
            'surnames' => 'Candidata '.Str::random(5),
            'email' => Str::lower(Str::random(8)).'@correo.test',
            'source' => 'manual',
        ];
    }
}
