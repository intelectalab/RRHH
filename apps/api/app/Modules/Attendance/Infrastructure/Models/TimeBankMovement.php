<?php

namespace App\Modules\Attendance\Infrastructure\Models;

use App\Modules\Attendance\Database\Factories\TimeBankMovementFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Tabla time_bank_entries · Movimiento del libro de la bolsa de horas (BHO-3), de solo inserción: el rol de
 * aplicación no puede actualizarlo ni borrarlo. Lo escribe TimeBank; el modelo existe para las consultas y las
 * pruebas de aislamiento.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $employment_id
 * @property string $entry_type
 * @property int $minutes
 * @property mixed $effective_on
 * @property mixed $expires_on
 * @property mixed $work_date
 * @property string|null $tier
 * @property string|null $overtime_record_id
 * @property string|null $absence_request_id
 * @property string|null $reverses_entry_id
 * @property string|null $reason
 * @property string|null $created_by_user_id
 * @property mixed $created_at
 */
class TimeBankMovement extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<TimeBankMovementFactory> */
    use HasFactory;

    use HasUuids;

    public const UPDATED_AT = null;

    protected $table = 'time_bank_entries';

    protected $guarded = ['id', 'tenant_id'];

    protected static function newFactory(): TimeBankMovementFactory
    {
        return TimeBankMovementFactory::new();
    }
}
