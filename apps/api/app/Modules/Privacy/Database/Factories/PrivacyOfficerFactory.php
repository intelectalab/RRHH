<?php

namespace App\Modules\Privacy\Database\Factories;

use App\Modules\Privacy\Infrastructure\Models\PrivacyOfficer;
use App\Shared\Time\LocalDate;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * PRI-3 · Oficial de datos personales.
 *
 * @extends Factory<PrivacyOfficer>
 */
class PrivacyOfficerFactory extends Factory
{
    protected $model = PrivacyOfficer::class;

    public function definition(): array
    {
        return ['full_name' => 'Oficial '.Str::random(5), 'email' => strtolower(Str::random(8)).'@example.com', 'appointed_on' => LocalDate::string()];
    }
}
