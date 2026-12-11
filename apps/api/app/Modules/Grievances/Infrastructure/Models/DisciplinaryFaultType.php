<?php

namespace App\Modules\Grievances\Infrastructure\Models;

use App\Modules\Grievances\Database\Factories\DisciplinaryFaultTypeFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Tabla disciplinary_fault_types. Tipo de falta del reglamento interno (DIS-1).
 *
 * @property string $id
 * @property string $tenant_id
 */
class DisciplinaryFaultType extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<DisciplinaryFaultTypeFactory> */
    use HasFactory;

    use HasUuids;
    use SoftDeletes;

    protected $table = 'disciplinary_fault_types';

    protected $guarded = ['id', 'tenant_id', 'lock_version'];

    protected static function newFactory(): DisciplinaryFaultTypeFactory
    {
        return DisciplinaryFaultTypeFactory::new();
    }
}
