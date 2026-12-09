<?php

namespace App\Modules\Recruiting\Database\Factories;

use App\Modules\Recruiting\Infrastructure\Models\Interview;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Entrevista agendada para mañana sobre una postulación nueva.
 *
 * @extends Factory<Interview>
 */
class InterviewFactory extends Factory
{
    protected $model = Interview::class;

    public function definition(): array
    {
        $start = now()->addDay()->setTime(10, 0);

        return [
            'application_id' => fn (): string => ApplicationSeed::create(),
            'kind' => 'hr',
            'mode' => 'video',
            'scheduled_start' => $start,
            'scheduled_end' => $start->copy()->addHour(),
            'status' => 'scheduled',
        ];
    }
}
