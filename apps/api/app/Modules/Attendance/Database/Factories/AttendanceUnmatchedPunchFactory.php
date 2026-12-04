<?php

namespace App\Modules\Attendance\Database\Factories;

use App\Modules\Attendance\Infrastructure\Models\AttendanceDevice;
use App\Modules\Attendance\Infrastructure\Models\AttendanceUnmatchedPunch;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Marca pendiente de un identificador de reloj sin mapear.
 *
 * @extends Factory<AttendanceUnmatchedPunch>
 */
class AttendanceUnmatchedPunchFactory extends Factory
{
    protected $model = AttendanceUnmatchedPunch::class;

    public function definition(): array
    {
        return [
            'attendance_device_id' => fn (): string => (string) AttendanceDevice::factory()->create(['kind' => 'biometric_clock'])->id,
            'device_user_id' => (string) random_int(100, 999),
            'punched_at' => '2026-03-02 13:00:00+00',
            'kind' => 'in',
            'source' => 'api',
            'client_id' => 'u-'.Str::uuid(),
            'status' => 'pending',
        ];
    }
}
