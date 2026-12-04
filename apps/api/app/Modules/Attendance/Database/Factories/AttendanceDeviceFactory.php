<?php

namespace App\Modules\Attendance\Database\Factories;

use App\Modules\Attendance\Infrastructure\Models\AttendanceDevice;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Kiosko activo de la organización actual, con una credencial cuyo valor en claro no se conserva.
 *
 * @extends Factory<AttendanceDevice>
 */
class AttendanceDeviceFactory extends Factory
{
    protected $model = AttendanceDevice::class;

    public function definition(): array
    {
        return [
            'code' => 'K'.strtoupper(Str::random(6)),
            'name' => 'Kiosko '.Str::random(4),
            'kind' => 'kiosk',
            'connector' => 'api_json',
            'status' => 'active',
            'device_token_hash' => hash('sha256', Str::random(40)),
        ];
    }
}
