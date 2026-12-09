<?php

namespace App\Modules\Performance\Database\Factories;

use App\Modules\Absences\Database\Factories\AbsenceRequestFactory;
use App\Modules\Performance\Infrastructure\Models\EmploymentSkill;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Habilidad declarada por una relación laboral nueva.
 *
 * @extends Factory<EmploymentSkill>
 */
class EmploymentSkillFactory extends Factory
{
    protected $model = EmploymentSkill::class;

    public function definition(): array
    {
        return [
            'employment_id' => fn (): string => AbsenceRequestFactory::employment(),
            'skill_id' => fn (): string => (string) SkillFactory::new()->createOne()->getKey(),
            'declared_level' => 3,
            'source' => 'self',
            'status' => 'declared',
        ];
    }
}
