<?php

namespace App\Modules\Privacy\Database\Factories;

use App\Modules\Privacy\Infrastructure\Models\RetentionPolicy;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * PRI-6 · Política de retención.
 *
 * @extends Factory<RetentionPolicy>
 */
class RetentionPolicyFactory extends Factory
{
    protected $model = RetentionPolicy::class;

    public function definition(): array
    {
        return ['code' => 'ret_'.strtolower(Str::random(8)), 'name' => 'Política '.Str::random(5), 'entity_type' => 'candidate', 'retention_years' => '2.00', 'start_event' => 'last_activity', 'action' => 'anonymize', 'status' => 'active'];
    }
}
