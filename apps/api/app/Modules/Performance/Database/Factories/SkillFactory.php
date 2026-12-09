<?php

namespace App\Modules\Performance\Database\Factories;

use App\Modules\Performance\Infrastructure\Models\Skill;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Habilidad técnica activa con escala de 1 a 5.
 *
 * @extends Factory<Skill>
 */
class SkillFactory extends Factory
{
    protected $model = Skill::class;

    public function definition(): array
    {
        return [
            'code' => 'S'.strtoupper(Str::random(6)),
            'name' => 'Habilidad '.Str::random(6),
            'kind' => 'skill',
            'max_level' => 5,
            'status' => 'active',
        ];
    }
}
