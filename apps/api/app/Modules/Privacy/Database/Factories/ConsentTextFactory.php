<?php

namespace App\Modules\Privacy\Database\Factories;

use App\Modules\Privacy\Infrastructure\Models\ConsentText;
use App\Modules\Privacy\Infrastructure\Models\ProcessingPurpose;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * PRI-1 · Texto de consentimiento versionado.
 *
 * @extends Factory<ConsentText>
 */
class ConsentTextFactory extends Factory
{
    protected $model = ConsentText::class;

    public function definition(): array
    {
        return ['processing_purpose_id' => ProcessingPurpose::factory(), 'version' => '1.0', 'body' => 'Texto de prueba', 'text_hash' => hash('sha256', 'Texto de prueba'), 'status' => 'draft'];
    }
}
