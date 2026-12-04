<?php

namespace App\Modules\Attendance\Database\Factories;

use App\Modules\Attendance\Infrastructure\Models\AttendanceAllowedNetwork;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Red permitida de toda la organización.
 *
 * @extends Factory<AttendanceAllowedNetwork>
 */
class AttendanceAllowedNetworkFactory extends Factory
{
    protected $model = AttendanceAllowedNetwork::class;

    public function definition(): array
    {
        return [
            'name' => 'Oficina '.Str::random(5),
            'cidr' => '10.'.random_int(0, 255).'.0.0/16',
            'is_active' => true,
        ];
    }
}
