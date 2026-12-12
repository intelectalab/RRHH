<?php

namespace App\Modules\Grievances\Infrastructure\Models;

use App\Modules\Grievances\Database\Factories\DisciplinaryCaseFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Tabla disciplinary_cases. Caso disciplinario (DIS-1 a DIS-4).
 *
 * @property string $id
 * @property string $tenant_id
 */
class DisciplinaryCase extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<DisciplinaryCaseFactory> */
    use HasFactory;

    use HasUuids;
    use SoftDeletes;

    protected $table = 'disciplinary_cases';

    protected $guarded = ['id', 'tenant_id', 'lock_version'];

    protected static function newFactory(): DisciplinaryCaseFactory
    {
        return DisciplinaryCaseFactory::new();
    }
}
