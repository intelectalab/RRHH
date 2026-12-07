<?php

namespace App\Modules\Attendance\Infrastructure\Models;

use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Tabla attendance_crew_members · Integrante de una cuadrilla con vigencia (ASI-5). Cambiar de cuadrilla es cerrar la
 * fila vigente e insertar otra (regla 2); la base impide que una persona esté en dos cuadrillas a la vez.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $attendance_crew_id
 * @property string $employment_id
 * @property string $valid_from
 * @property string|null $valid_to
 * @property mixed $created_at
 * @property mixed $updated_at
 */
class AttendanceCrewMember extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $table = 'attendance_crew_members';

    protected $guarded = ['id', 'tenant_id', 'lock_version'];
}
