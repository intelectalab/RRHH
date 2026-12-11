<?php

namespace App\Modules\Grievances\Database\Factories;

use App\Modules\Grievances\Infrastructure\Models\ComplaintChannel;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<ComplaintChannel>
 */
class ComplaintChannelFactory extends Factory
{
    protected $model = ComplaintChannel::class;

    public function definition(): array
    {
        return ['name' => 'Canal '.Str::random(5), 'public_slug' => 'canal-'.Str::lower(Str::random(8)), 'allow_anonymous' => true, 'is_active' => true];
    }
}
