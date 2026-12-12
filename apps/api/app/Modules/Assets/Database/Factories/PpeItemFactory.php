<?php

namespace App\Modules\Assets\Database\Factories;

use App\Modules\Assets\Infrastructure\Models\PpeItem;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Tabla ppe_items.
 *
 * @extends Factory<PpeItem>
 */
class PpeItemFactory extends Factory
{
    protected $model = PpeItem::class;

    public function definition(): array
    {
        return ['code' => 'EPP-'.Str::upper(Str::random(6)), 'name' => 'Casco '.Str::random(4), 'kind' => 'ppe', 'useful_life_days' => 365];
    }
}
