<?php

namespace App\Modules\Assets\Database\Factories;

use App\Modules\Assets\Infrastructure\Models\Asset;
use App\Modules\Assets\Infrastructure\Models\AssetCategory;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Tabla assets.
 *
 * @extends Factory<Asset>
 */
class AssetFactory extends Factory
{
    protected $model = Asset::class;

    public function definition(): array
    {
        return ['code' => 'ACT-'.Str::upper(Str::random(6)), 'name' => 'Laptop '.Str::random(4), 'asset_category_id' => fn (): string => (string) AssetCategory::factory()->createOne()->getKey(), 'status' => 'available'];
    }
}
