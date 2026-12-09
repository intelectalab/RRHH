<?php

namespace App\Modules\Learning\Database\Factories;

use App\Modules\Learning\Infrastructure\Models\TrainingProvider;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<TrainingProvider>
 */
class TrainingProviderFactory extends Factory
{
    protected $model = TrainingProvider::class;

    public function definition(): array
    {
        return [
            'name' => 'Proveedor '.Str::random(6),
        ];
    }
}
