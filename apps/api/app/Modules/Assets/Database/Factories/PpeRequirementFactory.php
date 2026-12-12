<?php

namespace App\Modules\Assets\Database\Factories;

use App\Modules\Assets\Infrastructure\Models\PpeItem;
use App\Modules\Assets\Infrastructure\Models\PpeRequirement;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Tabla ppe_requirements.
 *
 * @extends Factory<PpeRequirement>
 */
class PpeRequirementFactory extends Factory
{
    protected $model = PpeRequirement::class;

    public function definition(): array
    {
        return ['ppe_item_id' => fn (): string => (string) PpeItem::factory()->createOne()->getKey(), 'quantity' => 1];
    }
}
