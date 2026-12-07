<?php

namespace App\Modules\Attendance\Database\Factories;

use App\Modules\Attendance\Infrastructure\Models\AttendanceGeofence;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Geocerca (punto de trabajo sin sede).
 *
 * @extends Factory<AttendanceGeofence>
 */
class AttendanceGeofenceFactory extends Factory
{
    protected $model = AttendanceGeofence::class;

    public function definition(): array
    {
        return [
            'name' => 'Zona '.Str::random(5),
            'latitude' => '-12.046374',
            'longitude' => '-77.042793',
            'radius_m' => 150,
            'is_active' => true,
        ];
    }
}
