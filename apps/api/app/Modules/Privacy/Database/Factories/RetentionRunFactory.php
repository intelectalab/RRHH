<?php

namespace App\Modules\Privacy\Database\Factories;

use App\Modules\Privacy\Infrastructure\Models\RetentionPolicy;
use App\Modules\Privacy\Infrastructure\Models\RetentionRun;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * PRI-6 · Corrida de retención (solo inserción).
 *
 * @extends Factory<RetentionRun>
 */
class RetentionRunFactory extends Factory
{
    protected $model = RetentionRun::class;

    public function definition(): array
    {
        return ['retention_policy_id' => RetentionPolicy::factory(), 'executed_at' => now(), 'action' => 'anonymize', 'affected_count' => 0, 'dry_run' => true, 'summary' => '{}'];
    }
}
