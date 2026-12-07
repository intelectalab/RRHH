<?php

namespace App\Modules\Offboarding\Database\Factories;

use App\Modules\Offboarding\Infrastructure\Models\OffboardingTemplate;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Plantilla de salida en borrador.
 *
 * @extends Factory<OffboardingTemplate>
 */
class OffboardingTemplateFactory extends Factory
{
    protected $model = OffboardingTemplate::class;

    public function definition(): array
    {
        return [
            'kind' => 'offboarding',
            'name' => 'Salida '.Str::random(6),
            'is_default' => false,
            'status' => 'draft',
        ];
    }
}
