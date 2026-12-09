<?php

namespace App\Modules\Recruiting\Database\Factories;

use App\Modules\Recruiting\Infrastructure\Models\Interview;
use App\Modules\Recruiting\Infrastructure\Models\Scorecard;
use App\Shared\Tenancy\TenancyScope;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Evaluación enviada por un entrevistador.
 *
 * @extends Factory<Scorecard>
 */
class ScorecardFactory extends Factory
{
    protected $model = Scorecard::class;

    public function definition(): array
    {
        return [
            'interview_id' => fn (): string => (string) Interview::factory()->create()->getKey(),
            'interviewer_user_id' => function (): string {
                $id = (string) Str::uuid7();
                DB::table('users')->insert(['id' => $id, 'tenant_id' => TenancyScope::requireTenant(), 'display_name' => 'Entrevistador', 'status' => 'active']);

                return $id;
            },
            'overall_recommendation' => 'yes',
            'submitted_at' => now(),
        ];
    }
}
