<?php

namespace App\Modules\Compensation\Database\Factories;

use App\Modules\Compensation\Infrastructure\Models\SalaryPolicy;
use App\Modules\Organization\Database\Factories\LegalEntityFactory;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<SalaryPolicy>
 */
class SalaryPolicyFactory extends Factory
{
    protected $model = SalaryPolicy::class;

    public function definition(): array
    {
        return [
            'legal_entity_id' => fn (): string => LegalEntityFactory::new()->createOne()->getKey(),
            'title' => 'Política salarial '.Str::random(4),
            'criteria' => 'Criterios objetivos de remuneración por categoría.',
            'valid_from' => '2026-01-01',
            'status' => 'draft',
            'version' => 1,
        ];
    }
}
