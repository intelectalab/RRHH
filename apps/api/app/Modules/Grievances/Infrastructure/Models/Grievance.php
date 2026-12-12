<?php

namespace App\Modules\Grievances\Infrastructure\Models;

use App\Modules\Grievances\Database\Factories\GrievanceFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * Tabla complaints. Denuncia del canal (DEN-1 a DEN-8). Sin marcas de tiempo: la denuncia solo guarda fechas (RN-DEN-01).
 *
 * @property string $id
 * @property string $tenant_id
 */
class Grievance extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<GrievanceFactory> */
    use HasFactory;

    use HasUuids;

    protected $table = 'complaints';

    protected $guarded = ['id', 'tenant_id', 'lock_version'];

    public $timestamps = false;

    /**
     * UUID aleatorio (v4): el v7 llevaría la hora de la denuncia en su identificador (RN-DEN-01).
     */
    public function newUniqueId(): string
    {
        return (string) Str::uuid();
    }

    protected static function newFactory(): GrievanceFactory
    {
        return GrievanceFactory::new();
    }
}
