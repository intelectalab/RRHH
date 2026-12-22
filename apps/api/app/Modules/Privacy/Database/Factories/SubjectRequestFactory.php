<?php

namespace App\Modules\Privacy\Database\Factories;

use App\Modules\Privacy\Infrastructure\Models\SubjectRequest;
use App\Shared\Time\LocalDate;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * PRI-2 · Solicitud de derechos sobre datos personales.
 *
 * @extends Factory<SubjectRequest>
 */
class SubjectRequestFactory extends Factory
{
    protected $model = SubjectRequest::class;

    public function definition(): array
    {
        return ['kind' => 'access', 'channel' => 'paper', 'received_on' => LocalDate::string(), 'due_on' => LocalDate::today()->addDays(15)->toDateString(), 'due_basis' => 'internal', 'status' => 'received'];
    }
}
