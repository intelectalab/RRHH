<?php

namespace App\Modules\Ai\Database\Factories;

use App\Modules\Ai\Infrastructure\Models\AiInteraction;
use App\Modules\Ai\Infrastructure\Models\AiSuggestion;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AiSuggestion>
 */
class AiSuggestionFactory extends Factory
{
    protected $model = AiSuggestion::class;

    public function definition(): array
    {
        return ['ai_interaction_id' => AiInteraction::factory(), 'kind' => 'announcement', 'content' => json_encode(['text' => 'Borrador', 'instructions' => 'Prueba']), 'status' => 'proposed'];
    }
}
