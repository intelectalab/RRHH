<?php

namespace App\Modules\Helpdesk\Database\Factories;

use App\Modules\Helpdesk\Infrastructure\Models\SlaPolicy;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<SlaPolicy>
 */
class SlaPolicyFactory extends Factory
{
    protected $model = SlaPolicy::class;

    public function definition(): array
    {
        return ['name' => 'SLA '.Str::random(8), 'first_response_hours' => 8, 'resolution_hours' => 24, 'business_hours_only' => true, 'warn_before_pct' => 80, 'status' => 'active'];
    }
}
