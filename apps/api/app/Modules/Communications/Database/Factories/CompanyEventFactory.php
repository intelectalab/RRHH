<?php

namespace App\Modules\Communications\Database\Factories;

use App\Modules\Communications\Infrastructure\Models\CompanyEvent;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * CIN-4 · Evento de RRHH con inscripción (tabla calendar_events).
 *
 * @extends Factory<CompanyEvent>
 */
class CompanyEventFactory extends Factory
{
    protected $model = CompanyEvent::class;

    public function definition(): array
    {
        return [
            'kind' => 'company_event',
            'title' => 'Evento '.Str::random(6),
            'starts_at' => now()->addDays(7),
            'visibility' => 'audience',
        ];
    }
}
